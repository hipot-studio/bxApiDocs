<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Command;

use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\Loader;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Core\Message\DefaultMessage;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Regeneration\Service\AnswerVersionService;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\AiAssistant\Facade\User;
use Bitrix\Im\Bot;
use Bitrix\Im\Bot\Keyboard;
use Bitrix\Im\Model\MessageParamTable;
use Bitrix\Im\Model\MessageTable;
use Bitrix\Im\V2\Message;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Text\Emoji;
use Bitrix\Main\Web\Json;

class ShowCopilotMessage extends BaseCommand
{
	private string $langId;

	private MessageSender $messageSender;

	protected function validate(): bool
	{
		$isValid = isset($this->args['messageId'], $this->args['originalQuestion']);

		return $isValid;
	}

	protected function process(): void
	{
		$this->langId = User::getUserLanguage();

		$this->messageSender = ServiceLocator::getInstance()->get(MessageSender::class);

		if ($this->isCopilotAvailable())
		{
			$this->sendCopilotMessage();
		}
		else
		{
			$this->sendErrorMessage();
		}
	}

	private function isCopilotAvailable(): bool
	{
		if (!Loader::includeModule('imbot'))
		{
			return false;
		}

		return CopilotChatBot::isEnabled();
	}

	private function sendCopilotMessage(): void
	{
		$message = $this->args['message'] ?? Loc::getMessage('AIASSISTANT_YOU_QUESTION_TOO_COMPLEX_CREATE_COPILOT_CHAT', null, $this->langId);

		$buttonText = Loc::getMessage('AIASSISTANT_GO_TO_COPILOT_CHAT', null, $this->langId);

		$buttonData = [
			'messageId' => $this->args['messageId'],
			'originalQuestion' => $this->args['originalQuestion'],
			'contextSummary' => $this->args['contextSummary'] ?? null,
		];

		$copilotMessage = (new DefaultMessage($message))
			->addButton(
				$buttonText,
				$buttonText,
				null,
				'createCopilotMessage',
				$buttonData,
			)
		;
		if (($this->args['reuseVersionedMessage'] ?? false) === true)
		{
			$messageId = $this->getBoundVersionedMessageId();
			$keyboard = ImBot::processKeyboard($copilotMessage, $this->chatContext->botId);
			$updated = isset($this->args[self::PUBLICATION_ARGS])
				? $this->updateVersionedKeyboard($messageId, $keyboard)
				: $this->updateExistingMessage($messageId, ['KEYBOARD' => $keyboard]);
			if (!$updated)
			{
				throw new \RuntimeException('Unable to update the versioned Copilot message');
			}
		}
		else
		{
			$messageId = $this->sendCommandMessage($this->messageSender, $copilotMessage);
		}

		$chatAnalytics = $this->getAnalyticsService()->getChatAnalytics((int)$this->args['messageId']);
		if ($chatAnalytics !== null)
		{
			if ($messageId > 0)
			{
				$this->getAnalyticsService()->saveChatAnalytics(
					$messageId,
					$this->chatContext->chatId,
					$chatAnalytics,
				);
			}
		}
		$this->getAnalyticsService()->sendReceivedResultEventWithCopilotButton($chatAnalytics);
	}

	private function updateVersionedKeyboard(int $messageId, Keyboard $keyboard): bool
	{
		if (MessageTable::getConnectionName() !== MessageParamTable::getConnectionName())
		{
			throw new \RuntimeException('Callback command update requires one database connection');
		}
		$connection = Application::getConnection(MessageParamTable::getConnectionName());
		$level = method_exists($connection, 'getTransactionLevel') ? $connection->getTransactionLevel() : null;
		$committing = false;
		$connection->startTransaction();
		try
		{
			// Native click updates the same PARAM row; hold its lock through the keyboard replacement.
			$sql = MessageParamTable::query()->setSelect(['ID', 'PARAM_JSON'])
				->where('MESSAGE_ID', $messageId)->where('PARAM_NAME', 'KEYBOARD')
				->where('MESSAGE.CHAT_ID', $this->chatContext->chatId)
				->where('MESSAGE.AUTHOR_ID', $this->chatContext->botId)->setLimit(2)->getQuery()
			;
			$rows = $connection->query($sql . ' FOR UPDATE')->fetchAll();
			if (count($rows) > 1)
			{
				throw new \RuntimeException('Callback command keyboard is ambiguous');
			}
			if ($rows !== [])
			{
				$persisted = Json::decode(Emoji::decode($rows[0]['PARAM_JSON']));
				if (!is_array($persisted))
				{
					throw new \RuntimeException('Callback command keyboard is invalid');
				}
				$keyboard = ImBot::preserveDisabledCommandButtons($keyboard, $persisted);
			}
			if (!$this->updateExistingMessage($messageId, ['KEYBOARD' => $keyboard]))
			{
				throw new \RuntimeException('Unable to update the versioned Copilot message');
			}
			$committing = true;
			$connection->commitTransaction();

			return true;
		}
		catch (\Throwable $error)
		{
			$unfinished = $level === null ? !$committing : $connection->getTransactionLevel() > $level;
			if ($unfinished)
			{
				try
				{
					$connection->rollbackTransaction();
				}
				catch (\Throwable)
				{
					// Preserve the update failure if nested rollback also throws.
				}
			}

			throw $error;
		}
	}

	private function sendErrorMessage(): void
	{
		if (($this->args['reuseVersionedMessage'] ?? false) === true)
		{
			if (!$this->updateExistingMessage($this->getBoundVersionedMessageId(), [
				'MESSAGE' => Loc::getMessage('AIASSISTANT_COPILOT_UNAVAILABLE_MSGVER_1', null, $this->langId),
				'KEYBOARD' => 'N',
			]))
			{
				throw new \RuntimeException('Unable to update the versioned Copilot error');
			}

			return;
		}
		$this->sendCommandMessage(
			$this->messageSender,
			new DefaultMessage(Loc::getMessage('AIASSISTANT_COPILOT_UNAVAILABLE_MSGVER_1', null, $this->langId)),
		);
	}

	private function getBoundVersionedMessageId(): int
	{
		$messageId = $this->args['messageId'];
		$inspection = $this->getAnswerVersionService()->inspectCallback(
			$this->chatContext->chatId, $this->chatContext->lastMessageId,
			(string)$this->chatContext->contextId, $messageId,
		);
		$message = new Message($messageId);
		if (($inspection['kind'] ?? null) !== 'terminal'
			|| ($inspection['attempt']['state'] ?? null) !== 'success'
			|| ($inspection['chain']['v2']['mainMessageId'] ?? null) !== $messageId
			|| $message->getChatId() !== $this->chatContext->chatId
			|| $message->getAuthorId() !== $this->chatContext->botId)
		{
			throw new \RuntimeException('Copilot message is not the current versioned result');
		}

		return $messageId;
	}

	protected function updateExistingMessage(int $messageId, array $fields): bool
	{
		return (bool)Bot::updateMessage(['BOT_ID' => $this->chatContext->botId],
			['MESSAGE_ID' => $messageId, ...$fields]);
	}

	protected function getAnswerVersionService(): AnswerVersionService
	{
		return ServiceLocator::getInstance()->get(AnswerVersionService::class);
	}

	protected function getAnalyticsService(): AnalyticsService
	{
		return ServiceLocator::getInstance()->get(AnalyticsService::class);
	}
}
