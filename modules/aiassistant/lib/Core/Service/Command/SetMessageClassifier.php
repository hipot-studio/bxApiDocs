<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Command;

use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Repository\MessageRepository;
use Bitrix\Im\V2\Chat;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ObjectNotFoundException;

class SetMessageClassifier extends BaseCommand
{
	protected function validate(): bool
	{
		return isset($this->args['messageId'], $this->args['classifier']);
	}

	protected function process(): void
	{
		$message = $this->getMessageRepository()->getMessageById($this->args['messageId']);
		if ($message === null)
		{
			if ($this->isChatDeleted())
			{
				return;
			}

			throw new ObjectNotFoundException('message id not found');
		}

		$this->getMessageParamsRepository()->setParam(
			$message->id,
			$message->chatId,
			'classifier',
			$this->args['classifier']
		);
	}

	/** @internal protected as a test seam for callbacks received after chat deletion. */
	protected function isChatDeleted(): bool
	{
		return Chat::getInstance($this->chatContext->chatId)->getChatId() === null;
	}

	private function getMessageRepository(): MessageRepository
	{
		return ServiceLocator::getInstance()->get(MessageRepository::class);
	}

	private function getMessageParamsRepository(): MessageParamsRepository
	{
		return ServiceLocator::getInstance()->get(MessageParamsRepository::class);
	}
}
