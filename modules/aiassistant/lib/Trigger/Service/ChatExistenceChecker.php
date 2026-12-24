<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service;

use Bitrix\Im\Model\RelationTable;
use Bitrix\Im\V2\Chat;
use Bitrix\Main\Loader;

class ChatExistenceChecker
{
	public function isAlive(int $chatId): bool
	{
		if (($chatId <= 0) || !Loader::includeModule('im'))
		{
			return false;
		}

		return Chat::getInstance($chatId)->getChatId() !== null;
	}

	/**
	 * Whether the user already participates in a copilot chat with at least one
	 * message. Participation is checked via the relation table, not AUTHOR_ID:
	 * a copilot chat can add other users (CopilotChat::addUsers()), so an invited
	 * participant already has a real conversation even though someone else owns
	 * the chat, and must not receive a duplicate welcome.
	 * Empty chats do not count: the draft chat (IS_COPILOT_DRAFT) is created by
	 * merely opening the V2 interface and must not block the welcome message.
	 * A chat with any messages - including a single bot-posted one (e.g. created
	 * by the banner CTA or a direct trigger) - counts as a conversation: direct
	 * triggers do not write trigger progress, so this check is the only barrier
	 * against a duplicate first touch for that case.
	 */
	public function hasCopilotConversation(int $userId): bool
	{
		if (($userId <= 0) || !Loader::includeModule('im'))
		{
			return false;
		}

		$row = RelationTable::query()
			->setSelect(['CHAT_ID'])
			->where('USER_ID', $userId)
			->where('CHAT.TYPE', Chat::IM_TYPE_COPILOT)
			->where('CHAT.MESSAGE_COUNT', '>', 0)
			->setLimit(1)
			->fetch();

		return !empty($row['CHAT_ID']);
	}

	/**
	 * Whether the user is still a member of the chat. A chat map row outlives
	 * membership changes: a user who left or was removed keeps no write access
	 * through it.
	 */
	public function isMember(int $chatId, int $userId): bool
	{
		if (($chatId <= 0) || ($userId <= 0) || !Loader::includeModule('im'))
		{
			return false;
		}

		return Chat::getInstance($chatId)->getRelationByUserId($userId) !== null;
	}
}
