<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Analytics\Voice\VoiceAnalyticsLifecycle;
use Bitrix\AiAssistant\Core\Dto\SessionOriginDto;
use Bitrix\AiAssistant\Core\Dto\ChatContextDto;
use Bitrix\AiAssistant\Core\Dto\VoiceTranscriptionStateDto;
use Bitrix\AiAssistant\Core\Enum;
use Bitrix\AiAssistant\Core\Enum\PendingPlaceholderOutcome;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Message\ErrorMessage;
use Bitrix\AiAssistant\Core\Model\EO_MartaSession;
use Bitrix\AiAssistant\Core\Model\MartaSessionTable;
use Bitrix\AiAssistant\Core\Repository\GenerationStopRepository;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Repository\SessionRepository;
use Bitrix\AiAssistant\Core\Regeneration\Service\AnswerVersionService;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Core\Service\SimpleReasoning\ReasoningPlanLifecycle;
use Bitrix\AiAssistant\Core\Service\Voice\VoiceMessageTurnCoordinator;
use Bitrix\AiAssistant\Facade\User;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UuidGenerator;

class SessionManager
{
	public function __construct()
	{
	}

	public function createSession(
		int $chatId,
		int $userId,
		int $messageId,
		?int $botId = null,
		?SessionOriginDto $origin = null,
		?int $agentMessageId = null,
	): ?string
	{
		$contextId = UuidGenerator::generateV4();

		$repository = $this->getSessionRepository();
		$originType = $origin?->id === null ? null : $origin->type;
		$originId = $origin?->id;
		$successfullyAdded = $repository->add(
			$contextId,
			$chatId,
			$userId,
			$messageId,
			$botId,
			$originType,
			$originId,
		);
		if (!$successfullyAdded)
		{
			return null;
		}
		if ($agentMessageId !== null && !$repository->setAgentMessageId($contextId, $agentMessageId))
		{
			$repository->deleteSession($contextId);

			return null;
		}

		return $contextId;
	}

	public function getSessionData(string $contextId): ?array
	{
		$repository = $this->getSessionRepository();
		$sessionData = $repository->getSessionData($contextId);
		if (empty($sessionData))
		{
			$sessionData = $repository->getScheduledSessionData($contextId);
		}
		if (empty($sessionData))
		{
			return null;
		}

		return $this->mapSessionData($sessionData);
	}

	/**
	 * Freshest non-expired session of the chat; null means no generation is active.
	 *
	 * @return array{contextId: string, chatId: int, userId: int, messageId: int, agentMessageId: ?int, botId: ?int}|null
	 */
	public function findActiveByChatId(int $chatId): ?array
	{
		$sessionData = $this->getSessionRepository()->findActiveByChatId($chatId);
		if ($sessionData === null)
		{
			return null;
		}

		return $this->mapSessionData($sessionData);
	}

	/**
	 * Exact non-expired turn addressed by its existing pending placeholder.
	 *
	 * @return array{contextId: string, chatId: int, userId: int, messageId: int, agentMessageId: ?int, botId: ?int}|null
	 */
	public function findActiveByAgentMessageId(int $agentMessageId): ?array
	{
		$sessionData = $this->getSessionRepository()->findActiveByAgentMessageId($agentMessageId);
		if ($sessionData === null)
		{
			return null;
		}

		return $this->mapSessionData($sessionData);
	}

	/**
	 * Exact non-expired turn addressed by its server-resolved chat and pending placeholder.
	 *
	 * @return array{contextId: string, chatId: int, userId: int, messageId: int, agentMessageId: ?int, botId: ?int}|null
	 */
	public function findActiveByChatAndAgentMessageId(int $chatId, int $agentMessageId): ?array
	{
		$sessionData = $this->getSessionRepository()->findActiveByChatAndAgentMessageId($chatId, $agentMessageId);
		if ($sessionData === null)
		{
			return null;
		}

		return $this->mapSessionData($sessionData);
	}

	private function mapSessionData(array $sessionData): array
	{
		return [
			'contextId' => $sessionData['CONTEXT_ID'],
			'chatId' => $sessionData['CHAT_ID'],
			'userId' => $sessionData['USER_ID'],
			'messageId' => $sessionData['MESSAGE_ID'],
			'agentMessageId' => ((int)($sessionData['AGENT_MESSAGE_ID'] ?? 0)) ?: null,
			'botId' => $sessionData['BOT_ID'] ?? null,
			'originType' => $sessionData['ORIGIN_TYPE'] ?? null,
			'originId' => isset($sessionData['ORIGIN_ID']) ? (int)$sessionData['ORIGIN_ID'] : null,
		];
	}

	public function isStopped(string $contextId): bool
	{
		return $this->getSessionRepository()->getTerminalOutcome($contextId) === SessionRepository::TERMINAL_OUTCOME_STOPPED;
	}

	public function deleteSession(string $contextId): bool
	{
		return $this->getSessionRepository()->deleteSession($contextId);
	}

	public function renewSession(string $contextId): bool
	{
		return $this->getSessionRepository()->renewExpiration($contextId);
	}

	public static function cleanupExpiredSessionAgent(): string
	{
		(new self())->cleanupExpiredSessions();

		return __CLASS__ . '::cleanupExpiredSessionAgent();';
	}

	private function cleanupExpiredSessions(): int
	{
		if (!Loader::includeModule('im'))
		{
			return 0;
		}

		$repo = $this->getSessionRepository();
		$sessions = $repo->getExpiredSessions();

		$parentMessageIds = [];
		foreach ($sessions as $session)
		{
			$parentMessageIds[] = $session->getMessageId();
		}

		$shouldReplyMap = ImBot::shouldReplyToParentByIds($parentMessageIds);
		$sessionsToDelete = [];
		$stopIntentsToDelete = [];
		$isReasoningPlanEnabled = $this->isReasoningPlanEnabled();

		foreach ($sessions as $session)
		{
			try
			{
				$this->getAnswerVersionService()->expireContinuation(
					$session->getChatId(), $session->getMessageId(), $session->getContextId(),
				);
			}
			catch (\Throwable)
			{
				// Keep this session for recovery without preventing cleanup of unrelated sessions.
				continue;
			}
			try
			{
				if (!$this->closeExpiredVoiceTranscription($session))
				{
					continue;
				}
			}
			catch (\Throwable)
			{
				// Preserve this session for retry without interrupting cleanup of other turns.
				continue;
			}
			$isRecent = $session->getExpiresAt()?->getTimestamp() > time() - SessionRepository::NOTIFY_AFTER_EXPIRY_MINUTES * 60;
			$isVoiceTranscription = $this->isVoiceTranscription($session);

			$errorMessage = new ErrorMessage(
				$isVoiceTranscription
					? VoiceMessageTurnCoordinator::getTranscriptionErrorText()
					: Loc::getMessage(Enum\ErrorMessage::RequestError->value),
				$isVoiceTranscription ? 'VOICE_TRANSCRIPTION_TIMEOUT' : Enum\ErrorMessage::TimeoutError->name,
				$session->getMessageId(),
				true,
				User::getUserLanguage(),
			);

			if ($shouldReplyMap[$session->getMessageId()] ?? false)
			{
				$errorMessage->setReplyId($session->getMessageId());
			}
			$versioned = $this->finalizeExpiredAnswerVersion($session, $isRecent);
			if ($versioned !== null)
			{
				if ($versioned)
				{
					$stopIntentsToDelete[] = $session->getContextId();
					$this->afterExpiredSessionDispatch($session);
					if ($isRecent)
					{
						$state = $this->getAnswerVersionService()->getChain($session->getMessageId())['currentAttempt']['state'] ?? null;
						$method = match ($state) {
							'stopped' => 'publishExpiredStopped',
							'success' => 'publishExpiredCompleted',
							default => 'publishExpiredError',
						};
						$this->$method($session->getChatId(), (int)$session->getUserId(), $session->getMessageId());
					}
				}

				continue;
			}

			// Read before the dispatch: it deletes the placeholder, and the plan goes away with it.
			// Guarded, so a batch of turns without a plan costs no chat and no message load.
			$pendingMessageId = $session->getAgentMessageId();
			$placeholder = $isReasoningPlanEnabled && $pendingMessageId !== null
				? $this->resolvePendingPlaceholder($session->getChatId(), $pendingMessageId)
				: null;
			$plan = $this->getReasoningPlanLifecycle()->readPlan($placeholder);

			$dispatchResult = $this->dispatchErrorBubble($session, $errorMessage, $isRecent);
			$outcome = $dispatchResult->placeholderOutcome;
			if ($outcome === PendingPlaceholderOutcome::Retry)
			{
				continue;
			}
			if ($outcome === PendingPlaceholderOutcome::Finalized)
			{
				$this->afterExpiredSessionDispatch($session);
				$terminalOutcome = $dispatchResult->terminalOutcome;
				if ($terminalOutcome === SessionRepository::TERMINAL_OUTCOME_STOPPED)
				{
					$this->publishExpiredStopped(
						$session->getChatId(),
						(int)$session->getUserId(),
						$session->getMessageId(),
					);
				}
				elseif (
					$terminalOutcome === SessionRepository::TERMINAL_OUTCOME_ANSWERING
					|| $terminalOutcome === SessionRepository::TERMINAL_OUTCOME_ANSWER
				)
				{
					$this->publishExpiredCompleted(
						$session->getChatId(),
						(int)$session->getUserId(),
						$session->getMessageId(),
					);
				}
				$stopIntentsToDelete[] = $session->getContextId();

				continue;
			}

			// The session row goes away right below, so no second cleanup will come for this turn:
			// the last point where a surviving bubble can be told to stop playing the plan.
			$this->getReasoningPlanLifecycle()->finishOnTerminalPath(
				$placeholder,
				$plan,
				$session->getContextId(),
				ReasoningPlanLifecycle::TERMINAL_PATH_SESSION_EXPIRED,
				placeholderSurvived: $outcome === PendingPlaceholderOutcome::Untouched,
			);

			// A client that entered the locked state on a pull would stay there until the next full
			// chat load; the timeout bubble alone does not release it. Only recent turns can still
			// hold a locked client, so stale ones stay silent the same way the bubble above does.
			// Published while this row is still in the table, which is safe only because the
			// terminal correlation in the publisher reads active rows (EXPIRES_AT >= now) and this
			// one is expired by definition. A grace window there would silence this signal.
			if ($isRecent)
			{
				$this->publishExpiredError(
					$session->getChatId(),
					(int)$session->getUserId(),
					$session->getMessageId(),
				);
			}

			$sessionsToDelete[] = $session->getContextId();
			$stopIntentsToDelete[] = $session->getContextId();
		}

		// Including the turns whose bubble the dispatch could not reach: the plan is already off
		// them, and keeping the row would make the next agent tick dispatch the same turn again.
		if (!empty($sessionsToDelete))
		{
			$this->deleteSessionRows($sessionsToDelete);
		}
		if (!empty($stopIntentsToDelete))
		{
			// No poll will ever match these contexts again, so a stop intent left by a click that
			// lost the race would stay here for good.
			$this->getStopRepository()->deleteMany($stopIntentsToDelete);
		}

		return $sessions->count();
	}

	/** Rechecks expiry and runtime ownership before cleanup can delete the durable fallback. */
	protected function closeExpiredVoiceTranscription(EO_MartaSession $session): bool
	{
		$pendingId = (int)$session->getAgentMessageId();
		if ($pendingId <= 0 || !$this->isVoiceTranscription($session))
		{
			return true;
		}
		$params = $this->getMessageParamsRepository()->getMessageParams($pendingId);
		$state = VoiceTranscriptionStateDto::fromArray($params[VoiceTranscriptionStateDto::PARAM_NAME] ?? null);
		if ($state?->phase !== VoiceTranscriptionStateDto::PHASE_TRANSCRIBING)
		{
			return true;
		}
		$contextId = $session->getContextId();
		$lockKey = SendContextualStatus::buildPendingLockKey($session->getChatId(), $contextId);
		$connection = Application::getConnection();
		if ($lockKey === null || !$connection->lock($lockKey, SendContextualStatus::PENDING_LOCK_TIMEOUT))
		{
			return false;
		}
		$terminal = null;
		try
		{
			if (!$this->getSessionRepository()->isExpiredByContextId($contextId))
			{
				return false;
			}
			if ($this->getSessionRepository()->getTerminalOutcome($contextId) !== null)
			{
				return true;
			}
			$changed = $this->getMessageParamsRepository()->transitionParam(
				$pendingId, null, VoiceTranscriptionStateDto::PARAM_NAME,
				static function ($value) use ($contextId): ?array {
					$state = VoiceTranscriptionStateDto::fromArray($value);
					if ($state?->contextId !== $contextId || $state->phase !== VoiceTranscriptionStateDto::PHASE_TRANSCRIBING)
					{
						return null;
					}

					return ['value' => $state->withPhase(VoiceTranscriptionStateDto::PHASE_FAILED)->toArray(), 'result' => true];
				},
			);
			if ($changed !== true)
			{
				return false;
			}
			try
			{
				$terminal = $this->getVoiceAnalyticsLifecycle()->finish([
					'contextId' => $contextId, 'chatId' => $session->getChatId(), 'userId' => $session->getUserId(),
					'messageId' => $session->getMessageId(), 'agentMessageId' => $pendingId,
				], 'error_timeout');
			}
			catch (\Throwable)
			{
			}
		}
		finally
		{
			$connection->unlock($lockKey);
		}
		try
		{
			$this->getVoiceAnalyticsLifecycle()->sendTerminal($terminal);
		}
		catch (\Throwable)
		{
		}

		return true;
	}

	protected function getVoiceAnalyticsLifecycle(): VoiceAnalyticsLifecycle
	{
		return ServiceLocator::getInstance()->get(VoiceAnalyticsLifecycle::class);
	}

	private function isVoiceTranscription(EO_MartaSession $session): bool
	{
		$agentMessageId = (int)$session->getAgentMessageId();
		if ($agentMessageId <= 0)
		{
			return false;
		}

		$params = $this->getMessageParamsRepository()->getMessageParams($agentMessageId);
		$state = VoiceTranscriptionStateDto::fromArray($params[VoiceTranscriptionStateDto::PARAM_NAME] ?? null);

		return $state?->contextId === $session->getContextId()
			&& in_array($state->phase, [
				VoiceTranscriptionStateDto::PHASE_TRANSCRIBING, VoiceTranscriptionStateDto::PHASE_FAILED,
			], true);
	}

	protected function finalizeExpiredAnswerVersion(EO_MartaSession $session, bool $isRecent): ?bool
	{
		try
		{
			$service = $this->getAnswerVersionService();
			$chatId = $session->getChatId();
			$triggerId = $session->getMessageId();
			$contextId = $session->getContextId();
			$inspection = $service->inspectCallback($chatId, $triggerId, $contextId, $session->getAgentMessageId());
			if ($inspection['kind'] === 'unversioned')
			{
				return null;
			}
			if (!$this->getSessionRepository()->isExpiredByContextId($contextId))
			{
				return false;
			}
			if ($inspection['kind'] === 'stale')
			{
				$pendingId = $this->getSessionRepository()->getAgentMessageId($contextId);
				$params = $pendingId === null ? [] : $this->getMessageParamsRepository()->getMessageParams($pendingId);
				$keep = ($params['messageType'] ?? null) === Enum\MessageType::PendingResponse->value ? [] : [$pendingId];

				return $this->getContextualStatusResponseService()
					->dropSessionPreservingOutputs($chatId, $contextId, $keep) === true
				;
			}
			$statusService = $this->getContextualStatusResponseService();
			$outputIds = $inspection['attempt']['outputMessageIds'] ?? [];
			if ($inspection['kind'] === 'current')
			{
				if ($this->getSessionRepository()->getTerminalOutcome($contextId) === SessionRepository::TERMINAL_OUTCOME_STOPPED)
				{
					return ServiceLocator::getInstance()->get(StoppedTurnFinalizer::class)->finalizeExpired($contextId);
				}
				$attempt = $inspection['attempt'];
				$messageId = $this->getMessageParamsRepository()->findDefaultMessageIdByContextId(
					$chatId, $contextId, $triggerId,
				);
				$visible = $messageId !== null && in_array($messageId, $outputIds, true)
					|| $statusService->hasVisiblePendingResult($messageId ?? $session->getAgentMessageId());
				if ($messageId === null && ($visible || $isRecent)
					&& $this->getSessionRepository()->getTerminalOutcome($contextId) !== SessionRepository::TERMINAL_OUTCOME_ANSWER)
				{
					$messageId = $statusService->replacePlaceholderWithFreshAnswer(
						$session->getAgentMessageId(), $chatId,
						(string)Loc::getMessage(Enum\ErrorMessage::RequestError->value), $contextId,
						['error' => ['code' => Enum\ErrorMessage::TimeoutError->name]],
						new ChatContextDto($chatId, (int)$session->getUserId(),
							(int)($session->getBotId() ?? ImBot::getBotId()), $triggerId, $contextId),
						preserveSession: true, allowWithoutPlaceholder: true, onlyIfExpired: true,
						statusOnly: !$visible, versionedResult: true,
					);
					if ($messageId === null)
					{
						return false;
					}
				}
				$lock = SendContextualStatus::buildPendingLockKey($chatId, $contextId);
				$connection = Application::getConnection();
				if (!$connection->lock($lock, SendContextualStatus::PENDING_LOCK_TIMEOUT))
				{
					return false;
				}
				try
				{
					$terminalOutcome = $this->getSessionRepository()->getTerminalOutcome($contextId);
					if (!$this->getSessionRepository()->isExpiredByContextId($contextId)
						&& $terminalOutcome !== SessionRepository::TERMINAL_OUTCOME_ANSWERING)
					{
						return false;
					}
					if ($terminalOutcome === null && !$this->getSessionRepository()->markAnswering($contextId))
					{
						return false;
					}
					if ($messageId !== null && !$service->recordOutput(
						$triggerId, $attempt['id'], $contextId, $messageId, $visible ? 'main' : 'status',
					))
					{
						return false;
					}
					if (!ServiceLocator::getInstance()->get(CallbackResultPostProcessor::class)->recoverVersionedFiles(
						$chatId, $contextId, static fn(int $id, array $fileIds): bool => $service->recordOutput(
							$triggerId, $attempt['id'], $contextId, $id, 'file', $fileIds,
						),
					))
					{
						return false;
					}
					if (!$service->finishAttempt($triggerId, $attempt['id'], $contextId, 'failed'))
					{
						return false;
					}
					$outputIds = $service->getChain($triggerId)['currentAttempt']['outputMessageIds'];
				}
				finally
				{
					$connection->unlock($lock);
				}
			}

			return $statusService->dropSessionPreservingOutputs($chatId, $contextId, $outputIds) === true;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	protected function getAnswerVersionService(): AnswerVersionService
	{
		return ServiceLocator::getInstance()->get(AnswerVersionService::class);
	}

	protected function getContextualStatusResponseService(): ContextualStatusResponseService
	{
		return ServiceLocator::getInstance()->get(ContextualStatusResponseService::class);
	}

	/**
	 * Timeout bubble of one expired turn.
	 *
	 * @internal protected only as a test seam (the cleanup test drives the dispatch outcome); not part of the service surface.
	 */
	protected function dispatchErrorBubble(
		EO_MartaSession $session,
		ErrorMessage $errorMessage,
		bool $isRecent,
	): ExpiredSessionDispatchResult
	{
		return $this->getErrorBubbleDispatcher()->dispatchExpiredSession(
			$session->getChatId(),
			$session->getContextId(),
			$errorMessage,
			$session->getBotId() ?? ImBot::getBotId(),
			silentIfMissing: !$isRecent,
			triggerMessageId: $session->getMessageId(),
		);
	}

	/** @internal protected only as a deterministic race-test seam. */
	protected function afterExpiredSessionDispatch(EO_MartaSession $session): void
	{
	}

	/** @internal protected only as a test seam (the cleanup test drives the flag); not part of the service surface. */
	protected function isReasoningPlanEnabled(): bool
	{
		return $this->getReasoningPlanLifecycle()->isEnabled();
	}

	/**
	 * Pending placeholder of an expired turn.
	 *
	 * @internal protected only as a test seam (the cleanup test hands over a detached placeholder); not part of the service surface.
	 */
	protected function resolvePendingPlaceholder(int $chatId, int $pendingMessageId): ?Message
	{
		return Chat::getInstance($chatId)->getMessage($pendingMessageId);
	}

	/** @internal protected only as a test seam (the cleanup test asserts the rows without touching the table); not part of the service surface. */
	protected function deleteSessionRows(array $contextIds): void
	{
		MartaSessionTable::deleteByFilter(['CONTEXT_ID' => $contextIds]);
	}

	/** @internal protected only as a test seam (the cleanup test records the signal); not part of the service surface. */
	protected function publishExpiredError(int $chatId, int $userId, ?int $messageId = null): void
	{
		$this->getGenerationStatePublisher()->publishError($chatId, $userId, $messageId);
	}

	protected function publishExpiredStopped(int $chatId, int $userId, ?int $messageId = null): void
	{
		$this->getGenerationStatePublisher()->publishStopped($chatId, $userId, $messageId);
	}

	protected function publishExpiredCompleted(int $chatId, int $userId, ?int $messageId = null): void
	{
		$this->getGenerationStatePublisher()->publishCompleted($chatId, $userId, $messageId);
	}

	protected function getGenerationStatePublisher(): CopilotGenerationStatePublisher
	{
		return ServiceLocator::getInstance()->get(CopilotGenerationStatePublisher::class);
	}

	protected function getStopRepository(): GenerationStopRepository
	{
		return ServiceLocator::getInstance()->get(GenerationStopRepository::class);
	}

	protected function getSessionRepository(): SessionRepository
	{
		return ServiceLocator::getInstance()->get(SessionRepository::class);
	}

	protected function getMessageParamsRepository(): MessageParamsRepository
	{
		return ServiceLocator::getInstance()->get(MessageParamsRepository::class);
	}

	protected function getErrorBubbleDispatcher(): ErrorBubbleDispatcher
	{
		return ServiceLocator::getInstance()->get(ErrorBubbleDispatcher::class);
	}

	protected function getReasoningPlanLifecycle(): ReasoningPlanLifecycle
	{
		return ServiceLocator::getInstance()->get(ReasoningPlanLifecycle::class);
	}
}
