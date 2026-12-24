<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Helper;

use Bitrix\AiAssistant\Core\Dto\ChatContextDto;
use Bitrix\Im\V2\Chat;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\Loader;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

class CopilotMentionHelper
{
	public static function buildPrefix(ChatContextDto $chatContext): string
	{
		$botId = CopilotChatBot::getBotId();
		if (
			$botId <= 0
			|| $chatContext->botId !== $botId
			|| $chatContext->chatId <= 0
			|| Chat::getInstance($chatContext->chatId)->getType() === Chat::IM_TYPE_COPILOT
		)
		{
			return '';
		}

		$botName = Loader::includeModule('ui')
			? (new CopilotNameService())->getCopilotName()
			: 'CoPilot';

		return "[USER={$botId}]{$botName}[/USER] ";
	}
}
