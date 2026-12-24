<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Analytics\Voice\VoiceAnalyticsContext;
use Bitrix\AiAssistant\Analytics\Voice\VoiceAnalyticsLifecycle;
use Bitrix\AiAssistant\Core\Dto\VoiceTranscriptionStateDto;
use Bitrix\AiAssistant\Core\Helper\ChatScenarioHelper;
use Bitrix\AiAssistant\Core\Regeneration\Service\AnswerVersionService;
use Bitrix\AiAssistant\Core\Model\MartaSessionTable;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Repository\SessionRepository;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Im\V2\Chat\ChatFactory;
use Bitrix\Im\V2\Chat\Copilot\GenerationStopService;
use Bitrix\Im\V2\Message;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/**
 * Turns a confirmed stop into what the user sees. Runs on a success callback carrying
 * `outcome="stopped"` - the only thing that means the turn really stopped, as opposed to a click
 * that merely asked it to.
 *
 * The confirmation can arrive after an ordinary answer has already been posted: callbacks are
 * retried and can overtake each other. The session row read under the pending lock is the arbiter.
 * A confirmed stop claims that row before presentation, so a presentation retry cannot be overtaken
 * by a late answer. Losing the race is completely silent, because a second "stopped by the user"
 * notice under a finished answer is worse than no notice at all.
 */
class StoppedTurnFinalizer
{
	private ?VoiceAnalyticsContext $voiceTerminal = null;

	public function finalize(string $contextId, bool $externalOperationMayContinue = false): bool
	{
		return $this->finalizeInternal($contextId, $externalOperationMayContinue) === true;
	}

	public function finalizeExpired(string $contextId): bool
	{
		return $this->finalizeInternal($contextId, false, allowExpired: true) === true;
	}

	/**
	 * Stops a voice turn before Marta has been called.
	 *
	 * @return bool|null true when stopped, false when this is an ordinary/Marta turn, null when the
	 *                   state could not be safely classified or finalized
	 */
	public function finalizeTranscribing(
		string $contextId,
		int $expectedChatId,
		int $expectedUserId,
		?int $expectedMessageId = null,
	): ?bool
	{
		if ($expectedChatId <= 0 || $expectedUserId <= 0 || ($expectedMessageId !== null && $expectedMessageId <= 0))
		{
			return null;
		}

		return $this->finalizeInternal(
			$contextId,
			false,
			[
				'chatId' => $expectedChatId,
				'userId' => $expectedUserId,
				'messageId' => $expectedMessageId,
			],
		);
	}

	/**
	 * @param null|array{chatId: int, userId: int, messageId: ?int} $expectedVoiceSession
	 */
	private function finalizeInternal(
		string $contextId,
		bool $externalOperationMayContinue,
		?array $expectedVoiceSession = null,
		bool $allowExpired = false,
	): ?bool
	{
		$this->voiceTerminal = null;
		if ($contextId === '')
		{
			return null;
		}

		$session = $this->loadStopSession($contextId, $allowExpired);
		if ($session === null)
		{
			if ($allowExpired && MartaSessionTable::getRowById($contextId))
			{
				return false;
			}

			return $expectedVoiceSession === null ? true : null;
		}

		$chatId = (int)$session['chatId'];
		$userId = (int)$session['userId'];

		$lockKey = SendContextualStatus::buildPendingLockKey($chatId, $contextId);
		if ($lockKey === null)
		{
			return false;
		}

		$isGroupChat = false;
		$alreadyFinalized = false;
		$messageId = null;
		$isTranscribingVoiceTurn = $expectedVoiceSession === null ? true : null;
		$won = $this->withPendingLock($lockKey, function () use (
			$chatId,
			$contextId,
			$externalOperationMayContinue,
			$expectedVoiceSession,
			$allowExpired,
			&$isGroupChat,
			&$alreadyFinalized,
			&$messageId,
			&$isTranscribingVoiceTurn,
		): bool {
			// Re-read under lock: an ordinary completion may have consumed the session since the
			// lock-free read above, and then the answer it posted is the outcome of this turn.
			$freshSession = $this->loadStopSession($contextId, $allowExpired);
			if ($freshSession === null)
			{
				if ($allowExpired && MartaSessionTable::getRowById($contextId))
				{
					return false;
				}
				$alreadyFinalized = true;

				return true;
			}

			if (
				$expectedVoiceSession !== null
				&& (
					(int)$freshSession['chatId'] !== $expectedVoiceSession['chatId']
					|| (int)$freshSession['userId'] !== $expectedVoiceSession['userId']
					|| (
						$expectedVoiceSession['messageId'] !== null
						&& (int)$freshSession['messageId'] !== $expectedVoiceSession['messageId']
					)
				)
			)
			{
				return false;
			}

			$terminalOutcome = $this->getSessionRepository()->getTerminalOutcome($contextId);
			if ($expectedVoiceSession !== null)
			{
				if (in_array($terminalOutcome, [
					SessionRepository::TERMINAL_OUTCOME_ANSWERING,
					SessionRepository::TERMINAL_OUTCOME_ANSWER,
				], true))
				{
					$alreadyFinalized = true;

					return true;
				}
				$isTranscribingVoiceTurn = $this->classifyTranscribingVoiceTurn($freshSession);
				if ($isTranscribingVoiceTurn !== true)
				{
					if (
						$isTranscribingVoiceTurn === false
						&& $terminalOutcome === SessionRepository::TERMINAL_OUTCOME_STOPPED
					)
					{
						$alreadyFinalized = true;

						return true;
					}

					return false;
				}
			}

			try
			{
				$versioned = $this->finalizeVersionedStop($freshSession, $externalOperationMayContinue, $alreadyFinalized);
			}
			catch (\Throwable)
			{
				return false;
			}
			if ($versioned !== null)
			{
				$isGroupChat = $this->isGroupChat($chatId);
				$messageId = (int)$freshSession['messageId'];

				return $versioned;
			}
			if (
				$terminalOutcome === SessionRepository::TERMINAL_OUTCOME_ANSWERING
				|| $terminalOutcome === SessionRepository::TERMINAL_OUTCOME_ANSWER
			)
			{
				$alreadyFinalized = true;

				return true;
			}
			if (
				$terminalOutcome !== null
				&& $terminalOutcome !== SessionRepository::TERMINAL_OUTCOME_STOPPED
			)
			{
				return false;
			}

			// Presentation may fail and be retried. Persist the terminal owner first so an ordinary
			// callback cannot publish an answer while the confirmed stop is waiting for that retry.
			if (
				$terminalOutcome === null
				&& !$this->getSessionRepository()->markStopped($contextId)
			)
			{
				return false;
			}

			$this->closeVoiceTranscription($freshSession);

			$this->getAnswerVersionService()->rejectUnsubmittedContinuation(
				$chatId, (int)$freshSession['messageId'], $contextId,
			);

			$isGroupChat = $this->isGroupChat($chatId);
			$agentMessageId = (int)($freshSession['agentMessageId'] ?? 0);
			if ($externalOperationMayContinue && $agentMessageId > 0)
			{
				if (!$this->markExternalOperationMayContinue($chatId, $agentMessageId))
				{
					return false;
				}
			}

			if ($isGroupChat)
			{
				if (
					$agentMessageId > 0
					&& !$this->finalizeAddressablePlaceholder($chatId, $agentMessageId)
				)
				{
					return false;
				}
			}
			else
			{
				if (!$this->finalizePlaceholder($chatId, $contextId))
				{
					return false;
				}
			}

			$messageId = (int)($freshSession['messageId'] ?? 0);
			if (!$this->markQuestionStopped($chatId, (int)$freshSession['userId'], $messageId))
			{
				return false;
			}

			$this->getSessionManager()->deleteSession($contextId);
			$this->getStopIntentService()->drop($contextId);

			return true;
		});

		if ($this->voiceTerminal !== null)
		{
			try
			{
				$this->getVoiceAnalyticsLifecycle()->sendTerminal($this->voiceTerminal);
			}
			catch (\Throwable)
			{
			}
		}

		if (!$won)
		{
			return $isTranscribingVoiceTurn === false ? false : null;
		}
		if ($alreadyFinalized)
		{
			return true;
		}

		if ($isGroupChat)
		{
			return true;
		}

		// Outside the lock: neither the notice nor the pull touches the state the lock protects, and
		// both are best-effort - the stop already happened.
		$this->postStopSystemMessage($chatId);
		$this->publishStopped($chatId, $userId, $messageId);

		return true;
	}

	/** The session terminal owner is already persisted before this best-effort metadata update. */
	private function closeVoiceTranscription(array $session): void
	{
		try
		{
			$changed = $this->getMessageParamsRepository()->transitionParam(
				(int)$session['agentMessageId'], null, VoiceTranscriptionStateDto::PARAM_NAME,
				static function ($value) use ($session): ?array {
					$state = VoiceTranscriptionStateDto::fromArray($value);
					if ($state?->contextId !== $session['contextId']
						|| $state->phase !== VoiceTranscriptionStateDto::PHASE_TRANSCRIBING)
					{
						return null;
					}

					return ['value' => $state->withPhase(VoiceTranscriptionStateDto::PHASE_STOPPED)->toArray(), 'result' => true];
				},
			);
			if ($changed === true)
			{
				$this->voiceTerminal = $this->getVoiceAnalyticsLifecycle()->cancel($session);
			}
		}
		catch (\Throwable)
		{
		}
	}

	protected function getVoiceAnalyticsLifecycle(): VoiceAnalyticsLifecycle
	{
		return ServiceLocator::getInstance()->get(VoiceAnalyticsLifecycle::class);
	}

	/**
	 * @return bool|null true for transcription, false for an ordinary/Marta turn, null for corrupt
	 *                   voice state which must not fall through to a stop intent Marta cannot poll
	 */
	private function classifyTranscribingVoiceTurn(array $session): ?bool
	{
		$agentMessageId = (int)($session['agentMessageId'] ?? 0);
		$sourceMessageId = (int)($session['messageId'] ?? 0);
		if ($sourceMessageId <= 0)
		{
			return false;
		}

		$paramsRepository = $this->getMessageParamsRepository();
		if ($agentMessageId <= 0)
		{
			$sourceParams = $paramsRepository->getMessageParams($sourceMessageId);

			return ($sourceParams[VoiceTranscriptionStateDto::MARKER_PARAM_NAME] ?? null) === (string)$session['contextId']
				? null
				: false;
		}

		$params = $paramsRepository->getMessageParams($agentMessageId);
		if (!array_key_exists(VoiceTranscriptionStateDto::PARAM_NAME, $params))
		{
			$sourceParams = $paramsRepository->getMessageParams($sourceMessageId);

			return ($sourceParams[VoiceTranscriptionStateDto::MARKER_PARAM_NAME] ?? null) === (string)$session['contextId']
				? null
				: false;
		}

		$state = VoiceTranscriptionStateDto::fromArray($params[VoiceTranscriptionStateDto::PARAM_NAME]);
		if ($state === null || $state->contextId !== (string)$session['contextId'])
		{
			return null;
		}

		return in_array($state->phase, [
			VoiceTranscriptionStateDto::PHASE_TRANSCRIBING, VoiceTranscriptionStateDto::PHASE_STOPPED,
		], true);
	}

	private function loadStopSession(string $contextId, bool $allowExpired): ?array
	{
		if (!$allowExpired)
		{
			return $this->getSessionManager()->getSessionData($contextId);
		}
		if (!$this->getSessionRepository()->isExpiredByContextId($contextId))
		{
			return null;
		}
		$row = MartaSessionTable::getRowById($contextId);

		return !$row ? null : [
			'contextId' => $contextId, 'chatId' => (int)$row['CHAT_ID'], 'userId' => (int)$row['USER_ID'],
			'messageId' => (int)$row['MESSAGE_ID'], 'agentMessageId' => (int)($row['AGENT_MESSAGE_ID'] ?? 0),
		];
	}

	/** Called under the existing pending lock, before any presentation can remove the session. */
	protected function finalizeVersionedStop(
		array $session, bool $externalOperationMayContinue, bool &$alreadyFinalized,
	): ?bool
	{
		$service = $this->getAnswerVersionService();
		$chatId = (int)$session['chatId'];
		$triggerId = (int)$session['messageId'];
		$contextId = (string)$session['contextId'];
		$pendingId = (int)($session['agentMessageId'] ?? 0);
		$inspection = $service->inspectCallback($chatId, $triggerId, $contextId, $pendingId);
		if ($inspection['kind'] === 'unversioned')
		{
			return null;
		}
		if ($inspection['kind'] === 'stale')
		{
			$alreadyFinalized = true;

			return true;
		}
		if ($inspection['kind'] === 'deleted')
		{
			$alreadyFinalized = true;
			$this->getContextualStatusResponseService()->dropSessionAndPendingBubbleUnderLock($chatId, $contextId);

			return true;
		}
		$attempt = $inspection['attempt'];
		if ($inspection['kind'] === 'terminal' && $attempt['state'] !== 'stopped')
		{
			$alreadyFinalized = true;

			return $this->getSessionManager()->deleteSession($contextId);
		}
		if ($inspection['kind'] === 'current')
		{
			if (in_array($this->getSessionRepository()->getTerminalOutcome($contextId), [
				SessionRepository::TERMINAL_OUTCOME_ANSWERING, SessionRepository::TERMINAL_OUTCOME_ANSWER,
			], true))
			{
				$alreadyFinalized = true;

				return true;
			}
			if (!$this->getSessionRepository()->markStopped($contextId))
			{
				return false;
			}
			$this->closeVoiceTranscription($session);
			$visible = $this->getContextualStatusResponseService()->hasVisiblePendingResult($pendingId);
			$outputId = $this->getMessageParamsRepository()->findDefaultMessageIdByContextId(
				$chatId, $contextId, $triggerId,
			);
			if ($outputId === null)
			{
				if ($externalOperationMayContinue && $pendingId > 0
					&& !$this->markExternalOperationMayContinue($chatId, $pendingId))
				{
					return false;
				}
				if ($this->isGroupChat($chatId))
				{
					if ($pendingId > 0 && !$this->finalizeAddressablePlaceholder($chatId, $pendingId))
					{
						return false;
					}
					$outputId = $pendingId;
				}
				else
				{
					$outputId = $this->finalizeVersionedPlaceholder($chatId, $contextId);
					if ($outputId === false)
					{
						return false;
					}
				}
			}
			else
			{
				$visible = in_array($outputId, $attempt['outputMessageIds'], true)
					|| $this->getContextualStatusResponseService()->hasVisiblePendingResult($outputId);
			}
			if ($outputId > 0 && !$service->recordOutput(
				$triggerId, $attempt['id'], $contextId, $outputId, $visible ? 'main' : 'status',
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
			if (!$service->finishAttempt($triggerId, $attempt['id'], $contextId, 'stopped'))
			{
				return false;
			}
		}
		if (!$this->markQuestionStopped($chatId, (int)$session['userId'], $triggerId))
		{
			return false;
		}
		if (!$this->getSessionManager()->deleteSession($contextId))
		{
			return false;
		}
		$this->getStopIntentService()->drop($contextId);

		return true;
	}

	protected function finalizeVersionedPlaceholder(int $chatId, string $contextId): int|false
	{
		return $this->getContextualStatusResponseService()->finalizePlaceholderAsStoppedUnderLock(
			$chatId, $contextId, preserveResult: true,
		);
	}

	protected function getAnswerVersionService(): AnswerVersionService
	{
		return ServiceLocator::getInstance()->get(AnswerVersionService::class);
	}

	/** @internal protected only as a test seam (the finalizer test records the effects); not a stable override point. */
	protected function finalizePlaceholder(int $chatId, string $contextId): bool
	{
		return $this->getContextualStatusResponseService()->finalizePlaceholderAsStoppedUnderLock(
			$chatId,
			$contextId,
		) !== false;
	}

	/** @internal protected only as a test seam; not a stable override point. */
	protected function markExternalOperationMayContinue(int $chatId, int $agentMessageId): bool
	{
		return $this->getStopEvidenceService()->markUnderLock($chatId, $agentMessageId);
	}

	/** @internal protected only as a test seam; not a stable override point. */
	protected function finalizeAddressablePlaceholder(int $chatId, int $agentMessageId): bool
	{
		return $this->getStopPresentationService()->renderStopped($chatId, $agentMessageId);
	}

	/** @internal protected only as a test seam; not a stable override point. */
	protected function isGroupChat(int $chatId): bool
	{
		return ChatScenarioHelper::isRealGroupChat(ChatFactory::getInstance()->getChatById($chatId));
	}

	/** @internal protected only as a test seam (the finalizer test records the effects); not a stable override point. */
	protected function postStopSystemMessage(int $chatId): void
	{
		try
		{
			$message = (string)Loc::getMessage('AIASSISTANT_COPILOT_GENERATION_STOP_MESSAGE');
			$this->getGenerationStopService()->postStopSystemMessage(
				ChatFactory::getInstance()->getChatById($chatId),
				$message,
			);
		}
		catch (\Throwable)
		{
			// Best-effort notice: the stop itself already happened and must not be reported as failed.
		}
	}

	/** @internal protected only as a test seam (the finalizer test records the effects); not a stable override point. */
	protected function publishStopped(int $chatId, int $userId, ?int $messageId = null): void
	{
		$this->getGenerationStatePublisher()->publishStopped($chatId, $userId, $messageId);
	}

	/** Persists the terminal outcome under the same lock that arbitrates ordinary completion. */
	protected function markQuestionStopped(int $chatId, int $userId, int $messageId): bool
	{
		try
		{
			$question = new Message($messageId);
			if (!$question->getId())
			{
				return true;
			}
			if ($question->getChatId() === $chatId && $question->getAuthorId() === $userId)
			{
				// IM may update separately; its generic string parameter stores the same Y value.
				$question->addParam('COPILOT_GENERATION_STOPPED', 'Y');
				if ($question->getParams()->save()->isSuccess())
				{
					return true;
				}
			}
		}
		catch (\Throwable)
		{
		}

		$this->getTracedLogger()->warning('Confirmed stop could not persist its outcome for question {messageId}', [
			'messageId' => $messageId,
		]);

		return false;
	}

	/**
	 * Runs the critical section under the pending lock shared with the substep and callback paths.
	 *
	 * @return bool result of the callback, or false when the lock could not be acquired.
	 */
	protected function withPendingLock(string $lockKey, callable $callback): bool
	{
		$connection = Application::getConnection();
		if (!$connection->lock($lockKey, SendContextualStatus::PENDING_LOCK_TIMEOUT))
		{
			// Not the same as losing the race: nobody consumed this turn, the lock simply never came
			// free. The callback returns 503 for this result, so Marta can retry the same confirmed stop.
			$this->logRefusedLock($lockKey);

			return false;
		}

		try
		{
			return (bool)$callback();
		}
		finally
		{
			$connection->unlock($lockKey);
		}
	}

	/** The lock key carries no signed value - only the chat and the context it was built from. */
	protected function logRefusedLock(string $lockKey): void
	{
		$this->getTracedLogger()->warning(
			'Confirmed stop could not take the pending lock; the callback will request a retry. Key: {lockKey}',
			['lockKey' => $lockKey],
		);
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	protected function getSessionManager(): SessionManager
	{
		return ServiceLocator::getInstance()->get(SessionManager::class);
	}

	protected function getMessageParamsRepository(): MessageParamsRepository
	{
		return ServiceLocator::getInstance()->get(MessageParamsRepository::class);
	}

	protected function getSessionRepository(): SessionRepository
	{
		return ServiceLocator::getInstance()->get(SessionRepository::class);
	}

	protected function getStopIntentService(): GenerationStopIntentService
	{
		return ServiceLocator::getInstance()->get(GenerationStopIntentService::class);
	}

	protected function getContextualStatusResponseService(): ContextualStatusResponseService
	{
		return ServiceLocator::getInstance()->get(ContextualStatusResponseService::class);
	}

	protected function getStopPresentationService(): StopPresentationService
	{
		return ServiceLocator::getInstance()->get(StopPresentationService::class);
	}

	protected function getStopEvidenceService(): StopEvidenceService
	{
		return ServiceLocator::getInstance()->get(StopEvidenceService::class);
	}

	protected function getGenerationStopService(): GenerationStopService
	{
		return ServiceLocator::getInstance()->get(GenerationStopService::class);
	}

	protected function getGenerationStatePublisher(): CopilotGenerationStatePublisher
	{
		return ServiceLocator::getInstance()->get(CopilotGenerationStatePublisher::class);
	}
}
