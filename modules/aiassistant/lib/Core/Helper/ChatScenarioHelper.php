<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Helper;

use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\CopilotChat;
use Bitrix\Im\V2\Chat\GroupChat;

class ChatScenarioHelper
{
	/**
	 * Tells the two BitrixGPT chat scenarios apart.
	 *
	 * A one-to-one copilot chat — the dedicated personal BitrixGPT chat where the
	 * copilot bot talks to a single user — is the "inline" scenario: the bot answers
	 * every message, so suggestions and follow-ups need neither a mention nor a reply
	 * to re-trigger it.
	 *
	 * Everything else is the "mention" scenario: group/private chats and, importantly,
	 * multi-user copilot chats. A copilot chat is a {@see \Bitrix\Im\V2\Chat\CopilotChat}
	 * which extends GroupChat and can have extra participants invited, so the chat type
	 * alone is not enough — the user count (the bot included) must be taken into account.
	 *
	 * @param Chat $chat Loaded chat instance.
	 * @return bool True only for a genuine one-to-one copilot chat.
	 */
	public static function isOneToOneCopilot(Chat $chat): bool
	{
		return $chat->getType() === Chat::IM_TYPE_COPILOT && $chat->getUserCount() <= 2;
	}

	public static function isGroupCopilot(Chat $chat): bool
	{
		return $chat->getType() === Chat::IM_TYPE_COPILOT && $chat->getUserCount() > 2;
	}

	/**
	 * A regular group chat keeps this scenario even when members join or leave while a turn is active.
	 * CopilotChat has its own one-to-one stop contract and must never enter the group presentation path.
	 */
	public static function isRealGroupChat(Chat $chat): bool
	{
		return $chat instanceof GroupChat && !$chat instanceof CopilotChat;
	}
}
