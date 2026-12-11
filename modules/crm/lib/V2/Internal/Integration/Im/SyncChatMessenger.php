<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Im;

use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\ChatError;
use Bitrix\Im\V2\Chat\GroupChat;
use Bitrix\Im\V2\Chat\Update\UpdateFields;
use Bitrix\Im\V2\Chat\Update\UpdateService;
use Bitrix\Im\V2\Message;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * Not final: a test seam.
 *
 * @internal
 */
class SyncChatMessenger
{
	private const ERROR_CODE_IM_FAILURE = 'SYNC_CHAT_IM_FAILURE';

	/**
	 * Unlike CIMChat::Rename(), checks no rights, posts no message about the renaming and raises no OnChatRename.
	 */
	public function setTitle(int $chatId, string $title): Result
	{
		return $this->withSyncChat($chatId, static function (GroupChat $chat) use ($title): Result {
			$updateResult = (new UpdateService($chat, UpdateFields::create(['TITLE' => $title])))->updateChat();

			return (new Result())->addErrors($updateResult->getErrors());
		});
	}

	public function sendOwnerLink(int $chatId, int $authorId, string $text): Result
	{
		return $this->withSyncChat($chatId, static function (GroupChat $chat) use ($authorId, $text): Result {
			$message = (new Message())
				->setMessage($text)
				->setAuthorId($authorId)
				->markAsSystem(true)
			;

			return (new Result())->addErrors($chat->sendMessage($message)->getErrors());
		});
	}

	/**
	 * @param callable(GroupChat): Result $action
	 */
	private function withSyncChat(int $chatId, callable $action): Result
	{
		if (!Loader::includeModule('im'))
		{
			return (new Result())->addError(new Error('Module im is not available', self::ERROR_CODE_IM_FAILURE));
		}

		try
		{
			$chat = Chat::getInstance($chatId);
			if (!$chat->getChatId())
			{
				return (new Result())->addError(new ChatError(ChatError::NOT_FOUND));
			}
			if (!$chat instanceof GroupChat || $chat->getEntityType() !== SyncChatType::ENTITY_TYPE)
			{
				return (new Result())->addError(new ChatError(ChatError::WRONG_TYPE));
			}

			return $action($chat);
		}
		catch (\Throwable $exception)
		{
			return (new Result())->addError(new Error($exception->getMessage(), self::ERROR_CODE_IM_FAILURE));
		}
	}
}
