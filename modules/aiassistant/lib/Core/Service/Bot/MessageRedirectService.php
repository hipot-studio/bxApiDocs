<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Bot;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Enum\ButtonStyle;
use Bitrix\AiAssistant\Core\Message\DefaultMessage;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

class MessageRedirectService
{
	public function shouldRedirectToBgpt(): bool
	{
		return Feature::getInstance()->isBitrixGptV2Available();
	}

	public function sendRedirectMessageToBgpt(int $chatId, string $messageText): void
	{
		$messageReplacements = [];
		$messageReplacements['#COPILOT_NAME#'] = (new CopilotNameService())->getCopilotName();
		$text = (string)Loc::getMessage('AIASSISTANT_MARTA_REDIRECT_MESSAGE', $messageReplacements);
		$buttonText = (string)Loc::getMessage('AIASSISTANT_MARTA_REDIRECT_BUTTON_TEXT', $messageReplacements);

		$message = (new DefaultMessage($text))->addButton(
			$buttonText,
			$buttonText,
			null,
			'createCopilotMessage',
			['originalQuestion' => $messageText]
		);

		$martaBotId = ServiceLocator::getInstance()->get(AiBot::class)->getBotId();
		ServiceLocator::getInstance()->get(MessageSender::class)->sendMessage(
			$chatId,
			$message,
			$martaBotId,
		);
	}
}
