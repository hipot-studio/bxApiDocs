<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\AiAssistant\Core\Helper\ChatScenarioHelper;
use Bitrix\Im\V2\Chat;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\Loader;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

class ScheduledTaskRequestMention
{
	public function getPrefix(int $chatId): string
	{
		if (!$this->isInline($chatId))
		{
			return '';
		}

		$botId = $this->getBotId();
		if ($botId <= 0)
		{
			return '';
		}

		return "[USER={$botId}]{$this->getBotName()}[/USER] ";
	}

	public function isInline(int $chatId): bool
	{
		$chat = $this->getChat($chatId);

		return $chat->getType() !== Chat::IM_TYPE_PRIVATE && !ChatScenarioHelper::isOneToOneCopilot($chat);
	}

	protected function getChat(int $chatId): Chat
	{
		return Chat::getInstance($chatId);
	}

	protected function getBotId(): int
	{
		return Loader::includeModule('imbot') ? (int)CopilotChatBot::getBotId() : 0;
	}

	protected function getBotName(): string
	{
		return Loader::includeModule('ui') ? (new CopilotNameService())->getCopilotName() : 'CoPilot';
	}
}
