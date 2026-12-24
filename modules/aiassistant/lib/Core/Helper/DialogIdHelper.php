<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Helper;

class DialogIdHelper
{
	/**
	 * Extracts chatId from dialogId for different types of chats
	 * 
	 * @param string $dialogId Dialog ID (chat123, sg456, crm789, channel101, openchannel202)
	 * @return int|null Chat ID or null if it failed to extract
	 */
	public static function extractChatId(string $dialogId): ?int
	{
		$chatId = $dialogId;
		
		if (preg_match('/^(chat|sg|crm|channel|openchannel)[0-9]+$/i', $dialogId))
		{
			$chatId = preg_replace('/^(chat|sg|crm|channel|openchannel)/i', '', $dialogId);
		}
		
		if (!is_numeric($chatId))
		{
			return null;
		}

		return (int)$chatId;
	}
}
