<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Voice;

use Bitrix\AiAssistant\Core\Regeneration\Service\GroupRegenerationQuota;
use Bitrix\AiAssistant\Core\Regeneration\Service\AnswerVersionService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\AiAssistant\Analytics\Voice\VoiceAnalyticsLifecycle;
use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Bitrix\AiAssistant\Core\Dto\VoiceTranscriptionStateDto;
use Bitrix\AiAssistant\Core\Enum;
use Bitrix\AiAssistant\Core\Helper\ChatScenarioHelper;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Message\ErrorMessage;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Service\AiClient;
use Bitrix\AiAssistant\Core\Service\BackgroundJobScheduler;
use Bitrix\AiAssistant\Core\Service\CopilotGenerationStatePublisher;
use Bitrix\AiAssistant\Core\Service\ErrorBubbleDispatcher;
use Bitrix\AiAssistant\Core\Service\GenerationTerminationService;
use Bitrix\AiAssistant\Core\Service\InteractiveTurnStartLock;
use Bitrix\AiAssistant\Core\Service\MessageRequestPreparer;
use Bitrix\AiAssistant\Core\Service\SessionManager;
use Bitrix\AiAssistant\Core\Service\Command\PendingPlaceholderCreator;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Facade\User;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Entity\File\FileItem;
use Bitrix\Im\V2\Integration\AI\Transcription\Item\Status;
use Bitrix\Im\V2\Integration\AI\Transcription\Result\TranscribeResult;
use Bitrix\Im\V2\Integration\AI\Transcription\TranscribeManager;
use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class VoiceMessageTurnCoordinator
{
	private const ACTION_NONE = 'none';
	private const ACTION_FAILED = 'failed';
	private const ACTION_DISPATCH = 'dispatch';
	private const TERMINAL_SIGNAL_LOCK_RETRY_LIMIT = 3;

	public function __construct(
		private readonly InteractiveTurnStartLock $interactiveTurnStartLock,
		private readonly SessionManager $sessionManager,
		private readonly MessageParamsRepository $messageParamsRepository,
		private readonly PendingPlaceholderCreator $pendingPlaceholderCreator,
		private readonly CopilotGenerationStatePublisher $generationStatePublisher,
		private readonly MessageRequestPreparer $messageRequestPreparer,
		private readonly AiClient $aiClient,
		private readonly ErrorBubbleDispatcher $errorBubbleDispatcher,
		private readonly GenerationTerminationService $generationTerminationService,
		private readonly BackgroundJobScheduler $backgroundJobScheduler,
		private readonly TracedLogger $tracedLogger,
		private readonly AgentVoiceTranscriptionLauncher $agentVoiceTranscriptionLauncher,
		private ?VoiceAnalyticsLifecycle $analyticsLifecycle = null,
	)
	{
	}

	public static function getTranscriptionErrorText(): string
	{
		return (string)Loc::getMessage('AIASSISTANT_VOICE_TRANSCRIPTION_ERROR');
	}

	public function start(
		MessageDto $messageDto,
		array $pendingVoiceAttachments,
		int $defaultBotId,
		?array $directAttachments = null,
	): bool
	{
		if ($pendingVoiceAttachments === [] || !$this->isOneToOneCopilot($messageDto->chatId))
		{
			return false;
		}

		try
		{
			$initialization = $this->interactiveTurnStartLock->execute(
				$messageDto->chatId,
				fn(): array => $this->initializeUnderChatLock(
					$messageDto,
					$pendingVoiceAttachments,
					$defaultBotId,
					$directAttachments ?? $messageDto->attachments,
				),
			);
		}
		catch (\Throwable $exception)
		{
			$this->tracedLogger->warning('Voice message turn could not start', [
				'chatId' => $messageDto->chatId,
				'messageId' => $messageDto->id,
				'exception' => $exception::class,
				'message' => $exception->getMessage(),
			]);
			$initialization = null;
		}
		if (!is_array($initialization))
		{
			$this->sendInitializationError($messageDto);

			return true;
		}

		if (isset($initialization['failedContextId']))
		{
			$this->finishUnsubmittedVersionedVoice($messageDto->id, $initialization['failedContextId']);
			$this->getAnswerVersionService()->rejectUnsubmittedContinuation(
				$messageDto->chatId, $messageDto->id, $initialization['failedContextId'],
			);
		}
		$contextId = $initialization['contextId'] ?? null;
		if (!is_string($contextId) || $contextId === '')
		{
			if (($initialization['failed'] ?? false) === true)
			{
				$this->sendInitializationError($messageDto);
			}

			return true;
		}

		$this->generationStatePublisher->publishGenerating($messageDto->chatId, $messageDto->authorId);
		$this->recordAnalytics(static fn($analytics) => $analytics->sendStart($initialization['analyticsContext'] ?? null));
		$this->launchTranscriptions($contextId);

		return true;
	}

	public function onTranscriptionFinished(
		int $chatId,
		int $fileId,
		int $diskFileId,
		int $eventMessageId,
		?bool $successful = null,
		?bool $agentQueue = null,
	): void
	{
		if ($chatId <= 0 || $fileId <= 0 || $diskFileId <= 0 || $eventMessageId <= 0)
		{
			return;
		}

		try
		{
			$session = $this->sessionManager->findActiveByChatId($chatId);
			if ($session === null)
			{
				return;
			}

			if ((int)$session['messageId'] !== $eventMessageId)
			{
				$file = $this->readState($session)?->getFile($fileId);
				if (!in_array($file['launchState'] ?? null, [
					VoiceTranscriptionStateDto::FILE_STARTING,
					VoiceTranscriptionStateDto::FILE_SHARED,
				], true))
				{
					return;
				}
			}

			$this->processTerminalSignal(
				$chatId,
				(string)$session['contextId'],
				$fileId,
				$diskFileId,
				$eventMessageId,
				0,
				$successful,
			);
		}
		finally
		{
			$this->recordLateSignal($chatId, $eventMessageId, $fileId, $agentQueue);
		}
	}

	private function processTerminalSignal(
		int $chatId,
		string $contextId,
		int $fileId,
		int $diskFileId,
		int $eventMessageId,
		int $attempt,
		?bool $successful,
	): void
	{

		$session = $this->sessionManager->findActiveByChatId($chatId);
		if ($session === null || (string)$session['contextId'] !== $contextId)
		{
			return;
		}

		$hasTranscript = $this->hasStoredTranscription($fileId, $diskFileId, $chatId, $eventMessageId);

		$outcome = $this->withPendingLock(
			$chatId,
			$contextId,
			fn(): array => $this->applyTerminalSignalUnderLock(
				$contextId,
				$fileId,
				$diskFileId,
				$eventMessageId,
				$hasTranscript,
				$successful,
			),
		);
		if (!is_array($outcome))
		{
			if ($attempt < self::TERMINAL_SIGNAL_LOCK_RETRY_LIMIT)
			{
				$this->backgroundJobScheduler->schedule(
					fn() => $this->processTerminalSignal(
						$chatId,
						$contextId,
						$fileId,
						$diskFileId,
						$eventMessageId,
						$attempt + 1,
						$successful,
					),
				);

				return;
			}

			$this->tracedLogger->warning('Voice transcription result lock retries exhausted', [
				'contextId' => $contextId,
				'fileId' => $fileId,
				'attempts' => $attempt + 1,
			]);
			$this->finalizeTranscriptionError($contextId);

			return;
		}

		$this->handleOutcome($contextId, $outcome);
	}

	protected function hasStoredTranscription(
		int $fileId,
		int $diskFileId,
		int $chatId,
		int $eventMessageId,
	): bool
	{
		try
		{
			$transcription = (new TranscribeManager($fileId, $diskFileId, $chatId, $eventMessageId))
				->getFileTranscription()
			;
		}
		catch (\Throwable)
		{
			$transcription = null;
		}

		return trim((string)$transcription?->getPlainText()) !== '';
	}

	private function initializeUnderChatLock(
		MessageDto $messageDto,
		array $attachments,
		int $defaultBotId,
		array $directAttachments,
	): array
	{
		$paramsRepository = $this->messageParamsRepository;
		$existingParams = $paramsRepository->getMessageParams($messageDto->id);
		$existingContextId = $existingParams[VoiceTranscriptionStateDto::MARKER_PARAM_NAME] ?? null;
		if (is_string($existingContextId) && $existingContextId !== '')
		{
			return ['contextId' => null, 'failed' => false];
		}

		if ($this->sessionManager->findActiveByChatId($messageDto->chatId) !== null)
		{
			return ['contextId' => null, 'failed' => false];
		}

		$senderBotId = isset($messageDto->params['senderBotId']) ? (int)$messageDto->params['senderBotId'] : null;
		$contextId = $this->sessionManager->createSession(
			$messageDto->chatId,
			$messageDto->authorId,
			$messageDto->id,
			$senderBotId,
		);
		if ($contextId === null)
		{
			return ['contextId' => null, 'failed' => true];
		}

		$reservationId = $messageDto->params[GroupRegenerationQuota::RESERVATION_DTO_PARAM] ?? null;
		if (is_string($reservationId) && !(new GroupRegenerationQuota(
			$this->messageParamsRepository, $this->getAnswerVersionService(),
		))->bindContextId($reservationId, $contextId, chatLockHeld: true))
		{
			$this->sessionManager->deleteSession($contextId);

			return ['contextId' => null, 'failed' => true];
		}
		$snapshot = ($messageDto->params['generationSource'] ?? null) === 'regenerate'
			? null : $this->getAnswerVersionService()->getContinuation($messageDto->id);
		if ($snapshot !== null && !$this->getAnswerVersionService()->bindContinuationSession(
			$messageDto->chatId, $messageDto->id, $snapshot['id'], $contextId, chatLockHeld: true,
		))
		{
			$this->sessionManager->deleteSession($contextId);

			return ['contextId' => null, 'failed' => true];
		}
		$state = VoiceTranscriptionStateDto::create($contextId, $attachments);
		if ($state === null)
		{
			$this->sessionManager->deleteSession($contextId);

			return ['contextId' => null, 'failed' => true, 'failedContextId' => $contextId];
		}

		$analyticsContext = $this->recordAnalytics(fn($analytics) => $analytics->prepare(
			$messageDto, $contextId, $directAttachments, $this->agentVoiceTranscriptionLauncher->getProviderName(),
		));
		if ($analyticsContext !== null)
		{
			$state = $state->withAnalyticsContext($analyticsContext) ?? $state;
		}
		$startedAnalytics = null;

		try
		{
			$initialized = $this->withPendingLock(
				$messageDto->chatId,
				$contextId,
				function () use (
					$messageDto, $senderBotId, $defaultBotId, $contextId, $state, $paramsRepository, &$startedAnalytics,
				): bool {
					$botId = $senderBotId ?? $defaultBotId;
					$placeholderCreated = $this->pendingPlaceholderCreator->createPlaceholderUnderLock(
						$this->resolveChat($messageDto->chatId),
						$contextId,
						$botId,
						Enum\ChatMode::fromParams($messageDto->params) === Enum\ChatMode::Inline,
						$messageDto->id,
						(string)Loc::getMessage('AIASSISTANT_VOICE_TRANSCRIPTION_STATUS'),
						false,
						[VoiceTranscriptionStateDto::PARAM_NAME => $state->toArray()],
						chatLockHeld: true,
					);
					if (!$placeholderCreated)
					{
						return false;
					}

					if (!$paramsRepository->setParam(
						$messageDto->id,
						$messageDto->chatId,
						VoiceTranscriptionStateDto::MARKER_PARAM_NAME,
						$contextId,
					))
					{
						$this->rollbackInitializationUnderLock($contextId, $messageDto->id);

						return false;
					}

					if ($state->analyticsContext !== null)
					{
						$session = $this->sessionManager->getSessionData($contextId);
						$startedAnalytics = $session === null ? null : $this->recordAnalytics(
							static fn($analytics) => $analytics->accept($session, $state->analyticsContext),
						);
					}

					return true;
				},
			);
		}
		catch (\Throwable $exception)
		{
			$this->withPendingLock(
				$messageDto->chatId,
				$contextId,
				fn() => $this->rollbackInitializationUnderLock($contextId, $messageDto->id),
			);
			$this->tracedLogger->warning('Voice message turn initialization failed', [
				'contextId' => $contextId,
				'exception' => $exception::class,
				'message' => $exception->getMessage(),
			]);
			$initialized = false;
		}

		if ($initialized !== true)
		{
			$this->sessionManager->deleteSession($contextId);

			return ['contextId' => null, 'failed' => true, 'failedContextId' => $contextId];
		}

		return ['contextId' => $contextId, 'failed' => false, 'analyticsContext' => $startedAnalytics];
	}

	private function rollbackInitializationUnderLock(string $contextId, int $messageId): void
	{
		$session = $this->sessionManager->getSessionData($contextId);
		$agentMessageId = (int)($session['agentMessageId'] ?? 0);
		if ($agentMessageId > 0)
		{
			ImBot::deleteMessage($agentMessageId);
		}

		$this->sessionManager->deleteSession($contextId);
		$this->messageParamsRepository->unsetParam(
			$messageId,
			VoiceTranscriptionStateDto::MARKER_PARAM_NAME,
		);
	}

	private function launchTranscriptions(string $contextId): void
	{
		$session = $this->sessionManager->getSessionData($contextId);
		if ($session === null)
		{
			return;
		}

		$files = $this->loadVoiceFiles((int)$session['messageId'], (int)$session['chatId']);
		if ($files === null)
		{
			$this->finalizeTranscriptionError($contextId, 'error_b24');

			return;
		}

		$state = $this->readState($session);
		if ($state === null)
		{
			$this->finalizeTranscriptionError($contextId);

			return;
		}

		foreach ($state->getFiles() as $fileState)
		{
			$fileId = $fileState['fileId'];
			$file = $files[$fileId] ?? null;
			if (!$this->isExpectedVoiceFile($file, $fileState['diskFileId']))
			{
				$this->finalizeTranscriptionError($contextId, 'error_file');

				return;
			}

			if (!$this->isFileStillStarting($contextId, $fileId))
			{
				continue;
			}

			try
			{
				$result = $this->agentVoiceTranscriptionLauncher->launch(
					$fileId,
					$fileState['diskFileId'],
					(int)$session['chatId'],
					(int)$session['messageId'],
				);
			}
			catch (\Throwable)
			{
				$this->finalizeTranscriptionError($contextId);

				return;
			}
			if ($result === null)
			{
				$this->tracedLogger->warning('Agent voice transcription launch type is not supported', [
					'contextId' => $contextId,
					'fileId' => $fileId,
				]);
				$this->finalizeTranscriptionError($contextId, 'error_unsupported');

				return;
			}
			$outcome = $this->withPendingLock(
				(int)$session['chatId'],
				$contextId,
				fn(): array => $this->applyLaunchResultUnderLock(
					$contextId,
					$fileId,
					(int)$session['messageId'],
					$result,
				),
			);
			if ($this->handleOutcome($contextId, $outcome))
			{
				return;
			}
		}
	}

	protected function loadVoiceFiles(int $messageId, int $chatId): ?array
	{
		$message = ImBot::getMessageEntityById($messageId);
		if ($message === null || (int)$message->getChatId() !== $chatId)
		{
			return null;
		}
		$files = [];
		foreach ($message->getFiles() as $file)
		{
			$files[$file->getOriginalFileId()] = $file;
		}

		return $files;
	}

	protected function isExpectedVoiceFile(?FileItem $file, int $diskFileId): bool
	{
		if ($file === null || $file->getDiskFileId() !== $diskFileId)
		{
			return false;
		}

		$diskFile = $file->getDiskFile();

		return $file->isVoiceNote()
			&& $file->isTranscribable()
			&& $diskFile !== null
			&& $diskFile->getSize() <= TranscribeManager::MAX_TRANSCRIBABLE_FILE_SIZE;
	}

	private function isFileStillStarting(string $contextId, int $fileId): bool
	{
		$session = $this->sessionManager->getSessionData($contextId);
		if ($session === null)
		{
			return false;
		}

		return $this->withPendingLock(
			(int)$session['chatId'],
			$contextId,
			function () use ($contextId, $fileId): bool {
				$session = $this->sessionManager->getSessionData($contextId);
				$state = $session === null ? null : $this->readState($session);

				return $state?->phase === VoiceTranscriptionStateDto::PHASE_TRANSCRIBING
					&& ($state->getFile($fileId)['launchState'] ?? null)
						=== VoiceTranscriptionStateDto::FILE_STARTING;
			},
		) === true;
	}

	private function applyLaunchResultUnderLock(
		string $contextId,
		int $fileId,
		int $messageId,
		TranscribeResult $result,
	): array
	{
		$session = $this->sessionManager->getSessionData($contextId);
		$state = $session === null ? null : $this->readState($session);
		$file = $state?->getFile($fileId);
		if (
			$state === null
			|| $state->phase !== VoiceTranscriptionStateDto::PHASE_TRANSCRIBING
			|| ($file['launchState'] ?? null) !== VoiceTranscriptionStateDto::FILE_STARTING
		)
		{
			return $this->outcome(self::ACTION_NONE);
		}

		$hasTranscript = $this->hasStoredTranscription(
			$fileId,
			$file['diskFileId'],
			(int)$session['chatId'],
			(int)$session['messageId'],
		);
		$kind = $result->isNewJobQueued() ? 'new_job'
			: ($result->getFileItem()->status === Status::Pending ? 'shared_job' : 'ready');
		if ($hasTranscript || $result->getFileItem()->status === Status::Success || (
			$result->isSuccess() && $result->getFileItem()->status === Status::Pending
		))
		{
			$this->recordAnalytics(static fn($analytics) => $analytics->recordLaunch($session, $fileId, $kind));
		}

		if ($hasTranscript || $result->getFileItem()->status === Status::Success)
		{
			if (!$hasTranscript)
			{
				return $this->outcome(self::ACTION_FAILED, status: 'error_empty');
			}

			return $this->completeFileUnderLock($session, $state, $fileId);
		}

		if (!$result->isSuccess() || $result->getFileItem()->status !== Status::Pending)
		{
			return $this->outcome(
				self::ACTION_FAILED, status: $this->agentVoiceTranscriptionLauncher->getFailureStatus($result),
			);
		}

		$launchState = $result->isNewJobQueued()
			? VoiceTranscriptionStateDto::FILE_OWNED
			: VoiceTranscriptionStateDto::FILE_SHARED;
		$ownerMessageId = $result->isNewJobQueued() ? $messageId : null;
		$state = $state->withLaunchState($fileId, $launchState, $ownerMessageId);
		if ($state === null)
		{
			return $this->outcome(self::ACTION_FAILED);
		}

		$deferredFailures = $state->getFile($fileId)['deferredFailureMessageIds'];
		$hasRelevantFailure = $launchState === VoiceTranscriptionStateDto::FILE_SHARED
			? $deferredFailures !== []
			: in_array($messageId, $deferredFailures, true);
		if ($hasRelevantFailure)
		{
			$this->recordAnalytics(static fn($analytics) => $analytics->consumeResult($session, $fileId));

			$emptyResults = $state->getFile($fileId)['deferredEmptyMessageIds'];
			$isEmpty = $launchState === VoiceTranscriptionStateDto::FILE_SHARED
				? array_diff($deferredFailures, $emptyResults) === []
				: in_array($messageId, $emptyResults, true);

			return $this->outcome(self::ACTION_FAILED, status: $isEmpty ? 'error_empty' : 'error_provider');
		}

		return $this->saveState($session, $state)
			? $this->outcome(self::ACTION_NONE)
			: $this->outcome(self::ACTION_FAILED);
	}

	private function applyTerminalSignalUnderLock(
		string $contextId,
		int $fileId,
		int $diskFileId,
		int $eventMessageId,
		bool $hasTranscript,
		?bool $successful,
	): array
	{
		$session = $this->sessionManager->getSessionData($contextId);
		$state = $session === null ? null : $this->readState($session);
		$file = $state?->getFile($fileId);
		if (
			$state === null
			|| $state->phase !== VoiceTranscriptionStateDto::PHASE_TRANSCRIBING
			|| $file === null
			|| $file['diskFileId'] !== $diskFileId
		)
		{
			return $this->outcome(self::ACTION_NONE);
		}

		if ($file['launchState'] === VoiceTranscriptionStateDto::FILE_COMPLETED)
		{
			return $this->outcome(self::ACTION_NONE);
		}
		if (
			$file['launchState'] === VoiceTranscriptionStateDto::FILE_OWNED
			&& $file['ownerMessageId'] !== $eventMessageId
		)
		{
			return $this->outcome(self::ACTION_NONE);
		}
		if ($hasTranscript && $file['launchState'] === VoiceTranscriptionStateDto::FILE_STARTING)
		{
			// The launch result owns classification; the transcript will be re-read after launch returns.
			return $this->outcome(self::ACTION_NONE);
		}

		if ($hasTranscript)
		{
			return $this->completeFileUnderLock($session, $state, $fileId);
		}

		if ($file['launchState'] === VoiceTranscriptionStateDto::FILE_STARTING)
		{
			$state = $state->withDeferredFailure($fileId, $eventMessageId, $successful === true);

			return $state !== null && $this->saveState($session, $state)
				? $this->outcome(self::ACTION_NONE)
				: $this->outcome(self::ACTION_FAILED);
		}

		$this->recordAnalytics(static fn($analytics) => $analytics->consumeResult($session, $fileId));

		return $this->outcome(
			self::ACTION_FAILED, status: $successful === true ? 'error_empty' : 'error_provider',
		);
	}

	private function completeFileUnderLock(
		array $session,
		VoiceTranscriptionStateDto $state,
		int $fileId,
	): array
	{
		$this->recordAnalytics(static fn($analytics) => $analytics->consumeResult($session, $fileId));
		$state = $state->withLaunchState($fileId, VoiceTranscriptionStateDto::FILE_COMPLETED);
		if ($state === null || !$this->saveState($session, $state))
		{
			return $this->outcome(self::ACTION_FAILED);
		}

		if (!$state->allFilesCompleted())
		{
			return $this->outcome(self::ACTION_NONE);
		}

		$messageDto = $this->prepareMessageForDispatch((int)$session['messageId']);
		if ($messageDto === null)
		{
			return $this->outcome(self::ACTION_FAILED, status: 'error_b24');
		}
		if (!$this->containsAllTranscriptions($messageDto, $state))
		{
			return $this->outcome(self::ACTION_FAILED, status: 'error_empty');
		}

		$dispatchingState = $state->withPhase(VoiceTranscriptionStateDto::PHASE_DISPATCHING);
		if ($dispatchingState === null)
		{
			return $this->outcome(self::ACTION_FAILED);
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			if (!$this->saveState($session, $dispatchingState) || !$this->sessionManager->renewSession($state->contextId))
			{
				$connection->rollbackTransaction();

				return $this->outcome(self::ACTION_FAILED);
			}

			$connection->commitTransaction();
		}
		catch (\Throwable)
		{
			$connection->rollbackTransaction();

			return $this->outcome(self::ACTION_FAILED);
		}

		return $this->outcome(self::ACTION_DISPATCH, $messageDto) + [
			'analyticsContext' => $this->recordAnalytics(static fn($analytics) => $analytics->finish($session, 'success')),
		];
	}

	protected function prepareMessageForDispatch(int $messageId): ?MessageDto
	{
		$messageDto = ImBot::getMessageById($messageId);

		return $messageDto === null ? null : $this->messageRequestPreparer->prepare($messageDto);
	}

	private function containsAllTranscriptions(
		MessageDto $messageDto,
		VoiceTranscriptionStateDto $state,
	): bool
	{
		$transcriptions = [];
		foreach ($messageDto->attachments as $attachment)
		{
			$fileId = (int)($attachment['source_file_id'] ?? 0);
			if ($fileId > 0 && trim((string)($attachment['transcription'] ?? '')) !== '')
			{
				$transcriptions[$fileId] = true;
			}
		}

		foreach ($state->getFiles() as $file)
		{
			if (!isset($transcriptions[$file['fileId']]))
			{
				return false;
			}
		}

		return true;
	}

	private function handleOutcome(string $contextId, mixed $outcome): bool
	{
		if (!is_array($outcome))
		{
			return false;
		}

		if (($outcome['action'] ?? null) === self::ACTION_FAILED)
		{
			$this->finalizeTranscriptionError($contextId, $outcome['status'] ?? 'error_start');

			return true;
		}

		if (($outcome['action'] ?? null) !== self::ACTION_DISPATCH)
		{
			return false;
		}

		$messageDto = $outcome['message'] ?? null;
		if (!$messageDto instanceof MessageDto)
		{
			$this->finalizeTranscriptionError($contextId);

			return true;
		}

		$this->recordAnalytics(static fn($analytics) => $analytics->sendTerminal($outcome['analyticsContext'] ?? null));

		try
		{
			if ($this->aiClient->sendExistingSessionRequest($messageDto, $contextId))
			{
				$this->markMartaPhase($contextId);
			}
		}
		catch (\Throwable $exception)
		{
			$this->tracedLogger->warning('Voice message dispatch failed', [
				'contextId' => $contextId,
				'exception' => $exception::class,
				'message' => $exception->getMessage(),
			]);
		}

		return true;
	}

	private function markMartaPhase(string $contextId): void
	{
		$session = $this->sessionManager->getSessionData($contextId);
		if ($session === null)
		{
			return;
		}

		$this->withPendingLock((int)$session['chatId'], $contextId, function () use ($contextId): void {
			$session = $this->sessionManager->getSessionData($contextId);
			$state = $session === null ? null : $this->readState($session);
			if ($state?->phase !== VoiceTranscriptionStateDto::PHASE_DISPATCHING)
			{
				return;
			}

			$martaState = $state->withPhase(VoiceTranscriptionStateDto::PHASE_MARTA);
			if ($martaState !== null && !$this->saveState($session, $martaState))
			{
				$this->tracedLogger->warning('Voice message Marta phase was not persisted', [
					'contextId' => $contextId,
				]);
			}
		});
	}

	private function finalizeTranscriptionError(string $contextId, string $status = 'error_start'): void
	{
		$session = $this->sessionManager->getSessionData($contextId);
		if ($session === null)
		{
			return;
		}

		$claimed = $this->withPendingLock((int)$session['chatId'], $contextId, function () use ($session, $status) {
			$current = $this->sessionManager->getSessionData((string)$session['contextId']);
			$state = $current === null ? null : $this->readState($current);
			if ($state?->phase !== VoiceTranscriptionStateDto::PHASE_TRANSCRIBING)
			{
				return null;
			}
			$failed = $state->withPhase(VoiceTranscriptionStateDto::PHASE_FAILED);
			if ($failed === null || !$this->saveState($current, $failed))
			{
				return null;
			}

			return ['context' => $this->recordAnalytics(static fn($analytics) => $analytics->finish($current, $status))];
		});
		if (is_array($claimed))
		{
			$this->recordAnalytics(static fn($analytics) => $analytics->sendTerminal($claimed['context']));
			$this->presentTranscriptionError($session, $contextId);
		}
	}

	protected function presentTranscriptionError(array $session, string $contextId): void
	{
		$this->finishUnsubmittedVersionedVoice((int)$session['messageId'], $contextId);
		$this->getAnswerVersionService()->rejectUnsubmittedContinuation(
			(int)$session['chatId'], (int)$session['messageId'], $contextId,
		);
		$error = new ErrorMessage(
			self::getTranscriptionErrorText(),
			'VOICE_TRANSCRIPTION_ERROR',
			(int)$session['messageId'],
			true,
			User::getUserLanguage(),
		);
		$outcome = $this->errorBubbleDispatcher->dispatch(
			(int)$session['chatId'],
			$contextId,
			$error,
			isset($session['botId']) ? (int)$session['botId'] : ImBot::getBotId(),
		);
		if ($outcome === Enum\PendingPlaceholderOutcome::None)
		{
			return;
		}

		$this->generationTerminationService->failed(
			(int)$session['chatId'],
			(int)$session['userId'],
			$contextId,
			(int)$session['messageId'],
		);
	}

	private function sendInitializationError(MessageDto $messageDto): void
	{
		$error = new ErrorMessage(
			self::getTranscriptionErrorText(),
			'VOICE_TRANSCRIPTION_ERROR',
			$messageDto->id,
			true,
			User::getUserLanguage(),
		);
		$this->errorBubbleDispatcher->dispatch(
			$messageDto->chatId,
			null,
			$error,
			isset($messageDto->params['senderBotId']) ? (int)$messageDto->params['senderBotId'] : null,
		);
	}

	protected function readState(array $session): ?VoiceTranscriptionStateDto
	{
		$agentMessageId = (int)($session['agentMessageId'] ?? 0);
		if ($agentMessageId <= 0)
		{
			return null;
		}

		$params = $this->messageParamsRepository->getMessageParams($agentMessageId);
		if ($this->sessionManager->isStopped((string)$session['contextId']))
		{
			return null;
		}

		$state = VoiceTranscriptionStateDto::fromArray($params[VoiceTranscriptionStateDto::PARAM_NAME] ?? null);

		return $state?->contextId === (string)$session['contextId'] ? $state : null;
	}

	protected function saveState(array $session, VoiceTranscriptionStateDto $state): bool
	{
		$agentMessageId = (int)($session['agentMessageId'] ?? 0);

		return $agentMessageId > 0 && $this->messageParamsRepository->transitionParam(
			$agentMessageId, (int)$session['chatId'], VoiceTranscriptionStateDto::PARAM_NAME,
			static function ($value) use ($state): array {
				$current = VoiceTranscriptionStateDto::fromArray($value);
				$updated = $current?->analyticsContext === null ? $state
					: ($state->withAnalyticsContext($current->analyticsContext) ?? $state);

				return ['value' => $updated->toArray(), 'result' => true];
			},
		) === true;
	}

	protected function withPendingLock(int $chatId, string $contextId, callable $callback): mixed
	{
		$lockKey = SendContextualStatus::buildPendingLockKey($chatId, $contextId);
		if ($lockKey === null)
		{
			return null;
		}

		$connection = Application::getConnection();
		if (!$connection->lock($lockKey, SendContextualStatus::PENDING_LOCK_TIMEOUT))
		{
			return null;
		}

		try
		{
			return $callback();
		}
		finally
		{
			$connection->unlock($lockKey);
		}
	}

	private function outcome(string $action, ?MessageDto $messageDto = null, string $status = 'error_start'): array
	{
		return ['action' => $action, 'message' => $messageDto, 'status' => $status];
	}

	private function recordLateSignal(int $chatId, int $messageId, int $fileId, ?bool $agentQueue): void
	{
		if ($agentQueue === false)
		{
			return;
		}

		$this->recordAnalytics(function ($analytics) use ($chatId, $messageId, $fileId, $agentQueue) {
			$context = $analytics->getSource($messageId, $chatId);
			if ($context?->getTerminal() !== null)
			{
				$this->withPendingLock($chatId, $context->contextId, static function () use (
					$analytics, $messageId, $chatId, $fileId, $agentQueue,
				): void {
					$analytics->recordLate($messageId, $chatId, $fileId, $agentQueue);
				});
			}
		});
	}

	private function recordAnalytics(callable $operation): mixed
	{
		try
		{
			$this->analyticsLifecycle ??= ServiceLocator::getInstance()->get(VoiceAnalyticsLifecycle::class);

			return $operation($this->analyticsLifecycle);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	protected function isOneToOneCopilot(int $chatId): bool
	{
		return ChatScenarioHelper::isOneToOneCopilot($this->resolveChat($chatId));
	}

	private function finishUnsubmittedVersionedVoice(int $triggerId, string $contextId): void
	{
		$service = $this->getAnswerVersionService();
		$chain = $service->getChain($triggerId);
		$attempt = $chain['currentAttempt'] ?? null;
		if ($attempt !== null && $attempt['contextId'] === $contextId && !$attempt['submissionStarted'])
		{
			$service->finishAttempt($triggerId, $attempt['id'], $contextId, 'failed');
		}
	}

	protected function getAnswerVersionService(): AnswerVersionService
	{
		return ServiceLocator::getInstance()->get(AnswerVersionService::class);
	}

	protected function resolveChat(int $chatId): Chat
	{
		return Chat::getInstance($chatId);
	}
}
