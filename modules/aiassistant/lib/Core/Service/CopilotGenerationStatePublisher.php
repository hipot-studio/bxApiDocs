<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Repository\SessionRepository;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\Copilot\GenerationStatus;
use Bitrix\Im\V2\Pull\Event\CopilotGenerationState;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

/**
 * Publishes the copilotGenerationState pull signal to copilot chat members:
 * "generating" on request dispatch, "completed"/"error" on the callback paths and "stopped" once a
 * stop has been confirmed by Marta. Best-effort by design — a pull failure must never break the
 * turn, and chat-load derives the same state from the active session anyway.
 *
 * Only these four values may be published: the client treats anything that is not "generating" as
 * terminal and drops the state, so an intermediate value would unlock the input while the agent is
 * still working.
 */
class CopilotGenerationStatePublisher
{
	/**
	 * im refuses to stop a generation in a chat with more members than this (WRONG_CHAT_TYPE), so
	 * the state that puts the stop button up has no business being published there. Kept here as a
	 * copy rather than read from im: this branch does not touch that module.
	 */
	private const ONE_TO_ONE_USER_COUNT = 2;

	public function publishGenerating(int $chatId, int $initiatorId): void
	{
		if (!$this->isAvailable($initiatorId))
		{
			return;
		}

		try
		{
			$session = $this->getSessionRepository()->findActiveByChatId($chatId);
		}
		catch (\Throwable)
		{
			return;
		}

		$messageId = $session !== null && (int)$session['USER_ID'] === $initiatorId
			? (int)$session['MESSAGE_ID']
			: null;

		$this->publish($chatId, GenerationStatus::Generating, $initiatorId, $messageId);
	}

	public function publishCompleted(int $chatId, int $initiatorId, ?int $messageId = null): void
	{
		if (!$this->isAvailable($initiatorId))
		{
			return;
		}

		$this->publish($chatId, GenerationStatus::Completed, $initiatorId, $messageId);
	}

	public function publishError(int $chatId, int $initiatorId, ?int $messageId = null): void
	{
		if (!$this->isAvailable($initiatorId))
		{
			return;
		}

		$this->publish($chatId, GenerationStatus::Error, $initiatorId, $messageId);
	}

	/**
	 * Terminal signal of a confirmed stop; initiatorId is the owner of the stopped generation.
	 */
	public function publishStopped(int $chatId, int $initiatorId, ?int $messageId = null): void
	{
		if (!$this->isAvailable($initiatorId))
		{
			return;
		}

		$this->publish($chatId, GenerationStatus::Stopped, $initiatorId, $messageId);
	}

	/** @internal protected only as a test seam (the correlation test drives the gate); not a stable override point. */
	protected function isAvailable(?int $userId = null): bool
	{
		// Asked about the owner of the generation: terminal signals are published from the
		// signature-authenticated callback and from the expired-session agent, where there is no
		// authorized user, and a gate resolved against \CUserOptions would answer about user 0.
		$gate = Feature::getInstance();

		return ($userId === null
				? $gate->isBitrixGptStopGenerationAvailable()
				: $gate->isBitrixGptStopGenerationAvailableForUser($userId))
			&& Loader::includeModule('im');
	}

	private function publish(int $chatId, GenerationStatus $status, int $initiatorId, ?int $messageId = null): void
	{
		if ($chatId <= 0 || $initiatorId <= 0)
		{
			return;
		}

		// Legacy clients use only the chat ID, even when an error includes a message ID. They drop the state on anything
		// that is not "generating". A terminal signal of a turn that is already over would therefore
		// release the clients of a turn that is not - the expired-session cleanup publishes "error"
		// long after chat load stopped reporting that turn as running. Every terminal path drops or
		// expires its own row before publishing, so a row still active here belongs to another turn.
		//
		// The flip side: a row leaked by a turn that never got its terminal callback now keeps the
		// input closed until it expires, where before the next turn's answer would have released it.
		// Chat load reads the same row, so a reload showed the same thing either way.
		if ($status !== GenerationStatus::Generating && $this->hasOtherRunningTurn($chatId))
		{
			return;
		}

		$this->send($chatId, $status, $initiatorId, $messageId);
	}

	/** @internal protected only as a test seam (the correlation test records the signals); not a stable override point. */
	protected function send(int $chatId, GenerationStatus $status, int $initiatorId, ?int $messageId = null): void
	{
		try
		{
			$chat = Chat::getInstance($chatId);
			if (!$this->supportsChatScopedState($chat))
			{
				return;
			}

			(new CopilotGenerationState($chat, $status, $initiatorId, $messageId))->send();
		}
		catch (\Throwable)
		{
			// Best-effort signal: the request/callback flow must not fail on a pull error.
		}
	}

	/** @internal protected only as a test seam for the composer-lock boundary. */
	protected function supportsChatScopedState(Chat $chat): bool
	{
		// The signal is a one-to-one copilot-chat contract. Publishing it to a real group or a group
		// copilot chat would replace the shared composer button and block unrelated conversation.
		return $chat instanceof Chat\CopilotChat
			&& $chat->getUserCount() <= self::ONE_TO_ONE_USER_COUNT;
	}

	private function hasOtherRunningTurn(int $chatId): bool
	{
		return $this->getSessionRepository()->findActiveByChatId($chatId) !== null;
	}

	private function getSessionRepository(): SessionRepository
	{
		return ServiceLocator::getInstance()->get(SessionRepository::class);
	}
}
