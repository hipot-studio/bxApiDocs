<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Service;

use Bitrix\AiAssistant\Exceptions\QueueEventDispatchException;
use Bitrix\AiAssistant\Exceptions\ValidationException;
use Bitrix\AiAssistant\External\AiNode\Enum\QueueOutcomeClaim;
use Bitrix\AiAssistant\External\AiNode\Enum\QueueOutcomeKind;
use Bitrix\AiAssistant\External\AiNode\Repository\FileOutputRepository;
use Bitrix\AiAssistant\External\AiNode\Repository\QueueOutcomeRepository;
use Bitrix\AiAssistant\External\AiNode\Service\FileOutputResultService;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Logging\ContextPlaceholders;
use Bitrix\AiAssistant\Service\Dto\MartaQueueResponseDto;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Closure;
use Throwable;

/**
 * Service for processing queue responses from Marta AI and sending events
 * Handles JSON parsing, validation, business logic and user notifications
 */
class QueueResponseProcessor
{
	private const MODULE_ID = 'aiassistant';
	private const EVENT_ON_QUEUE_RESPONSE = 'onAiNodeQueueSuccess';
	private const EVENT_ON_QUEUE_ERROR = 'onAiNodeQueueError';
	private const DEFAULT_ERROR_MESSAGE = 'Marta AI request failed';
	private const DEFAULT_ERROR_CODE = 'queue_error';
	private const ERROR_CODE_PATTERN = '/^[a-z][a-z0-9_]*$/';
	private const OUTCOME_ERROR_MESSAGE_LIMIT = 2000;

	public function __construct(
		private readonly ?FileOutputResultService $fileOutputResultService = null,
		private readonly ?QueueOutcomeRepository $outcomeRepository = null,
	)
	{
	}

	/**
	 * Processes successful queue response from Marta AI
	 *
	 * @param array $data Response data from Marta AI queue
	 * @param int|null $userId User ID if available from request context
	 * @return bool
	 * @throws QueueEventDispatchException
	 */
	public function processSuccess(array $data, ?int $userId = null, ?string $rawOutputJson = null): bool
	{
		try
		{
			if ($rawOutputJson !== null && ($data['output'] ?? null) === null && ($data['status'] ?? null) !== 'error')
			{
				$data['status'] = MartaQueueResponseDto::STATUS_ERROR;
				$data['errorCode'] = 'output';
				$data['errorMessage'] = 'Invalid node JSON result.';
			}
			$isErrorResponse = ($data['status'] ?? null) === MartaQueueResponseDto::STATUS_ERROR;
			$responseData = $isErrorResponse ? $this->normalizeErrorResponse($data) : $data;
			$responseDto = $isErrorResponse
				? MartaQueueResponseDto::fromErrorArray($responseData)
				: MartaQueueResponseDto::fromSuccessArray($responseData, $rawOutputJson);

			if ($userId !== null)
			{
				$responseDto = $responseDto->withUserId($userId);
			}
			if (!$isErrorResponse)
			{
				$fileOutputResult = $this->getFileOutputResultService()->prepareCallback($responseDto->toArray());
				if (!$fileOutputResult->isSuccess())
				{
					$responseData = [
						'uuid' => $responseDto->uuid,
						'status' => MartaQueueResponseDto::STATUS_ERROR,
						'errorCode' => 'output',
						'errorMessage' => implode('; ', $fileOutputResult->getErrorMessages()),
						'executedTools' => $responseDto->executedTools,
						'sources' => $responseDto->sources,
					];
					if ($responseDto->userId !== null)
					{
						$responseData['userId'] = $responseDto->userId;
					}
					$responseDto = MartaQueueResponseDto::fromErrorArray($responseData);
					$isErrorResponse = true;
				}
				else
				{
					$responseData = $fileOutputResult->getData()['callback'];
					$responseDto = MartaQueueResponseDto::fromSuccessArray(
						$responseData,
						$responseData['rawOutputJson'] ?? null,
					);
				}
			}

			$claim = $this->claimOutcome($responseDto, $isErrorResponse);
			if ($claim === false)
			{
				return true;
			}

			$this->dispatchEvents(
				$responseDto,
				$responseData,
				$isErrorResponse ? self::EVENT_ON_QUEUE_ERROR : self::EVENT_ON_QUEUE_RESPONSE,
				$claim === true,
			);

			return true;
		}
		catch (ValidationException $e)
		{
			$this->getTracedLogger()->error('Failed to parse Marta AI success response', [
				'uuid' => $data['uuid'] ?? 'unknown',
				'userId' => $userId,
				'exception' => $e->getMessage(),
			]);

			return false;
		}
	}

	/**
	 * Processes queue error response from Marta AI
	 *
	 * @param array $error Error data from Marta AI queue
	 * @param int|null $userId User ID if available from request context
	 * @return bool
	 * @throws QueueEventDispatchException
	 */
	public function processError(array $error, ?int $userId = null): bool
	{
		try
		{
			$errorData = $this->normalizeErrorResponse($error);
			$errorDto = MartaQueueResponseDto::fromErrorArray($errorData);

			if ($userId !== null)
			{
				$errorDto = $errorDto->withUserId($userId);
			}

			$claim = $this->claimOutcome($errorDto, true);
			if ($claim === false)
			{
				return true;
			}

			$this->dispatchEvents($errorDto, $errorData, self::EVENT_ON_QUEUE_ERROR, $claim === true);

			return true;
		}
		catch (ValidationException $e)
		{
			$this->getTracedLogger()->error('Failed to parse Marta AI error response', [
				'uuid' => $error['uuid'] ?? 'unknown',
				'userId' => $userId,
				'exception' => $e->getMessage(),
			]);

			return false;
		}
	}

	/**
	 * Records the outcome before any event is sent, so a repeated or late callback of the request
	 * reaches nobody. When the record cannot be made, events go out as before.
	 *
	 * @return bool|null True when this call has to dispatch the events, false for a duplicate,
	 *                   null when the journal is unavailable.
	 * @throws QueueEventDispatchException When the same outcome is being dispatched by another delivery.
	 */
	private function claimOutcome(MartaQueueResponseDto $dto, bool $isError): ?bool
	{
		try
		{
			$claim = $this->getOutcomeRepository()->claim(
				$dto->uuid,
				$isError ? QueueOutcomeKind::Error : QueueOutcomeKind::Success,
				$isError ? $this->buildOutcomeErrorPayload($dto) : [],
			);
		}
		catch (Throwable $e)
		{
			$this->logWithContext('warning', 'Failed to record Marta AI queue outcome', [
				'uuid' => $dto->uuid,
				'exception' => $e::class,
			]);

			return null;
		}

		if ($claim === QueueOutcomeClaim::Dispatching)
		{
			throw new QueueEventDispatchException('AI node queue event is still being dispatched.');
		}

		if ($claim === QueueOutcomeClaim::Duplicate)
		{
			$this->logWithContext('info', 'Marta AI queue outcome duplicate', [
				'uuid' => $dto->uuid,
				'kind' => ($isError ? QueueOutcomeKind::Error : QueueOutcomeKind::Success)->value,
			]);

			return false;
		}

		return true;
	}

	/**
	 * The journal keeps only what an activity needs to fail with the recorded error.
	 */
	private function buildOutcomeErrorPayload(MartaQueueResponseDto $dto): array
	{
		return [
			'uuid' => $dto->uuid,
			'errorCode' => $dto->errorCode,
			'errorMessage' => mb_substr((string)$dto->errorMessage, 0, self::OUTCOME_ERROR_MESSAGE_LIMIT),
			'executedTools' => $dto->executedTools,
			'sources' => $dto->sources,
		];
	}

	/**
	 * Dispatches both backend and frontend events for a response DTO.
	 *
	 * A failed backend event leaves the outcome not dispatched and goes up, so the queue redelivers the
	 * callback. A failed Pull notification is only logged: a redelivery would repeat the backend event.
	 *
	 * @param MartaQueueResponseDto $dto Response DTO
	 * @param array $rawData Raw response data
	 * @param string $eventName Event name
	 * @param bool $isOutcomeClaimed Whether this call claimed the outcome dispatch
	 * @return void
	 * @throws QueueEventDispatchException
	 */
	private function dispatchEvents(
		MartaQueueResponseDto $dto,
		array $rawData,
		string $eventName,
		bool $isOutcomeClaimed,
	): void
	{
		$parsedData = $dto->toArray();

		try
		{
			$this->sendBackendEvent($parsedData, $rawData, $eventName);
		}
		catch (Throwable $e)
		{
			if ($isOutcomeClaimed)
			{
				$this->updateOutcome(
					$dto->uuid,
					static fn(QueueOutcomeRepository $repository) => $repository->cancelDispatch($dto->uuid),
					'Failed to cancel Marta AI queue outcome dispatch',
				);
			}

			throw new QueueEventDispatchException(previous: $e);
		}

		if ($isOutcomeClaimed)
		{
			$this->updateOutcome(
				$dto->uuid,
				static fn(QueueOutcomeRepository $repository) => $repository->markDispatched($dto->uuid),
				'Failed to mark Marta AI queue outcome dispatched',
			);
		}

		if ($dto->userId === null)
		{
			return;
		}

		try
		{
			$this->sendFrontendEvent($dto->userId, $eventName, $parsedData);
		}
		catch (Throwable $e)
		{
			$this->logWithContext('warning', 'Failed to send Marta AI queue Pull event', [
				'uuid' => $dto->uuid,
				'userId' => $dto->userId,
				'exception' => $e::class,
			]);
		}
	}

	private function updateOutcome(string $requestId, Closure $update, string $failureMessage): void
	{
		try
		{
			$update($this->getOutcomeRepository());
		}
		catch (Throwable $e)
		{
			$this->logWithContext('warning', $failureMessage, [
				'uuid' => $requestId,
				'exception' => $e::class,
			]);
		}
	}

	/**
	 * Every context value goes into the log line, so only verified values are passed.
	 */
	private function logWithContext(string $level, string $message, array $context): void
	{
		$this->getTracedLogger()->{$level}(ContextPlaceholders::append($message, $context), $context);
	}

	private function normalizeErrorResponse(array $data): array
	{
		if (is_array($data['error'] ?? null))
		{
			return $this->normalizeQueueRejection($data);
		}

		if ($this->hasTextValue($data['errorMessage'] ?? null) || $this->hasTextValue($data['error'] ?? null))
		{
			return $data;
		}

		$data['errorMessage'] = self::DEFAULT_ERROR_MESSAGE;

		return $data;
	}

	/**
	 * Queue rejection: {"error": {"code", "message"}}.
	 */
	private function normalizeQueueRejection(array $data): array
	{
		$code = $data['error']['code'] ?? null;
		$message = $data['error']['message'] ?? null;

		$data['errorCode'] = is_string($code) && preg_match(self::ERROR_CODE_PATTERN, $code) === 1
			? $code
			: self::DEFAULT_ERROR_CODE;
		$data['errorMessage'] = $this->hasTextValue($message) ? $message : self::DEFAULT_ERROR_MESSAGE;

		return $data;
	}

	private function hasTextValue(mixed $value): bool
	{
		return is_string($value) && trim($value) !== '';
	}

	/**
	 * Sends event about response to backend listeners
	 *
	 * @param array $parsedData Parsed response data
	 * @param array $rawData Raw response data
	 * @param string $eventName Event name
	 * @return void
	 */
	private function sendBackendEvent(array $parsedData, array $rawData, string $eventName): void
	{
		$event = new Event(
			self::MODULE_ID,
			$eventName,
			[
				'data' => $parsedData,
				'rawData' => $rawData,
			],
		);
		$event->send();
	}

	/**
	 * Sends event about response to frontend listeners via Pull
	 *
	 * @param int $userId User ID to notify
	 * @param string $command Pull command
	 * @param array $data Data to send
	 * @return void
	 */
	protected function sendFrontendEvent(int $userId, string $command, array $data): void
	{
		if (Loader::includeModule('pull'))
		{
			\Bitrix\Pull\Event::add($userId, [
				'module_id' => self::MODULE_ID,
				'command' => $command,
				'params' => $data,
			]);
		}
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	private function getOutcomeRepository(): QueueOutcomeRepository
	{
		return $this->outcomeRepository ?? ServiceLocator::getInstance()->get(QueueOutcomeRepository::class);
	}

	private function getFileOutputResultService(): FileOutputResultService
	{
		return $this->fileOutputResultService ?? new FileOutputResultService(
			ServiceLocator::getInstance()->get(FileOutputRepository::class),
		);
	}
}
