<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Command;

use Bitrix\AiAssistant\Core\Enum\AiClientStatusMessage;
use Bitrix\AiAssistant\Core\Message\StatusMessage;
use Bitrix\AiAssistant\Core\Service\Bot\ChatManager;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\Main\DI\ServiceLocator;

class SendStatusMessage extends BaseCommand
{
	protected function validate(): bool
	{
		return isset($this->args['code']) && is_string($this->args['code']);
	}

	protected function process(): void
	{
		$message = AiClientStatusMessage::getRandomByGroup($this->args['code']);
		if ($message === null)
		{
			return;
		}

		\CIMMessenger::StartWriting(
			'chat' . $this->chatContext->chatId,
			$this->chatContext->botId,
			'',
			false,
			false,
			$message->value,
			60,
		);
	}
}