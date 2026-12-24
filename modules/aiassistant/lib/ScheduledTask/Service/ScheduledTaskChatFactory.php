<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\ChatFactory as ImChatFactory;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

/**
 * Creates the chat dedicated to a scheduled task: a copilot chat owned by the task owner,
 * where the copilot bot both asks and answers on every run.
 */
class ScheduledTaskChatFactory
{
	public function create(int $userId, string $title): int
	{
		if ($userId < 1)
		{
			throw new \RuntimeException('Dedicated task chat requires a task owner');
		}

		$botId = $this->getChatBotId();
		if ($botId <= 0)
		{
			throw new \RuntimeException('CopilotChatBot is not registered');
		}

		return $this->addCopilotChat($userId, $this->buildTitle($title), $botId);
	}

	public function getChatBotId(): int
	{
		if (!Loader::includeModule('imbot'))
		{
			return 0;
		}

		return (int)CopilotChatBot::getBotId();
	}

	public function delete(int $chatId): void
	{
		if ($chatId > 0 && Loader::includeModule('im'))
		{
			Chat::getInstance($chatId)->deleteChat();
		}
	}

	protected function addCopilotChat(int $userId, string $title, int $botId): int
	{
		if (!Loader::includeModule('im'))
		{
			throw new \RuntimeException('Dedicated task chat requires the "im" module');
		}

		$result = ImChatFactory::getInstance()->addChat([
			'TYPE' => Chat::IM_TYPE_COPILOT,
			'TITLE' => $title,
			'AUTHOR_ID' => $userId,
			'USERS' => [$userId, $botId],
		]);

		if (!$result->isSuccess() || !$result->hasResult())
		{
			throw new \RuntimeException(
				'Failed to create the dedicated task chat: ' . implode('; ', $result->getErrorMessages()),
			);
		}

		return (int)$result->getChatId();
	}

	private function buildTitle(string $title): string
	{
		$title = trim($title);
		if ($title !== '')
		{
			return $title;
		}

		$fallback = Loc::getMessage('AIASSISTANT_SCHEDULED_TASK_CHAT_TITLE');

		return is_string($fallback) && $fallback !== '' ? $fallback : 'Marta';
	}
}
