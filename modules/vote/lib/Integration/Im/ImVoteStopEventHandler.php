<?php

namespace Bitrix\Vote\Integration\Im;

use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\SiteTable;
use Bitrix\Main\UserTable;
use Bitrix\Vote\VoteTable;
class ImVoteStopEventHandler
{
	public const ERROR_INCORRECT_PARAMS = 'INCORRECT_PARAMS';
	public const ERROR_LOCKED = 'LOCKED';
	public const ERROR_ALREADY_HANDLED = 'ALREADY_HANDLED';
	public const ERROR_SEND_FAILED = 'SEND_FAILED';

	public function __construct(
		private readonly int $voteId,
		private readonly int $messageId,
		private readonly bool $byDeadline = false,
	) {}

	public function handle(): Result
	{
		if ($this->voteId <= 0 || $this->messageId <= 0)
		{
			return (new Result())->addError(new Error('Incorrect input params', self::ERROR_INCORRECT_PARAMS));
		}

		if (!$this->obtainLock())
		{
			return (new Result())->addError(
				new Error('Another process already handling stop event', self::ERROR_LOCKED),
			);
		}

		if ($this->isVoteStopEventsAlreadyHandled())
		{
			$this->releaseLock();

			return (new Result())->addError(new Error('Event already handled', self::ERROR_ALREADY_HANDLED));
		}

		if (PollStateService::isLocked($this->voteId))
		{
			// The mark is written at once, so the poll lock is checked right before it.
			PollStateService::assertLocksOwned();
		}
		$this->setStopEventHandled(true);
		$this->releaseLock();

		try
		{
			$result = $this->sendMessage();
		}
		catch (\Throwable $exception)
		{
			$this->setStopEventHandled(false);

			throw $exception;
		}

		if (!$result->isSuccess())
		{
			$this->setStopEventHandled(false);
		}

		return $result;
	}

	private function releaseLock(): void
	{
		if (!PollStateService::isLocked($this->voteId))
		{
			Application::getConnection()->unlock($this->getLockName());
		}
	}

	/**
	 * The poll lock already serializes the stop mark of a chat poll, and MySQL before 5.7.5 would release it
	 * on another GET_LOCK of the session.
	 */
	private function obtainLock(): bool
	{
		if (PollStateService::isLocked($this->voteId))
		{
			return true;
		}

		return Application::getConnection()->lock($this->getLockName());
	}

	private function getLockName(): string
	{
		return "vote_stop_{$this->voteId}";
	}

	private function isVoteStopEventsAlreadyHandled(): bool
	{
		$row = VoteTable::query()
			->where('ID', $this->voteId)
			->where('STOP_EVENT_HANDLED', 1)
			->setSelect(['ID'])
			->setLimit(1)
			->exec()
			->fetch()
		;

		return !empty($row);
	}

	private function setStopEventHandled(bool $handled): Result
	{
		return VoteTable::update($this->voteId, ['STOP_EVENT_HANDLED' => (int)$handled]);
	}

	private function sendMessage(): Result
	{
		$prepared = $this->prepareMessage();
		if (!$prepared->isSuccess())
		{
			return $prepared;
		}
		if (!$this->addChatMessage($prepared->getData()))
		{
			return (new Result())->addError(new Error('Message not sended', self::ERROR_SEND_FAILED));
		}

		return new Result();
	}

	public function sendLifecycle(): Result
	{
		if ($this->voteId <= 0 || $this->messageId <= 0)
		{
			return (new Result())->addError(new Error('Incorrect input params', self::ERROR_INCORRECT_PARAMS));
		}
		$prepared = $this->prepareMessage();
		if (!$prepared->isSuccess())
		{
			return $prepared;
		}
		$messageId = (int)\CIMMessenger::Add($prepared->getData());
		if ($messageId <= 0)
		{
			return (new Result())->addError(new Error('Message send failed', self::ERROR_SEND_FAILED));
		}

		return (new Result())->setData(['messageId' => $messageId]);
	}

	protected function getSourceMessageId(): int
	{
		return $this->messageId;
	}

	private function prepareMessage(): Result
	{
		if (!Loader::includeModule('im'))
		{
			return (new Result())->addError(new Error('No module im', self::ERROR_SEND_FAILED));
		}

		$message = new Message($this->messageId);
		$chat = $message->getChat();
		if ($chat->getChatId() <= 0)
		{
			return (new Result())->addError(new Error('Chat not found', self::ERROR_SEND_FAILED));
		}

		if ($this->byDeadline)
		{
			$authorId = 0;
			$text = $this->getByDeadlineMessageText($chat);
			if ((string)$text === '')
			{
				return (new Result())->addError(new Error('Empty message text', self::ERROR_SEND_FAILED));
			}
		}
		else
		{
			$authorId = $message->getAuthorId();
			$text = $this->getMessageText($authorId, $chat);
		}

		return (new Result())->setData([
			'MESSAGE_TYPE' => IM_MESSAGE_CHAT,
			'TO_CHAT_ID' => $chat->getChatId(),
			'FROM_USER_ID' => $authorId,
			'MESSAGE' => $text,
			'SYSTEM' => 'Y',
		]);

	}

	protected function addChatMessage(array $fields): bool
	{
		return (bool)\CIMMessenger::Add($fields);
	}

	private function getByDeadlineMessageText(Chat $chat): ?string
	{
		return Loc::getMessage(
			'VOTE_INTEGRATION_IM_EVENT_HANDLER_MESSAGE_STOP_BY_DEADLINE',
			[
				'#MESSAGE_ID#' => $this->messageId,
				'#DIALOG_ID#' => $chat->getDialogContextId(),
			],
			SiteTable::getDefaultLanguageId(),
		);
	}

	protected function getMessageText(int $userId, Chat $chat): ?string
	{
		$replaces = [
			'#MESSAGE_ID#' => $this->messageId,
			'#USER_ID#' => $userId,
			'#DIALOG_ID#' => $chat->getDialogContextId(),
		];
		$user = UserTable::query()
			->setSelect(['ID', 'PERSONAL_GENDER'])
			->where('ID', $userId)
			->fetchObject()
		;

		return $user?->getPersonalGender() === 'F'
			? Loc::getMessage('VOTE_INTEGRATION_IM_EVENT_HANDLER_MESSAGE_STOP_F', $replaces)
			: Loc::getMessage('VOTE_INTEGRATION_IM_EVENT_HANDLER_MESSAGE_STOP', $replaces)
		;
	}
}