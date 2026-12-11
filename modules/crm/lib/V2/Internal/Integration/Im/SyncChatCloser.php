<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Im;

use Bitrix\Im\Model\ChatTable;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\ChatError;
use Bitrix\Im\V2\Chat\GroupChat;
use Bitrix\Im\V2\Chat\Update\UpdateFields;
use Bitrix\Im\V2\Chat\Update\UpdateService;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * Not final: a test seam.
 *
 * @internal
 */
class SyncChatCloser
{
	private const ERROR_CODE_IM_FAILURE = 'SYNC_CHAT_IM_FAILURE';

	public function detach(int $chatId): Result
	{
		return $this->withChat($chatId, static function (Chat $chat): Result {
			// Chat::save() skips a null ENTITY_ID, and setEntityId() turns any empty value into null.
			$updateResult = ChatTable::update($chat->getChatId(), ['ENTITY_ID' => null]);
			Chat::cleanCache($chat->getChatId());

			return (new Result())->addErrors($updateResult->getErrors());
		});
	}

	public function delete(int $chatId): Result
	{
		return $this->withChat($chatId, static function (Chat $chat): Result {
			return (new Result())->addErrors($chat->deleteChat()->getErrors());
		});
	}

	public function isBoundToActivity(int $chatId, int $activityId): bool
	{
		if ($chatId <= 0 || $activityId <= 0)
		{
			return false;
		}

		$result = $this->withChat($chatId, static function (Chat $chat) use ($activityId): Result {
			$isBound =
				$chat->getEntityType() === SyncChatType::ENTITY_TYPE
				&& (string)$chat->getEntityId() === (string)$activityId
			;

			return (new Result())->setData(['isBound' => $isBound]);
		});

		return $result->isSuccess() && $result->getData()['isBound'];
	}

	/**
	 * A system change: no rights of the current user are checked, the members get the usual chatUpdate push.
	 */
	public function setReadOnly(int $chatId, bool $isReadOnly): Result
	{
		$manageMessages = $isReadOnly ? Chat::MANAGE_RIGHTS_NONE : Chat::MANAGE_RIGHTS_MEMBER;

		return $this->withChat($chatId, static function (Chat $chat) use ($manageMessages): Result {
			if (!$chat instanceof GroupChat)
			{
				return (new Result())->addError(new ChatError(ChatError::WRONG_CHAT_TYPE));
			}

			if ($chat->getManageMessages() === $manageMessages)
			{
				return new Result();
			}

			$updateFields = UpdateFields::create(['MANAGE_MESSAGES' => $manageMessages]);
			$updateResult = (new UpdateService($chat, $updateFields))->updateChat();

			return (new Result())->addErrors($updateResult->getErrors());
		});
	}

	/**
	 * @param callable(Chat): Result $action
	 */
	private function withChat(int $chatId, callable $action): Result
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

			return $action($chat);
		}
		catch (\Throwable $exception)
		{
			return (new Result())->addError(new Error($exception->getMessage(), self::ERROR_CODE_IM_FAILURE));
		}
	}
}
