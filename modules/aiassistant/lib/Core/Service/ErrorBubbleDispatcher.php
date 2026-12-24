<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Enum\PendingPlaceholderOutcome;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Message\ErrorMessage;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Repository\SessionRepository;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Core\Service\SimpleReasoning\ReasoningPlanLifecycle;
use Bitrix\Im\V2\Chat;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;

final class ErrorBubbleDispatcher
{
	/**
	 * @return PendingPlaceholderOutcome Deleted when the deletion went through, None when there was
	 *         nothing of this session left to settle, Untouched when the bubble is still alive with
	 *         whatever it carries — see ReasoningPlanLifecycle::finishOnTerminalPath().
	 */
	public function dispatch(
		int $chatId,
		?string $contextId,
		ErrorMessage $errorMessage,
		?int $botId,
		bool $silentIfMissing = false,
		bool $strictTerminalOwnership = false,
		bool $expiryCleanup = false,
	): PendingPlaceholderOutcome
	{
		return $this->dispatchWithResult(
			$chatId,
			$contextId,
			$errorMessage,
			$botId,
			$silentIfMissing,
			$strictTerminalOwnership,
			$expiryCleanup,
		)->placeholderOutcome;
	}

	/** @internal Expiry cleanup needs the terminal outcome captured under the pending lock. */
	public function dispatchExpiredSession(
		int $chatId,
		string $contextId,
		ErrorMessage $errorMessage,
		?int $botId,
		bool $silentIfMissing,
		int $triggerMessageId = 0,
	): ExpiredSessionDispatchResult
	{
		return $this->dispatchWithResult(
			$chatId,
			$contextId,
			$errorMessage,
			$botId,
			$silentIfMissing,
			false,
			true,
			$triggerMessageId,
		);
	}

	private function dispatchWithResult(
		int $chatId,
		?string $contextId,
		ErrorMessage $errorMessage,
		?int $botId,
		bool $silentIfMissing,
		bool $strictTerminalOwnership,
		bool $expiryCleanup,
		int $triggerMessageId = 0,
	): ExpiredSessionDispatchResult
	{
		// Anonymous-context (no session) → bare error, nothing to coordinate with.
		if (empty($contextId))
		{
			if (!$silentIfMissing)
			{
				$this->getMessageSender()->sendError($chatId, $errorMessage, $botId);
			}

			return new ExpiredSessionDispatchResult(PendingPlaceholderOutcome::None);
		}

		// Coordinate with concurrent SendContextualStatus substep / success-callback
		// under the same pending lock — all state must be read under it.
		$lockKey = SendContextualStatus::buildPendingLockKey($chatId, $contextId);
		$conn = Application::getConnection();
		if (!$conn->lock($lockKey, SendContextualStatus::PENDING_LOCK_TIMEOUT))
		{
			if ($strictTerminalOwnership || $expiryCleanup)
			{
				return new ExpiredSessionDispatchResult(PendingPlaceholderOutcome::Retry);
			}

			if (!$silentIfMissing)
			{
				$this->getMessageSender()->sendError($chatId, $errorMessage, $botId);
			}

			// A concurrent turn holds the lock, so the placeholder was left untouched and alive.
			return new ExpiredSessionDispatchResult(PendingPlaceholderOutcome::Untouched);
		}

		try
		{
			if (!$this->getSessionRepository()->existsByContextId($contextId))
			{
				// Every path that takes the row does so under this same lock after deleting the
				// bubble, so claiming a live one here would make the caller write params and
				// publish a pull for a message that by then is deleted.
				return new ExpiredSessionDispatchResult(
					$strictTerminalOwnership || $expiryCleanup
						? PendingPlaceholderOutcome::Finalized
						: PendingPlaceholderOutcome::None,
				);
			}
			if (
				$expiryCleanup
				&& !$this->getSessionRepository()->isExpiredByContextId($contextId)
			)
			{
				return new ExpiredSessionDispatchResult(PendingPlaceholderOutcome::Retry);
			}
			$terminalOutcome = $strictTerminalOwnership || $expiryCleanup
				? $this->getSessionRepository()->getTerminalOutcome($contextId)
				: null
			;
			$isTerminalOutcomeFinalized = in_array(
				$terminalOutcome,
				[
					SessionRepository::TERMINAL_OUTCOME_STOPPED,
					SessionRepository::TERMINAL_OUTCOME_ANSWERING,
					SessionRepository::TERMINAL_OUTCOME_ANSWER,
				],
				true,
			);
			if (
				$expiryCleanup
				&& $terminalOutcome === SessionRepository::TERMINAL_OUTCOME_ANSWERING
				&& $this->findPublishedAnswerMessageId($chatId, $contextId, $triggerMessageId) === null
			)
			{
				$isTerminalOutcomeFinalized = false;
			}
			if (
				$expiryCleanup
				&& $isTerminalOutcomeFinalized
			)
			{
				$pendingMessageId = $this->getSessionRepository()->getAgentMessageId($contextId);
				if ($pendingMessageId !== null)
				{
					if ($this->isFinalMessage($pendingMessageId, $contextId, $terminalOutcome))
					{
						$this->getReasoningPlanLifecycle()->dropPlanOfSurvivingPlaceholder(
							$chatId,
							$pendingMessageId,
							$contextId,
							$terminalOutcome === SessionRepository::TERMINAL_OUTCOME_STOPPED
								? ReasoningPlanLifecycle::TERMINAL_PATH_STOP_REQUEST
								: ReasoningPlanLifecycle::TERMINAL_PATH_SUCCESS,
						);
					}
					elseif ($this->removePlaceholder($chatId, $pendingMessageId) === PendingPlaceholderOutcome::Untouched)
					{
						$this->getReasoningPlanLifecycle()->dropPlanOfSurvivingPlaceholder(
							$chatId,
							$pendingMessageId,
							$contextId,
							ReasoningPlanLifecycle::TERMINAL_PATH_SUCCESS,
						);
					}
				}

				if (!$this->getSessionRepository()->deleteSession($contextId))
				{
					return new ExpiredSessionDispatchResult(PendingPlaceholderOutcome::Retry);
				}

				return new ExpiredSessionDispatchResult(
					PendingPlaceholderOutcome::Finalized,
					$terminalOutcome,
				);
			}
			if ($strictTerminalOwnership && $terminalOutcome !== null)
			{
				return new ExpiredSessionDispatchResult(PendingPlaceholderOutcome::Finalized);
			}

			$pendingMessageId = $this->getSessionRepository()->getAgentMessageId($contextId);
			$outcome = $pendingMessageId === null
				? PendingPlaceholderOutcome::None
				: $this->removePlaceholder($chatId, $pendingMessageId)
			;

			if (!$silentIfMissing)
			{
				$this->getMessageSender()->sendError($chatId, $errorMessage, $botId);
			}

			$this->getSessionRepository()->deleteSession($contextId);

			return new ExpiredSessionDispatchResult($outcome);
		}
		finally
		{
			$conn->unlock($lockKey);
		}
	}

	/**
	 * ImBot::deleteMessage() answers false both when the message was already gone and when the
	 * deletion did not go through. Only the second leaves a bubble for the caller to settle — writing
	 * to a message that is gone inserts an orphan param row and publishes a pull for a dead id.
	 */
	private function removePlaceholder(int $chatId, int $pendingMessageId): PendingPlaceholderOutcome
	{
		if (ImBot::deleteMessage($pendingMessageId))
		{
			return PendingPlaceholderOutcome::Deleted;
		}

		return Chat::getInstance($chatId)->getMessage($pendingMessageId) === null
			? PendingPlaceholderOutcome::None
			: PendingPlaceholderOutcome::Untouched
		;
	}

	private function isFinalMessage(int $messageId, string $contextId, string $terminalOutcome): bool
	{
		$params = $this->getMessageParamsRepository()->getMessageParams($messageId);
		if ($terminalOutcome === SessionRepository::TERMINAL_OUTCOME_STOPPED)
		{
			return ($params[StopPresentationService::STATE_PARAM] ?? null)
				=== StopPresentationService::STATE_STOPPED
			;
		}

		return ($params['messageType'] ?? null) === MessageType::Default->value
			&& ($params[SendContextualStatus::CONTEXT_ID_KEY] ?? null) === $contextId
		;
	}

	private function findPublishedAnswerMessageId(
		int $chatId,
		string $contextId,
		int $triggerMessageId,
	): ?int
	{
		$messageParamsRepository = $this->getMessageParamsRepository();
		try
		{
			$messageId = $messageParamsRepository->findDefaultMessageIdByContextId(
				$chatId,
				$contextId,
				$triggerMessageId,
			);
		}
		catch (\RuntimeException)
		{
			return null;
		}
		if ($messageId === null || Chat::getInstance($chatId)->getMessage($messageId) === null)
		{
			return null;
		}

		return $messageId;
	}

	private function getMessageSender(): MessageSender
	{
		return ServiceLocator::getInstance()->get(MessageSender::class);
	}

	private function getSessionRepository(): SessionRepository
	{
		return ServiceLocator::getInstance()->get(SessionRepository::class);
	}

	private function getMessageParamsRepository(): MessageParamsRepository
	{
		return ServiceLocator::getInstance()->get(MessageParamsRepository::class);
	}

	private function getReasoningPlanLifecycle(): ReasoningPlanLifecycle
	{
		return ServiceLocator::getInstance()->get(ReasoningPlanLifecycle::class);
	}
}
