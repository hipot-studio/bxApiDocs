<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\AiAssistant\Core\Dto\CallbackDataDto;
use Bitrix\AiAssistant\Core\Dto\ChatContextDto;
use Bitrix\AiAssistant\Core\Dto\SessionOriginDto;
use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Message\SourceData;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Repository\SessionRepository;
use Bitrix\AiAssistant\Core\Service\CallbackResultPostProcessor;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Core\Service\ContextualStatusResponseService;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\ScheduledTask\Enum\RunStatus;
use Bitrix\AiAssistant\ScheduledTask\Enum\ScheduleType;
use Bitrix\AiAssistant\ScheduledTask\Enum\TaskStatus;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRepository;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRunRepository;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Permission\Action;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

class ScheduledTaskCallbackService
{
	private const DEFAULT_ERROR_CODE = 'AI_SERVICE_ERROR';
	private const UNKNOWN_NOTIFICATION_RETRY_SECONDS = 300;
	private const UNKNOWN_EXPIRATION_SECONDS = 1800;
	private const METADATA_RECOVERY_TIMEOUT_SECONDS = 1800;

	/**
	 * ERROR_MESSAGE column size. Runs are updated with a raw conditional UPDATE, so the ORM
	 * field size never validates external callback text.
	 */
	private const ERROR_MESSAGE_MAX_LENGTH = 1000;
	private const CALLBACK_PAYLOAD_MAX_BYTES = 1_048_576;

	private ScheduledTaskRunRepository $runRepository;
	private ScheduledTaskRepository $taskRepository;
	private SessionRepository $sessionRepository;
	private ?TracedLogger $logger;
	private ScheduledTaskStateExtractor $stateExtractor;
	private Connection $connection;

	public function __construct(
		?ScheduledTaskRunRepository $runRepository = null,
		?ScheduledTaskRepository $taskRepository = null,
		?SessionRepository $sessionRepository = null,
		private readonly ?ContextualStatusResponseService $contextualStatusResponseService = null,
		?TracedLogger $logger = null,
		private readonly ?CallbackResultPostProcessor $callbackResultPostProcessor = null,
		?ScheduledTaskStateExtractor $stateExtractor = null,
		?Connection $connection = null,
	)
	{
		$this->runRepository = $runRepository ?? new ScheduledTaskRunRepository();
		$this->taskRepository = $taskRepository ?? new ScheduledTaskRepository();
		$this->sessionRepository = $sessionRepository ?? new SessionRepository();
		$this->logger = $logger;
		$this->stateExtractor = $stateExtractor ?? new ScheduledTaskStateExtractor($logger);
		$this->connection = $connection ?? Application::getConnection();
	}

	private function getTracedLogger(): TracedLogger
	{
		return $this->logger ??= ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	public function processSuccess(CallbackDataDto $callbackData): bool
	{
		$error = $callbackData->responseBody['error'] ?? null;

		return $this->process($callbackData, !$this->hasError($error));
	}

	public function processError(CallbackDataDto $callbackData): bool
	{
		return $this->process($callbackData, false);
	}

	public function canProcessIntermediateCallback(CallbackDataDto $callbackData): bool
	{
		$session = $callbackData->sessionData;
		if (
			!is_array($session)
			|| ($session['originType'] ?? null) !== SessionOriginDto::TYPE_SCHEDULED_TASK
		)
		{
			return false;
		}

		$contextId = (string)($session['contextId'] ?? '');
		$originId = (int)($session['originId'] ?? 0);
		if ($contextId === '' || $originId < 1)
		{
			return false;
		}

		$storedSession = $this->sessionRepository->getScheduledSessionData($contextId);
		if (
			($storedSession['ORIGIN_TYPE'] ?? null) !== SessionOriginDto::TYPE_SCHEDULED_TASK
			|| (int)($storedSession['ORIGIN_ID'] ?? 0) !== $originId
		)
		{
			return false;
		}

		$chatId = (int)($storedSession['CHAT_ID'] ?? 0);
		$userId = (int)($storedSession['USER_ID'] ?? 0);

		return $chatId > 0
			&& $userId > 0
			&& $this->hasChatAccess($chatId, $userId);
	}

	public function processTimeout(
		int $runId,
		RunStatus $expectedStatus,
		string $errorCode,
		string $errorMessage,
	): bool
	{
		$run = $this->runRepository->findById($runId);
		if ($run === null || ($run['STATUS'] ?? null) !== $expectedStatus->value)
		{
			return false;
		}

		$contextId = (string)($run['CONTEXT_ID'] ?? '');

		return $this->runWithCallbackLock(
			'run-' . $runId,
			fn(): bool => $this->processTimeoutLocked(
				$runId,
				$expectedStatus,
				$errorCode,
				$errorMessage,
				$contextId,
			),
		) ?? false;
	}

	public function processSubmissionFailure(
		int $runId,
		?string $contextId,
		string $errorCode,
		bool $keepSessionForLateCallback,
	): bool
	{
		if (!$this->persistSubmissionFailure(
			$runId,
			(string)$contextId,
			$errorCode,
			$keepSessionForLateCallback,
		))
		{
			return false;
		}

		$this->runWithCallbackLock(
			'run-' . $runId,
			fn(): bool => $this->processSubmissionFailureLocked(
				$runId,
				(string)$contextId,
				$keepSessionForLateCallback,
			),
		);

		// The claim above is the durable hand-off. Publication/finalization may be
		// completed now or by recovery when the zero-time lock is busy.
		return true;
	}

	private function persistSubmissionFailure(
		int $runId,
		string $contextId,
		string $errorCode,
		bool $keepSessionForLateCallback,
	): bool
	{
		$now = new DateTime();
		$errorMessage = $this->getSubmissionFailureMessage($keepSessionForLateCallback, $errorCode);
		$fields = [
			'ERROR_CODE' => $errorCode,
			'ERROR_MESSAGE' => mb_substr($errorMessage, 0, self::ERROR_MESSAGE_MAX_LENGTH),
		];
		if ($contextId !== '')
		{
			$fields['CONTEXT_ID'] = $contextId;
		}

		$targetStatus = $keepSessionForLateCallback ? RunStatus::Unknown : RunStatus::Completing;
		if ($keepSessionForLateCallback)
		{
			$fields['FINISHED_AT'] = clone $now;
			$fields['AVAILABLE_AT'] = $this->after($now, self::UNKNOWN_NOTIFICATION_RETRY_SECONDS);
		}
		else
		{
			// An Unknown run may already point past its original placeholder to a diagnostic.
			// Clear the old baseline so the locked phase adopts the current message before
			// replacing it with the definitive rejection.
			$fields['PENDING_MESSAGE_ID'] = null;
			$fields['AVAILABLE_AT'] = null;
		}

		if ($this->runRepository->transitionStatus($runId, RunStatus::Sending, $targetStatus, $fields))
		{
			return true;
		}

		$run = $this->runRepository->findById($runId);
		$status = RunStatus::tryFrom((string)($run['STATUS'] ?? ''));
		if (!$keepSessionForLateCallback && $status === RunStatus::Unknown)
		{
			return $this->runRepository->transitionStatus(
				$runId,
				RunStatus::Unknown,
				RunStatus::Completing,
				$fields,
			);
		}
		if ($status === $targetStatus)
		{
			return $targetStatus !== RunStatus::Completing
				|| trim((string)($run['ERROR_CODE'] ?? '')) !== '';
		}

		return $status !== null && $this->isTerminal($status->value);
	}

	private function processSubmissionFailureLocked(
		int $runId,
		string $contextId,
		bool $keepSessionForLateCallback,
	): bool
	{
		$run = $this->runRepository->findById($runId);
		if ($run === null)
		{
			return false;
		}

		$status = RunStatus::tryFrom((string)($run['STATUS'] ?? ''));
		if ($status === null)
		{
			return false;
		}
		if ($this->isTerminal($status->value))
		{
			if ($contextId !== '')
			{
				$this->sessionRepository->deleteSession($contextId);
			}

			return true;
		}

		if ($keepSessionForLateCallback)
		{
			return $status === RunStatus::Unknown
				&& $this->processUnknownLocked($runId, $contextId, new DateTime());
		}

		$errorCode = trim((string)($run['ERROR_CODE'] ?? ''));
		if ($status !== RunStatus::Completing || $errorCode === '')
		{
			return false;
		}

		return $this->recoverCompletingLocked(
			$run,
			$contextId,
			$errorCode,
			(string)($run['ERROR_MESSAGE'] ?? $errorCode),
		);
	}

	private function getSubmissionFailureMessage(bool $keepSessionForLateCallback, string $fallback): string
	{
		$message = Loc::getMessage(
			$keepSessionForLateCallback
				? 'AIASSISTANT_SCHEDULED_TASK_SUBMIT_UNKNOWN'
				: 'AIASSISTANT_SCHEDULED_TASK_SUBMIT_REJECTED',
		);

		return is_string($message) && $message !== '' ? $message : $fallback;
	}

	private function process(CallbackDataDto $callbackData, bool $isSuccessful): bool
	{
		$session = $callbackData->sessionData;
		$contextId = is_array($session) ? (string)($session['contextId'] ?? '') : '';
		$runId = is_array($session) ? (int)($session['originId'] ?? 0) : 0;
		if ($contextId === '' || $runId <= 0)
		{
			return false;
		}

		return $this->runWithCallbackLock(
			'run-' . $runId,
			fn(): bool => $this->processLocked(
				$callbackData,
				$contextId,
				$runId,
				$isSuccessful,
			),
		) ?? false;
	}

	private function processLocked(
		CallbackDataDto $callbackData,
		string $contextId,
		int $runId,
		bool $isSuccessful,
	): bool
	{

		$run = $this->runRepository->findById($runId);
		if ($run === null || $this->isTerminal((string)($run['STATUS'] ?? '')))
		{
			$this->getTracedLogger()->info('Duplicate scheduled task callback suppressed', [
				'runId' => $runId,
				'contextId' => $contextId,
			]);
			$this->sessionRepository->deleteSession($contextId);

			return true;
		}

		if (($run['CONTEXT_ID'] ?? null) !== null && (string)$run['CONTEXT_ID'] !== $contextId)
		{
			return false;
		}

		$status = RunStatus::tryFrom((string)($run['STATUS'] ?? ''));
		if ($status === null)
		{
			return false;
		}
		$storedSession = $this->sessionRepository->getScheduledSessionData($contextId);
		if ($storedSession === [])
		{
			return false;
		}
		$accessResult = $this->finalizeIfChatAccessRevoked($run, $storedSession, $contextId, $status);
		if ($accessResult !== null)
		{
			return $accessResult;
		}

		$incomingIsSuccessful = $isSuccessful;
		$callbackPayload = null;
		if ($incomingIsSuccessful && in_array($status, [RunStatus::WaitingCallback, RunStatus::Unknown], true))
		{
			$callbackPayload = $this->encodeCallbackPayload(
				$callbackData->responseBody,
				(int)($run['TASK_ID'] ?? 0),
				$runId,
			);
			if ($callbackPayload === null)
			{
				return false;
			}
		}

		[$errorCode, $errorText] = $incomingIsSuccessful
			? ['', '']
			: $this->normalizeError($callbackData->responseBody['error'] ?? null);
		if (in_array($status, [RunStatus::WaitingCallback, RunStatus::Unknown], true))
		{
			$claimFields = [
				// Zero records an accepted callback with no initial placeholder; null is unclaimed.
				'PENDING_MESSAGE_ID' => (int)($storedSession['AGENT_MESSAGE_ID'] ?? 0),
				'CALLBACK_PAYLOAD' => $callbackPayload,
				'ERROR_CODE' => $incomingIsSuccessful ? null : $errorCode,
				'ERROR_MESSAGE' => $incomingIsSuccessful ? null : $errorText,
				'AVAILABLE_AT' => null,
			];
			if (!$this->runRepository->transitionStatus(
				$runId,
				$status,
				RunStatus::Completing,
				$claimFields,
			))
			{
				return false;
			}
			$run = [...$run, ...$claimFields, 'STATUS' => RunStatus::Completing->value];
		}
		elseif ($status !== RunStatus::Completing)
		{
			return false;
		}

		$isSuccessful = trim((string)($run['ERROR_CODE'] ?? '')) === '';
		$errorCode = $isSuccessful ? '' : (string)$run['ERROR_CODE'];
		$errorText = $isSuccessful ? '' : (string)($run['ERROR_MESSAGE'] ?? $errorCode);
		$currentMessageId = (int)($storedSession['AGENT_MESSAGE_ID'] ?? 0);
		$alreadyPublished = $this->isResultPublished($run, $storedSession, $contextId);
		if ($alreadyPublished === null)
		{
			return false;
		}
		$responseBody = $callbackData->responseBody;
		$durableResponseBody = null;
		if ($isSuccessful)
		{
			$storedResponseBody = $this->decodeCallbackPayload($run['CALLBACK_PAYLOAD'] ?? null, $runId);
			if ($storedResponseBody === null && !$alreadyPublished)
			{
				if (!$incomingIsSuccessful)
				{
					return false;
				}

				$callbackPayload = $this->encodeCallbackPayload(
					$callbackData->responseBody,
					(int)($run['TASK_ID'] ?? 0),
					$runId,
				);
				if ($callbackPayload === null || !$this->runRepository->transitionStatus(
					$runId,
					RunStatus::Completing,
					RunStatus::Completing,
					['CALLBACK_PAYLOAD' => $callbackPayload],
				))
				{
					return false;
				}
				$run['CALLBACK_PAYLOAD'] = $callbackPayload;
				$storedResponseBody = $this->decodeCallbackPayload($callbackPayload, $runId);
			}

			if ($storedResponseBody !== null)
			{
				$responseBody = $storedResponseBody;
				$durableResponseBody = $storedResponseBody;
			}
		}
		else
		{
			$responseBody['error'] = ['code' => $errorCode, 'fallback_text' => $errorText];
		}
		$task = $this->taskRepository->findById((int)($run['TASK_ID'] ?? 0));
		$resultMessageId = $alreadyPublished ? $currentMessageId : null;
		if (!$alreadyPublished)
		{
			$body = $isSuccessful
				? (string)($responseBody['text'] ?? '')
				: $errorText;
			$text = $this->buildResultText($body, $isSuccessful);

			$publishedMessageId = $this->publishResult(
				$currentMessageId ?: null,
				$callbackData->chatContext->chatId,
				$text,
				$contextId,
				$responseBody,
				$callbackData->chatContext,
			);
			if ($publishedMessageId === null)
			{
				return false;
			}
			$resultMessageId = $publishedMessageId;
		}

		$postProcessCallbackData = null;
		if ($isSuccessful && $durableResponseBody !== null && $resultMessageId !== null)
		{
			$postProcessCallbackData = new CallbackDataDto(
				$callbackData->chatContext,
				$responseBody,
				$callbackData->sessionData,
			);
		}

		if (!$this->finalizeCompletingRun(
			$run,
			$task,
			$isSuccessful,
			$errorCode,
			$errorText,
			$contextId,
			$responseBody,
		))
		{
			return false;
		}

		if ($postProcessCallbackData !== null && $resultMessageId !== null)
		{
			$this->postProcessResultBestEffort($postProcessCallbackData, $resultMessageId, $runId);
		}

		return true;
	}

	protected function runWithCallbackLock(string $lockId, callable $operation): ?bool
	{
		$connection = Application::getConnection();
		$lockKey = 'aiassistant_scheduled_callback_' . sha1($lockId);
		if (!$connection->lock($lockKey, 0))
		{
			return null;
		}

		try
		{
			return $operation();
		}
		finally
		{
			$connection->unlock($lockKey);
		}
	}

	private function processTimeoutLocked(
		int $runId,
		RunStatus $expectedStatus,
		string $errorCode,
		string $errorMessage,
		string $contextId,
	): bool
	{
		$run = $this->runRepository->findById($runId);
		if ($run === null || ($run['STATUS'] ?? null) !== $expectedStatus->value)
		{
			return false;
		}

		if ($expectedStatus === RunStatus::Completing)
		{
			return $this->recoverCompletingLocked($run, $contextId, $errorCode, $errorMessage);
		}

		return $this->moveToUnknownLocked($run, $expectedStatus, $errorCode, $errorMessage, $contextId);
	}

	public function processUnknown(int $runId, DateTime $now): bool
	{
		$run = $this->runRepository->findById($runId);
		if ($run === null || ($run['STATUS'] ?? null) !== RunStatus::Unknown->value)
		{
			return false;
		}

		$contextId = (string)($run['CONTEXT_ID'] ?? '');

		return $this->runWithCallbackLock(
			'run-' . $runId,
			fn(): bool => $this->processUnknownLocked($runId, $contextId, $now),
		) ?? false;
	}

	private function moveToUnknownLocked(
		array $run,
		RunStatus $expectedStatus,
		string $errorCode,
		string $errorMessage,
		string $contextId,
	): bool
	{
		$runId = (int)($run['ID'] ?? 0);
		$session = $contextId !== ''
			? $this->sessionRepository->getScheduledSessionData($contextId)
			: $this->sessionRepository->getScheduledSessionByRunId($runId);
		$contextId = $contextId ?: (string)($session['CONTEXT_ID'] ?? '');
		$accessResult = $this->finalizeIfChatAccessRevoked($run, $session, $contextId, $expectedStatus);
		if ($accessResult !== null)
		{
			return $accessResult;
		}
		$now = new DateTime();
		$fields = [
			'ERROR_CODE' => $errorCode,
			'ERROR_MESSAGE' => mb_substr($errorMessage, 0, self::ERROR_MESSAGE_MAX_LENGTH),
			'PENDING_MESSAGE_ID' => $session === [] ? null : (int)($session['AGENT_MESSAGE_ID'] ?? 0),
			'FINISHED_AT' => clone $now,
			'AVAILABLE_AT' => $this->after($now, self::UNKNOWN_NOTIFICATION_RETRY_SECONDS),
		];
		if ($contextId !== '')
		{
			$fields['CONTEXT_ID'] = $contextId;
		}

		$marked = $this->runRepository->transitionStatus(
			$runId,
			$expectedStatus,
			RunStatus::Unknown,
			$fields,
		);
		if ($marked)
		{
			$run = [...$run, ...$fields, 'STATUS' => RunStatus::Unknown->value];
			$this->publishUnknownDiagnostic($run, $session, $contextId, $now);
			$this->getTracedLogger()->warning('Scheduled task run marked unknown', [
				'runId' => $runId,
				'errorCode' => $errorCode,
			]);
		}

		return $marked;
	}

	private function processUnknownLocked(int $runId, string $contextId, DateTime $now): bool
	{
		$run = $this->runRepository->findById($runId);
		if ($run === null || ($run['STATUS'] ?? null) !== RunStatus::Unknown->value)
		{
			return false;
		}

		$session = $contextId !== ''
			? $this->sessionRepository->getScheduledSessionData($contextId)
			: $this->sessionRepository->getScheduledSessionByRunId($runId);
		$contextId = $contextId ?: (string)($session['CONTEXT_ID'] ?? '');
		$run = $this->persistPendingMessageBaseline($run, RunStatus::Unknown, $session, $contextId);
		if ($run === null)
		{
			return false;
		}
		$accessResult = $this->finalizeIfChatAccessRevoked($run, $session, $contextId, RunStatus::Unknown);
		if ($accessResult !== null)
		{
			return $accessResult;
		}

		$unknownSince = $run['FINISHED_AT'] instanceof DateTime ? $run['FINISHED_AT'] : $now;
		$deadline = $this->after($unknownSince, self::UNKNOWN_EXPIRATION_SECONDS);
		if ($now->getTimestamp() < $deadline->getTimestamp())
		{
			return $this->publishUnknownDiagnostic($run, $session, $contextId, $now);
		}

		$alreadyPublished = $this->isResultPublished($run, $session, $contextId);
		if ($alreadyPublished === false && $session !== [])
		{
			if ($this->publishStoredError(
				$this->taskRepository->findById((int)($run['TASK_ID'] ?? 0)),
				$run,
				$session,
				$contextId,
				(string)($run['ERROR_CODE'] ?? self::DEFAULT_ERROR_CODE),
				(string)($run['ERROR_MESSAGE'] ?? self::DEFAULT_ERROR_CODE),
			) === null)
			{
				return $this->runRepository->transitionStatus(
					$runId,
					RunStatus::Unknown,
					RunStatus::Unknown,
					['AVAILABLE_AT' => $this->after($now, self::UNKNOWN_NOTIFICATION_RETRY_SECONDS)],
				);
			}
		}

		$task = $this->taskRepository->findById((int)($run['TASK_ID'] ?? 0));
		$errorCode = (string)($run['ERROR_CODE'] ?? self::DEFAULT_ERROR_CODE);
		$errorMessage = (string)($run['ERROR_MESSAGE'] ?? $errorCode);
		if (!$this->finishTask($task, $run, false, $errorCode))
		{
			return false;
		}

		if (!$this->runRepository->transitionStatus(
			$runId,
			RunStatus::Unknown,
			RunStatus::Failed,
			[
				'FINISHED_AT' => clone $now,
				'AVAILABLE_AT' => null,
				'PENDING_MESSAGE_ID' => null,
				'ERROR_CODE' => $errorCode,
				'ERROR_MESSAGE' => $errorMessage,
			],
		))
		{
			return false;
		}

		if ($contextId !== '')
		{
			$this->sessionRepository->deleteSession($contextId);
		}

		return true;
	}

	private function recoverCompletingLocked(
		array $run,
		string $contextId,
		string $lostErrorCode,
		string $lostErrorMessage,
	): bool
	{
		$runId = (int)($run['ID'] ?? 0);
		$session = $contextId !== ''
			? $this->sessionRepository->getScheduledSessionData($contextId)
			: $this->sessionRepository->getScheduledSessionByRunId($runId);
		$contextId = $contextId ?: (string)($session['CONTEXT_ID'] ?? '');
		$storedErrorCode = trim((string)($run['ERROR_CODE'] ?? ''));
		$isSuccessful = $storedErrorCode === '';
		$errorCode = $storedErrorCode;
		$errorMessage = (string)($run['ERROR_MESSAGE'] ?? $storedErrorCode);
		$run = $this->persistPendingMessageBaseline($run, RunStatus::Completing, $session, $contextId);
		if ($run === null)
		{
			return false;
		}
		// Keep ambiguous messages intact: a missing metadata row does not prove non-delivery.
		// UPDATED_AT remains unchanged on these retries, so the wait has a fixed deadline.
		$alreadyPublished = $this->isResultPublished($run, $session, $contextId);
		if ($alreadyPublished === null)
		{
			$updatedAt = $run['UPDATED_AT'] ?? null;
			if (!$updatedAt instanceof DateTime || time() < $updatedAt->getTimestamp() + self::METADATA_RECOVERY_TIMEOUT_SECONDS)
			{
				return false;
			}

			return $this->finalizeCompletingRun(
				$run,
				$this->taskRepository->findById((int)($run['TASK_ID'] ?? 0)),
				false,
				'RESULT_METADATA_UNAVAILABLE',
				'Unable to verify result delivery: message metadata unavailable',
				$contextId,
			);
		}

		$accessResult = $this->finalizeIfChatAccessRevoked(
			$run,
			$session,
			$contextId,
			RunStatus::Completing,
		);
		if ($accessResult !== null)
		{
			return $accessResult;
		}
		$task = $this->taskRepository->findById((int)($run['TASK_ID'] ?? 0));
		$currentMessageId = (int)($session['AGENT_MESSAGE_ID'] ?? 0);
		$responseBody = $isSuccessful
			? $this->decodeCallbackPayload($run['CALLBACK_PAYLOAD'] ?? null, $runId)
			: null;
		$resultMessageId = $alreadyPublished ? $currentMessageId : null;

		if (!$alreadyPublished)
		{
			if ($session === [])
			{
				$isSuccessful = false;
				$errorCode = $storedErrorCode !== '' ? $storedErrorCode : $lostErrorCode;
				$errorMessage = $storedErrorCode !== '' ? $errorMessage : $lostErrorMessage;
			}
			elseif ($isSuccessful && $responseBody !== null)
			{
				$chatContext = $this->buildChatContext($session, $contextId);
				$resultMessageId = $this->publishResult(
					$currentMessageId ?: null,
					$chatContext->chatId,
					$this->buildResultText((string)($responseBody['text'] ?? ''), true),
					$contextId,
					$responseBody,
					$chatContext,
				);
				if ($resultMessageId === null)
				{
					return false;
				}
			}
			else
			{
				if ($isSuccessful)
				{
					$isSuccessful = false;
					$errorCode = $lostErrorCode;
					$errorMessage = $lostErrorMessage;
				}

				if ($this->publishStoredError(
					$task,
					$run,
					$session,
					$contextId,
					$errorCode,
					$errorMessage,
				) === null)
				{
					return false;
				}
			}
		}

		$postProcessCallbackData = null;
		if ($isSuccessful && $responseBody !== null && $resultMessageId !== null)
		{
			$chatContext = $this->buildChatContext($session, $contextId);
			$postProcessCallbackData = new CallbackDataDto(
				$chatContext,
				$responseBody,
				$this->buildCallbackSessionData($session, $contextId),
			);
		}
		if ($isSuccessful && $responseBody === null && $alreadyPublished)
		{
			$this->getTracedLogger()->error('Scheduled task state unavailable on recovery', [
				'reason' => 'callbackPayloadUnavailable',
				'taskId' => (int)($run['TASK_ID'] ?? 0),
				'runId' => $runId,
			]);
		}
		if (!$this->finalizeCompletingRun(
			$run,
			$task,
			$isSuccessful,
			$errorCode,
			$errorMessage,
			$contextId,
			$responseBody,
		))
		{
			return false;
		}

		if ($postProcessCallbackData !== null && $resultMessageId !== null)
		{
			$this->postProcessResultBestEffort($postProcessCallbackData, $resultMessageId, $runId);
		}

		return true;
	}

	private function persistPendingMessageBaseline(
		array $run,
		RunStatus $status,
		array $session,
		string $contextId,
	): ?array
	{
		$currentMessageId = (int)($session['AGENT_MESSAGE_ID'] ?? 0);
		if (isset($run['PENDING_MESSAGE_ID']) || $session === [])
		{
			return $run;
		}

		$fields = ['PENDING_MESSAGE_ID' => $currentMessageId];
		if ($contextId !== '')
		{
			$fields['CONTEXT_ID'] = $contextId;
		}
		if (!$this->runRepository->transitionStatus((int)$run['ID'], $status, $status, $fields))
		{
			return null;
		}

		return [...$run, ...$fields];
	}

	private function publishUnknownDiagnostic(
		array $run,
		array $session,
		string $contextId,
		DateTime $now,
	): bool
	{
		$runId = (int)($run['ID'] ?? 0);
		$unknownSince = $run['FINISHED_AT'] instanceof DateTime ? $run['FINISHED_AT'] : $now;
		$deadline = $this->after($unknownSince, self::UNKNOWN_EXPIRATION_SECONDS);
		$alreadyPublished = $this->isResultPublished($run, $session, $contextId);
		$published = $alreadyPublished === true;
		if ($alreadyPublished === false && $session !== [])
		{
			$task = $this->taskRepository->findById((int)($run['TASK_ID'] ?? 0));
			$published = $this->publishStoredError(
				$task,
				$run,
				$session,
				$contextId,
				(string)($run['ERROR_CODE'] ?? self::DEFAULT_ERROR_CODE),
				(string)($run['ERROR_MESSAGE'] ?? self::DEFAULT_ERROR_CODE),
			) !== null;
		}

		$nextAttempt = $published
			? $deadline
			: $this->after($now, self::UNKNOWN_NOTIFICATION_RETRY_SECONDS);
		if ($nextAttempt->getTimestamp() > $deadline->getTimestamp())
		{
			$nextAttempt = $deadline;
		}

		return $this->runRepository->transitionStatus(
			$runId,
			RunStatus::Unknown,
			RunStatus::Unknown,
			['AVAILABLE_AT' => $nextAttempt],
		);
	}

	private function publishStoredError(
		?array $task,
		array $run,
		array $session,
		string $contextId,
		string $errorCode,
		string $errorMessage,
	): ?int
	{
		if ($contextId === '' || $session === [])
		{
			return null;
		}

		$chatContext = $this->buildChatContext($session, $contextId);

		return $this->publishResult(
			(int)($session['AGENT_MESSAGE_ID'] ?? 0) ?: null,
			$chatContext->chatId,
			$this->buildResultText($errorMessage, false),
			$contextId,
			[
				'error' => [
					'code' => $errorCode,
					'fallback_text' => $errorMessage,
				],
			],
			$chatContext,
		);
	}

	private function buildChatContext(array $session, string $contextId): ChatContextDto
	{
		return new ChatContextDto(
			(int)$session['CHAT_ID'],
			(int)$session['USER_ID'],
			(int)($session['BOT_ID'] ?? ImBot::getBotId()),
			(int)$session['MESSAGE_ID'],
			$contextId,
			ImBot::shouldReplyToParent((int)$session['MESSAGE_ID']),
		);
	}

	private function buildCallbackSessionData(array $session, string $contextId): array
	{
		return [
			'contextId' => $contextId,
			'chatId' => (int)($session['CHAT_ID'] ?? 0),
			'userId' => (int)($session['USER_ID'] ?? 0),
			'messageId' => (int)($session['MESSAGE_ID'] ?? 0),
			'agentMessageId' => isset($session['AGENT_MESSAGE_ID']) ? (int)$session['AGENT_MESSAGE_ID'] : null,
			'botId' => isset($session['BOT_ID']) ? (int)$session['BOT_ID'] : null,
			'originType' => $session['ORIGIN_TYPE'] ?? null,
			'originId' => isset($session['ORIGIN_ID']) ? (int)$session['ORIGIN_ID'] : null,
		];
	}

	private function encodeCallbackPayload(array $responseBody, int $taskId, int $runId): ?string
	{
		$responseBody = $this->withValidatedState($responseBody, $taskId, $runId);
		if (is_array($responseBody['sources'] ?? null))
		{
			$responseBody['sources'] = array_values(array_filter(array_map(
				static function (mixed $source): ?array {
					if ($source instanceof SourceData)
					{
						return [
							'id' => $source->id,
							'url' => $source->url,
							'title' => $source->title,
							'description' => $source->description,
						];
					}

					return is_array($source) ? $source : null;
				},
				$responseBody['sources'],
			)));
		}

		$payload = $this->encodeResponseBody($responseBody, $runId);
		if ($payload === null)
		{
			return null;
		}

		$payloadBytes = strlen($payload);
		$maxBytes = $this->getCallbackPayloadMaxBytes();
		$state = $responseBody[ScheduledTaskStateExtractor::VALIDATED_STATE_KEY] ?? null;
		if ($payloadBytes > $maxBytes && is_string($state))
		{
			// The state must not cost the delivery of the result.
			unset($responseBody[ScheduledTaskStateExtractor::VALIDATED_STATE_KEY]);
			$payloadWithoutState = $this->encodeResponseBody($responseBody, $runId);
			if ($payloadWithoutState !== null && strlen($payloadWithoutState) <= $maxBytes)
			{
				$this->stateExtractor->logPayloadLimitRejection(
					$taskId,
					$runId,
					strlen($state),
					$payloadBytes,
					$maxBytes,
				);

				return $payloadWithoutState;
			}
		}

		if ($payloadBytes > $maxBytes)
		{
			$this->getTracedLogger()->error('Scheduled task callback payload exceeds durable limit', [
				'runId' => $runId,
				'payloadBytes' => $payloadBytes,
				'maxBytes' => $maxBytes,
			]);

			return null;
		}

		return $payload;
	}

	private function encodeResponseBody(array $responseBody, int $runId): ?string
	{
		try
		{
			return Json::encode($responseBody);
		}
		catch (\Throwable $exception)
		{
			$this->getTracedLogger()->error('Failed to encode scheduled task callback payload', [
				'runId' => $runId,
				'error' => $exception->getMessage(),
			]);

			return null;
		}
	}

	/**
	 * A rejected state must not fail the durable payload limit: only the checked value is stored,
	 * encoded, so that recovery also gets the object shape the AI service sent.
	 */
	private function withValidatedState(array $responseBody, int $taskId, int $runId): array
	{
		if (!array_key_exists(ScheduledTaskStateExtractor::STATE_KEY, $responseBody))
		{
			return $responseBody;
		}

		$state = $this->stateExtractor->validate(
			$responseBody[ScheduledTaskStateExtractor::STATE_KEY],
			$taskId,
			$runId,
			($responseBody[ScheduledTaskStateExtractor::SHAPE_PRESERVED_KEY] ?? false) === true,
		);
		unset(
			$responseBody[ScheduledTaskStateExtractor::STATE_KEY],
			$responseBody[ScheduledTaskStateExtractor::SHAPE_PRESERVED_KEY],
		);
		if ($state !== null)
		{
			$responseBody[ScheduledTaskStateExtractor::VALIDATED_STATE_KEY] = $state;
		}

		return $responseBody;
	}

	private function decodeCallbackPayload(mixed $payload, int $runId): ?array
	{
		if (!is_string($payload) || $payload === '')
		{
			return null;
		}

		try
		{
			$responseBody = Json::decode($payload);
		}
		catch (\Throwable $exception)
		{
			$this->getTracedLogger()->error('Failed to decode scheduled task callback payload', [
				'runId' => $runId,
				'error' => $exception->getMessage(),
			]);

			return null;
		}
		if (!is_array($responseBody))
		{
			return null;
		}

		if (is_array($responseBody['sources'] ?? null))
		{
			$responseBody['sources'] = array_values(array_map(
				static fn(array $source): SourceData => SourceData::fromArray($source),
				array_filter($responseBody['sources'], 'is_array'),
			));
		}

		return $responseBody;
	}

	protected function getCallbackPayloadMaxBytes(): int
	{
		return self::CALLBACK_PAYLOAD_MAX_BYTES;
	}

	protected function postProcessResult(CallbackDataDto $callbackData, int $messageId): void
	{
		$this->getCallbackResultPostProcessor()->process($callbackData, $messageId);
	}

	private function postProcessResultBestEffort(
		CallbackDataDto $callbackData,
		int $messageId,
		int $runId,
	): void
	{
		try
		{
			if (!$this->hasChatAccess(
				$callbackData->chatContext->chatId,
				$callbackData->chatContext->userId,
			))
			{
				return;
			}

			$this->postProcessResult($callbackData, $messageId);
		}
		catch (\Throwable $exception)
		{
			$this->getTracedLogger()->error('Scheduled task callback post-processing failed', [
				'runId' => $runId,
				'messageId' => $messageId,
				'error' => $exception->getMessage(),
			]);
		}
	}

	private function finalizeCompletingRun(
		array $run,
		?array $task,
		bool $isSuccessful,
		string $errorCode,
		string $errorMessage,
		string $contextId,
		?array $responseBody = null,
	): bool
	{
		$runId = (int)$run['ID'];
		$finishedAt = new DateTime();
		$state = $isSuccessful && $task !== null
			? $this->stateExtractor->extract($responseBody, (int)$task['ID'], $runId)
			: null;

		$this->connection->startTransaction();
		try
		{
			$isFinalized = $this->finishTask($task, $run, $isSuccessful, $errorCode)
				&& (!$isSuccessful || $this->writeSuccessState($task, $run, $state, $finishedAt))
				&& $this->runRepository->transitionStatus(
					$runId,
					RunStatus::Completing,
					$isSuccessful ? RunStatus::Succeeded : RunStatus::Failed,
					[
						'FINISHED_AT' => $finishedAt,
						'AVAILABLE_AT' => null,
						'PENDING_MESSAGE_ID' => null,
						'CALLBACK_PAYLOAD' => null,
						'ERROR_CODE' => $isSuccessful ? null : $errorCode,
						'ERROR_MESSAGE' => $isSuccessful ? null : $errorMessage,
					],
				);
		}
		catch (\Throwable $exception)
		{
			$this->connection->rollbackTransaction();
			$this->getTracedLogger()->error('Scheduled task run finalization failed', [
				'runId' => $runId,
				'error' => $exception->getMessage(),
			]);

			return false;
		}

		if (!$isFinalized)
		{
			$this->connection->rollbackTransaction();
			$this->getTracedLogger()->warning('Scheduled task run finalization rolled back', [
				'taskId' => (int)($run['TASK_ID'] ?? 0),
				'runId' => $runId,
			]);

			return false;
		}
		$this->connection->commitTransaction();

		if ($contextId !== '')
		{
			$this->sessionRepository->deleteSession($contextId);
		}

		return true;
	}

	private function writeSuccessState(?array $task, array $run, ?string $state, DateTime $succeededAt): bool
	{
		if ($task === null)
		{
			return true;
		}

		$taskId = (int)$task['ID'];
		$runStartedAt = ($run['STARTED_AT'] ?? null) instanceof DateTime ? $run['STARTED_AT'] : null;
		if ($this->taskRepository->updateSuccessState($taskId, $state, $succeededAt, $runStartedAt))
		{
			return true;
		}

		$stored = $this->taskRepository->findStateById($taskId);
		if ($stored === null)
		{
			return false;
		}

		// The task exists, so it keeps a success of a run started not earlier than this one
		// (or any success, when this run has no start time). The run still succeeds.
		$lastSuccessAt = $stored['LAST_SUCCESS_AT'] ?? null;
		$this->getTracedLogger()->warning('Scheduled task state kept for an outdated run', [
			'taskId' => $taskId,
			'runId' => (int)$run['ID'],
			'lastSuccessRunId' => $lastSuccessAt instanceof DateTime
				? $this->runRepository->findSucceededIdByFinishedAt($taskId, $lastSuccessAt)
				: null,
			'lastSuccessAt' => ScheduledTaskOutputFormatter::formatUtc($lastSuccessAt),
		]);

		return true;
	}

	/**
	 * A scheduled request may outlive the owner's membership. Once access is revoked, the
	 * callback becomes a permanent delivery failure: do not let the bot publish on the user's
	 * behalf, stop the current task version, and best-effort remove the unresolved placeholder.
	 */
	private function finalizeIfChatAccessRevoked(
		array $run,
		array $session,
		string $contextId,
		RunStatus $status,
	): ?bool
	{
		if ($session === [])
		{
			return null;
		}

		$chatId = (int)($session['CHAT_ID'] ?? 0);
		$userId = (int)($session['USER_ID'] ?? 0);
		if ($this->hasChatAccess($chatId, $userId))
		{
			return null;
		}

		$runId = (int)($run['ID'] ?? 0);
		$currentMessageId = (int)($session['AGENT_MESSAGE_ID'] ?? 0);
		if ($status === RunStatus::Completing)
		{
			$alreadyPublished = $this->isResultPublished($run, $session, $contextId);
			if ($alreadyPublished === null)
			{
				return false;
			}
			if ($alreadyPublished)
			{
				// Preserve a result delivered before access was revoked; post-processing checks access again.
				return null;
			}
		}

		$errorCode = DeliveryTargetResolver::ERROR_DELIVERY_CHAT_ACCESS_DENIED;
		if ($status !== RunStatus::Completing)
		{
			$fields = [
				'PENDING_MESSAGE_ID' => $currentMessageId > 0 ? $currentMessageId : null,
				'CALLBACK_PAYLOAD' => null,
				'ERROR_CODE' => $errorCode,
				'ERROR_MESSAGE' => $errorCode,
				'AVAILABLE_AT' => null,
			];
			if ($contextId !== '')
			{
				$fields['CONTEXT_ID'] = $contextId;
			}
			if (!$this->runRepository->transitionStatus(
				$runId,
				$status,
				RunStatus::Completing,
				$fields,
			))
			{
				return false;
			}
			$run = [...$run, ...$fields, 'STATUS' => RunStatus::Completing->value];
		}
		elseif ((int)($run['PENDING_MESSAGE_ID'] ?? 0) < 1 && $currentMessageId > 0)
		{
			$run = $this->persistPendingMessageBaseline(
				$run,
				RunStatus::Completing,
				$session,
				$contextId,
			);
			if ($run === null)
			{
				return false;
			}
		}

		if (
			$currentMessageId > 0
			&& (
				(int)($run['PENDING_MESSAGE_ID'] ?? 0) === $currentMessageId
				|| (
					(int)($run['PENDING_MESSAGE_ID'] ?? 0) === 0
					&& $this->hasContextualMessageType($currentMessageId, $contextId, MessageType::PendingResponse)
				)
			)
		)
		{
			$this->deletePendingMessage($currentMessageId);
		}

		return $this->finalizeCompletingRun(
			$run,
			$this->taskRepository->findById((int)($run['TASK_ID'] ?? 0)),
			false,
			$errorCode,
			$errorCode,
			$contextId,
		);
	}

	private function after(DateTime $dateTime, int $seconds): DateTime
	{
		return DateTime::createFromTimestamp($dateTime->getTimestamp() + $seconds);
	}

	private function isResultPublished(array $run, array $session, string $contextId): ?bool
	{
		$pendingId = $run['PENDING_MESSAGE_ID'] ?? null;
		$currentId = (int)($session['AGENT_MESSAGE_ID'] ?? 0);
		if ($pendingId === null || $currentId < 1 || $currentId === (int)$pendingId)
		{
			return false;
		}
		if ((int)$pendingId > 0)
		{
			return true;
		}

		// With no initial placeholder a positive pointer can also be a late status message.
		// Only the final message's persisted metadata proves that delivery already happened.
		$params = ServiceLocator::getInstance()->get(MessageParamsRepository::class)->getMessageParams($currentId);
		if (($params[SendContextualStatus::CONTEXT_ID_KEY] ?? null) !== $contextId)
		{
			return null;
		}

		// Unknown metadata may be a transient read failure. Retry instead of duplicating an answer.
		return match ($params['messageType'] ?? null) {
			MessageType::Default->value, MessageType::ErrorMessage->value => true,
			MessageType::PendingResponse->value => false,
			default => null,
		};
	}

	private function hasContextualMessageType(int $messageId, string $contextId, MessageType $type): bool
	{
		$params = ServiceLocator::getInstance()->get(MessageParamsRepository::class)->getMessageParams($messageId);

		return ($params['messageType'] ?? null) === $type->value
			&& ($params[SendContextualStatus::CONTEXT_ID_KEY] ?? null) === $contextId;
	}

	protected function publishResult(
		?int $pendingMessageId,
		int $chatId,
		string $text,
		?string $contextId,
		array $responseBody,
		ChatContextDto $chatContext,
	): ?int
	{
		return $this->getContextualStatusResponseService()->replacePlaceholderWithFreshAnswer(
			$pendingMessageId,
			$chatId,
			$text,
			$contextId,
			$responseBody,
			$chatContext,
			preserveSession: true,
			allowWithoutPlaceholder: true,
			// The result of a run, not an answer to a question of the user: the question above it was
			// published by the run itself, so there is nothing here for the user to ask again.
			isConversationTurn: false,
		);
	}

	protected function hasChatAccess(int $chatId, int $userId): bool
	{
		if (!Loader::includeModule('im'))
		{
			return false;
		}

		$chat = Chat::getInstance($chatId)->withContextUser($userId);

		return $chat->checkAccess()->isSuccess() && $chat->canDo(Action::Send);
	}

	protected function deletePendingMessage(int $messageId): bool
	{
		return ImBot::deleteMessage($messageId);
	}

	private function finishTask(?array $task, array $run, bool $isSuccessful, string $errorCode): bool
	{
		if ($task === null)
		{
			return true;
		}

		$status = TaskStatus::tryFrom((string)($task['STATUS'] ?? ''));
		if ($status === null)
		{
			return true;
		}

		$isCurrentVersion = (int)($task['VERSION'] ?? 0) === (int)($run['TASK_VERSION'] ?? 0);
		if (
			$isCurrentVersion
			&& ($task['SCHEDULE_TYPE'] ?? null) === ScheduleType::Once->value
			&& $status === TaskStatus::Running
		)
		{
			return $this->taskRepository->transitionStatusIfVersion(
				(int)$task['ID'],
				(int)$run['TASK_VERSION'],
				TaskStatus::Running,
				$isSuccessful ? TaskStatus::Completed : TaskStatus::Failed,
			);
		}

		if ($isCurrentVersion && !$isSuccessful && $this->shouldStopFutureRuns($errorCode))
		{
			if (in_array($status, [TaskStatus::Active, TaskStatus::Running], true))
			{
				return $this->taskRepository->transitionStatusIfVersion(
					(int)$task['ID'],
					(int)$run['TASK_VERSION'],
					$status,
					TaskStatus::Failed,
				);
			}
		}

		return true;
	}

	/**
	 * The answer carries no task title: the request published as the task owner sits right above it,
	 * so the pair "request -> answer" already says which task ran.
	 */
	private function buildResultText(string $body, bool $isSuccessful): string
	{
		if ($isSuccessful)
		{
			return $body;
		}

		$message = Loc::getMessage('AIASSISTANT_SCHEDULED_TASK_ERROR', ['#ERROR#' => $body]);

		return is_string($message) && $message !== '' ? $message : $body;
	}

	private function normalizeError(mixed $error): array
	{
		$scalarError = is_scalar($error) ? trim((string)$error) : null;
		$rawCode = is_array($error) ? ($error['code'] ?? null) : $scalarError;
		$code = is_string($rawCode) && $rawCode !== '' ? $rawCode : self::DEFAULT_ERROR_CODE;
		$code = substr((string)preg_replace('/[^A-Za-z0-9_.-]/', '_', $code), 0, 100);

		// Only the structured contract carries text meant for a user. A scalar error is the service's
		// own diagnostic - typically a trace id followed by an English sentence - so it stays in the
		// code, where support can still correlate it, and the user reads the generic phrase.
		$fallbackText = is_array($error) ? ($error['fallback_text'] ?? null) : null;
		if (!is_string($fallbackText) || $fallbackText === '')
		{
			$fallbackText = Loc::getMessage('AIASSISTANT_SCHEDULED_TASK_ERROR_DEFAULT');
		}
		$fallbackText = is_string($fallbackText) ? $fallbackText : $code;

		return [$code, mb_substr($fallbackText, 0, self::ERROR_MESSAGE_MAX_LENGTH)];
	}

	private function hasError(mixed $error): bool
	{
		if (is_string($error))
		{
			return trim($error) !== '';
		}

		if (is_array($error))
		{
			return $error !== [];
		}

		return (bool)$error;
	}

	private function shouldStopFutureRuns(string $errorCode): bool
	{
		return str_contains($errorCode, 'SUBSCRIPTION')
			|| in_array($errorCode, [
				'ACCESS_DENIED',
				DeliveryTargetResolver::ERROR_DELIVERY_CHAT_ACCESS_DENIED,
				'USER_DEACTIVATED',
				'USER_INACTIVE',
			], true);
	}

	private function isTerminal(string $status): bool
	{
		return in_array($status, [
			RunStatus::Succeeded->value,
			RunStatus::Failed->value,
			RunStatus::Skipped->value,
		], true);
	}

	private function getContextualStatusResponseService(): ContextualStatusResponseService
	{
		return $this->contextualStatusResponseService
			?? ServiceLocator::getInstance()->get(ContextualStatusResponseService::class);
	}

	private function getCallbackResultPostProcessor(): CallbackResultPostProcessor
	{
		return $this->callbackResultPostProcessor
			?? new CallbackResultPostProcessor(new MessageParamsRepository());
	}
}
