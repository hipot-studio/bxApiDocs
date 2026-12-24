<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service;

use Bitrix\AiAssistant\Trigger\Dto\ChatContextDto;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\ChatFactory as ImChatFactory;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

class ChatFactory
{
	public function create(int $userId, ChatContextDto $context): int
	{
		if (!Loader::includeModule('im') || !Loader::includeModule('imbot'))
		{
			throw new \RuntimeException('ChatFactory requires the "im" and "imbot" modules');
		}

		$copilotBotId = CopilotChatBot::getBotId();
		if ($copilotBotId <= 0)
		{
			throw new \RuntimeException('CopilotChatBot is not registered');
		}

		$title = $context->suggestedTitle ?? Loc::getMessage('AIASSISTANT_COPILOT_CHAT_TITLE');

		$result = ImChatFactory::getInstance()->addChat([
			'TYPE' => Chat::IM_TYPE_COPILOT,
			'TITLE' => $title,
			'AUTHOR_ID' => $userId,
			'USERS' => [$userId, $copilotBotId],
		]);

		if (!$result->isSuccess() || !$result->hasResult())
		{
			throw new \RuntimeException(
				'Failed to create copilot chat: ' . implode('; ', $result->getErrorMessages()),
			);
		}

		return (int)$result->getChatId();
	}

	public function delete(int $chatId): void
	{
		Chat::getInstance($chatId)->deleteChat();
	}
}
