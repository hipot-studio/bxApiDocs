<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller;

use Bitrix\AiAssistant\Controller\Filter\RequestParametersFilter;
use Bitrix\AiAssistant\Exceptions\QueueEventDispatchException;
use Bitrix\AiAssistant\Exceptions\ValidationException;
use Bitrix\AiAssistant\External\AiNode\Dto\CallbackCorrelation;
use Bitrix\AiAssistant\External\AiNode\Service\AiNodeCallbackCorrelator;
use Bitrix\AiAssistant\External\AiNode\Service\AiNodeCallbackSignatureService;
use Bitrix\AiAssistant\External\AiNode\Service\MartaNodeResultDecoder;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Logging\ContextPlaceholders;
use Bitrix\AiAssistant\Request\Service\Authentication\RequestSignerService;
use Bitrix\AiAssistant\Service\QueueResponseProcessor;
use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\JsonPayload;
use Bitrix\Main\Engine\Response\AjaxJson;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Security\Sign\BadSignatureException;

/**
 * Receives Marta AI Node queue callbacks.
 *
 * RequestParametersFilter is not applied: the AI Node service does not send the signed user and
 * context it checks yet. A callback is accepted on the signed session UUID alone; a queue rejection
 * carries none and is accepted on the signed `rid` of the callback address instead. The signed user
 * header is optional: without a valid one the user id is taken unverified from the callback body.
 */
class MartaAiNodeWebhook extends Controller
{
	public const ERROR_UNCORRELATED = 'AI_NODE_CALLBACK_UNCORRELATED';
	public const ERROR_INVALID_PAYLOAD = 'AI_NODE_CALLBACK_INVALID_PAYLOAD';
	public const ERROR_DISPATCH_FAILED = 'AI_NODE_CALLBACK_DISPATCH_FAILED';

	// Not a failure for the queue, so no redelivery, but not a success either.
	private const HTTP_STATUS_NOT_PROCESSED = '202 Accepted';
	// The queue redelivers the callback in any verdict mode.
	private const HTTP_STATUS_DISPATCH_FAILED = '503 Service Unavailable';
	private const QUERY_REQUEST_ID = 'rid';
	private const HEADER_CUET_TASK_ID = 'X-Cuet-Task-Id';
	private const HEADER_TRACE_ID = 'X-Bx-Trace-Id';
	private const REASON_ENVELOPE = 'envelope';
	private const REASON_DTO = 'dto';

	protected function getDefaultPreFilters(): array
	{
		return [
			new HttpMethod([HttpMethod::METHOD_POST]),
			//			new RequestParametersFilter(), waiting for a change on the side of Marta AI service
			new CloseSession(),
		];
	}

	public function configureActions()
	{
		return [
			'success' => [
				'-prefilters' => [Csrf::class],
			],
			'error' => [
				'-prefilters' => [Csrf::class],
			],
		];
	}

	/**
	 * Success callback handler
	 */
	public function successAction(JsonPayload $result): ?AjaxJson
	{
		try
		{
			$rawResponse = $this->getRawResponse($result);
			$rawOutputJson = $this->getResultDecoder()->extractOutput($rawResponse);
			$fileOutput = $this->getResultDecoder()->extractFileOutput($rawResponse);
		}
		catch (ValidationException)
		{
			$this->getTracedLogger()->error('MartaAiNodeWebhook: Invalid response envelope');

			return null;
		}
		$data = $result->getData();
		unset($data['fileOutput']);
		if ($fileOutput !== null)
		{
			$data['fileOutput'] = $fileOutput;
		}
		$userId = $this->extractUserId();

		$unsignedUuid = $this->unsignUuid($data['uuid'] ?? null);
		if ($unsignedUuid === null)
		{
			$this->getTracedLogger()->error('MartaAiNodeWebhook: Failed to unsign UUID in success callback');

			return null;
		}

		$data['uuid'] = $unsignedUuid;

		$this->getTracedLogger()->info('MartaAiNodeWebhook: Success callback received', [
			'uuid' => $unsignedUuid,
			'userId' => $userId,
		]);

		try
		{
			$this->getQueueResponseProcessor()->processSuccess($data, $userId, $rawOutputJson);
		}
		catch (QueueEventDispatchException $e)
		{
			return $this->respondDispatchFailed($unsignedUuid, $e);
		}

		return null;
	}

	/**
	 * Error callback handler.
	 *
	 * A provider error carries the signed uuid in the body; a queue rejection (DTO-01) carries none
	 * and is bound to its request by `rid` and `rsig` from the callback address.
	 */
	public function errorAction(JsonPayload $error): ?AjaxJson
	{
		$request = $this->getCallbackRequest();
		$rid = $this->getStringValue($request?->getQuery(self::QUERY_REQUEST_ID));
		$cuetTaskId = $this->getStringValue($request?->getHeader(self::HEADER_CUET_TASK_ID));
		$traceId = $this->getStringValue($request?->getHeader(self::HEADER_TRACE_ID));
		$correlator = $this->getCorrelator();
		$logContext = $correlator->buildLogContext($cuetTaskId, $traceId);

		try
		{
			$this->getResultDecoder()->extractOutput($this->getRawResponse($error));
			$data = $error->getData();
		}
		catch (ValidationException)
		{
			$this->logError('MartaAiNodeWebhook: Invalid error response envelope', [
				'reason' => self::REASON_ENVELOPE,
				...$logContext,
			]);

			return $this->respondNotProcessed(self::ERROR_INVALID_PAYLOAD, self::REASON_ENVELOPE);
		}

		$correlation = $correlator->correlate(
			$data['uuid'] ?? null,
			$rid,
			$this->getStringValue($request?->getQuery(AiNodeCallbackSignatureService::QUERY_PARAM)),
		);

		if (!$correlation->isCorrelated())
		{
			$this->logError('MartaAiNodeWebhook: Error callback is not correlated with a request', [
				'reason' => $correlation->reason,
				'bodyUuidRejected' => $correlation->bodyUuidRejected,
				...$correlator->buildLogContext($cuetTaskId, $traceId, $rid),
			]);

			return $this->respondNotProcessed(self::ERROR_UNCORRELATED, (string)$correlation->reason);
		}

		if ($correlation->bodyUuidRejected)
		{
			$context = ['uuid' => $correlation->requestId, ...$logContext];
			$this->getTracedLogger()->warning(
				ContextPlaceholders::append('MartaAiNodeWebhook: Invalid body uuid in error callback, correlated by address', $context),
				$context,
			);
		}

		if ($correlation->source === CallbackCorrelation::SOURCE_QUERY)
		{
			$data = $this->keepQueueRejectionFields($data);
		}
		$data['uuid'] = $correlation->requestId;
		$userId = $this->extractUserId();

		$this->logError('MartaAiNodeWebhook: Error callback received', [
			'uuid' => $correlation->requestId,
			'source' => $correlation->source,
			'userId' => $userId,
			...$logContext,
		]);

		try
		{
			$isProcessed = $this->getQueueResponseProcessor()->processError($data, $userId);
		}
		catch (QueueEventDispatchException $e)
		{
			return $this->respondDispatchFailed($correlation->requestId, $e);
		}

		if (!$isProcessed)
		{
			$this->logError('MartaAiNodeWebhook: Error callback payload is rejected', [
				'uuid' => $correlation->requestId,
				'reason' => self::REASON_DTO,
				...$logContext,
			]);

			return $this->respondNotProcessed(self::ERROR_INVALID_PAYLOAD, self::REASON_DTO);
		}

		return null;
	}

	protected function respondNotProcessed(string $code, string $reason): AjaxJson
	{
		$errors = new ErrorCollection([new Error('AI node callback was not processed', $code, ['reason' => $reason])]);
		$response = AjaxJson::createError($errors);
		$response->setStatus(self::HTTP_STATUS_NOT_PROCESSED);

		return $response;
	}

	private function respondDispatchFailed(string $requestId, QueueEventDispatchException $exception): AjaxJson
	{
		$request = $this->getCallbackRequest();
		$this->logError('MartaAiNodeWebhook: Failed to dispatch callback event', [
			'uuid' => $requestId,
			'exception' => ($exception->getPrevious() ?? $exception)::class,
			...$this->getCorrelator()->buildLogContext(
				$this->getStringValue($request?->getHeader(self::HEADER_CUET_TASK_ID)),
				$this->getStringValue($request?->getHeader(self::HEADER_TRACE_ID)),
			),
		]);

		$errors = new ErrorCollection([new Error('AI node callback event was not dispatched', self::ERROR_DISPATCH_FAILED)]);
		$response = AjaxJson::createError($errors);
		$response->setStatus(self::HTTP_STATUS_DISPATCH_FAILED);

		return $response;
	}

	/**
	 * Every context value goes into the log line, so only verified values or lengths are passed.
	 */
	private function logError(string $message, array $context): void
	{
		$this->getTracedLogger()->error(ContextPlaceholders::append($message, $context), $context);
	}

	protected function getCorrelator(): AiNodeCallbackCorrelator
	{
		return ServiceLocator::getInstance()->get(AiNodeCallbackCorrelator::class);
	}

	/**
	 * The body of a callback correlated by the address is not signed: only the rejection code and
	 * message are taken from it, never the recipient or the response content.
	 */
	private function keepQueueRejectionFields(array $data): array
	{
		$error = $data['error'] ?? null;
		$code = is_array($error) ? ($error['code'] ?? null) : ($data['errorCode'] ?? null);
		$message = is_array($error) ? ($error['message'] ?? null) : ($data['errorMessage'] ?? $error);

		return [
			'error' => [
				'code' => $this->getStringValue($code),
				'message' => $this->getStringValue($message),
			],
		];
	}

	private function getCallbackRequest(): ?HttpRequest
	{
		$request = $this->getRequest() ?? Context::getCurrent()?->getRequest();

		return $request instanceof HttpRequest ? $request : null;
	}

	private function getStringValue(mixed $value): ?string
	{
		return is_string($value) ? $value : null;
	}

	/**
	 * Extract user ID from signed header
	 */
	protected function extractUserId(): ?int
	{
		try
		{
			$requestSignerService = $this->getRequestSignerService();
			$userId = $requestSignerService->getSignedIdFromHeader();

			return $requestSignerService->unsign($userId);
		}
		catch (BadSignatureException $e)
		{
			$this->getTracedLogger()->warning('Failed to extract userId from request', [
				'error' => $e->getMessage(),
			]);

			return null;
		}
	}

	/**
	 * Unsign UUID from response
	 */
	protected function unsignUuid(?string $signedUuid): ?string
	{
		if ($signedUuid === null)
		{
			return null;
		}

		try
		{
			return $this->getRequestSignerService()->unsignSessionId($signedUuid);
		}
		catch (BadSignatureException $e)
		{
			$this->getTracedLogger()->warning('Failed to unsign UUID from response', [
				'signedUuid' => $signedUuid,
				'error' => $e->getMessage(),
			]);

			return null;
		}
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	protected function getResultDecoder(): MartaNodeResultDecoder
	{
		return ServiceLocator::getInstance()->get(MartaNodeResultDecoder::class);
	}

	protected function getRawResponse(JsonPayload $payload): string
	{
		return (string)$payload->getRaw();
	}

	protected function getQueueResponseProcessor(): QueueResponseProcessor
	{
		return ServiceLocator::getInstance()->get(QueueResponseProcessor::class);
	}

	protected function getRequestSignerService(): RequestSignerService
	{
		return ServiceLocator::getInstance()->get(RequestSignerService::class);
	}
}
