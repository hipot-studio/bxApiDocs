<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Command;

use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Core\Dto\ChatContextDto;
use Bitrix\AiAssistant\Core\Message\DefaultMessage;
use Bitrix\AiAssistant\Core\Message\Parameter\DefaultParameter;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\AiAssistant\Core\Service\Bot\SourceMarkerConverter;
use Bitrix\Ai\Services\MarkdownToBBCodeTranslationService;
use Bitrix\Im\Model\MessageTable;
use Bitrix\Im\Model\MessageParamTable;
use Bitrix\Im\V2\Chat;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\Web\Json;
use Bitrix\Imbot\Bot\CopilotChatBot;

abstract class BaseCommand implements CommandInterface
{
	public const PUBLICATION_PARAM = 'AI_ASSISTANT_CALLBACK_COMMAND_ID';
	public const PUBLICATION_ARGS = 'versionedCommandPublication';

	/** @internal Batched native material read for server-correlated publication receipts. */
	public static function readPublicationParams(array $messageIds): array
	{
		$result = [];
		foreach (array_chunk(array_values(array_unique($messageIds)), 500) as $chunk)
		{
			$rows = MessageParamTable::query()->setSelect(['MESSAGE_ID', 'PARAM_NAME', 'PARAM_VALUE', 'PARAM_JSON'])
				->whereIn('MESSAGE_ID', $chunk)->whereIn('PARAM_NAME', ['KEYBOARD', 'COMPONENT_ID'])
				->setLimit(count($chunk) * 2 + 1)->fetchAll()
			;
			foreach ($rows as $row)
			{
				$id = (int)$row['MESSAGE_ID'];
				$name = $row['PARAM_NAME'];
				if (isset($result[$id][$name]))
				{
					throw new \RuntimeException('Callback publication material is ambiguous');
				}
				$result[$id][$name] = $name === 'KEYBOARD'
					? Json::decode($row['PARAM_JSON']) : $row['PARAM_VALUE'];
			}
		}

		return $result;
	}

	public function __construct(
		protected readonly AiBot $aiBot,
		protected readonly ChatContextDto $chatContext,
		protected readonly array $args,
	)
	{
	}

	public function exec(): void
	{
		if (!$this->validate())
		{
			return;
		}

		$this->process();
	}

	/** Receipts follow the commit; native publication and its correlation marker must be atomic. */
	protected function sendCommandMessage(MessageSender $sender, DefaultMessage $message): int
	{
		$publication = $this->args[self::PUBLICATION_ARGS] ?? null;
		if ($publication === null)
		{
			return $sender->sendMessage($this->chatContext->chatId, $message, $this->chatContext->botId);
		}
		$token = $publication['token'] ?? null;
		if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1)
		{
			throw new \RuntimeException('Callback command publication is invalid');
		}
		$published = $publication['published'] ?? null;
		if ($published !== null)
		{
			$text = MessageSender::applyMarkdownGate(
				ServiceLocator::getInstance()->get(MarkdownToBBCodeTranslationService::class),
				$message->getContent(), new SourceMarkerConverter(), $message->getSources(),
			);
			$this->validateCommandPublication($published, $token, $text, $message);

			return (int)$published['MESSAGE_ID'];
		}
		if (MessageTable::getConnectionName() !== MessageParamTable::getConnectionName())
		{
			throw new \RuntimeException('Callback command publication requires one database connection');
		}
		$connection = Application::getConnection(MessageTable::getConnectionName());
		$level = method_exists($connection, 'getTransactionLevel') ? $connection->getTransactionLevel() : null;
		$committing = false;
		$connection->startTransaction();
		try
		{
			$message->addParam(new DefaultParameter(self::PUBLICATION_PARAM, $token));
			$id = $sender->sendMessage($this->chatContext->chatId, $message, $this->chatContext->botId);
			$rows = MessageParamTable::query()
				->setSelect(['MESSAGE_ID', 'PARAM_VALUE', 'MESSAGE_TEXT' => 'MESSAGE.MESSAGE',
					'CHAT_ID' => 'MESSAGE.CHAT_ID', 'AUTHOR_ID' => 'MESSAGE.AUTHOR_ID', 'NOTIFY_TYPE' => 'MESSAGE.NOTIFY_TYPE'])
				->where('MESSAGE_ID', $id)->where('PARAM_NAME', self::PUBLICATION_PARAM)
				->where('PARAM_VALUE', $token)->setLimit(2)->fetchAll()
			;
			if ($id <= 0 || count($rows) !== 1)
			{
				throw new \RuntimeException('Callback command publication could not be confirmed');
			}
			$rows[0]['MATERIAL'] = self::readPublicationParams([$id])[$id] ?? [];
			$this->validateCommandPublication($rows[0], $token, $message->getContent(), $message);
			$committing = true;
			$connection->commitTransaction();

			return $id;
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
					// Nested rollback may throw after restoring the savepoint; keep the original failure.
				}
			}
			Chat::cleanCache($this->chatContext->chatId);

			throw $error;
		}
	}

	private function validateCommandPublication(array $row, string $token, string $text, DefaultMessage $message): void
	{
		$nativeText = (new \Bitrix\Im\V2\Message())->setMessage($text)->getMessage();
		$component = Loader::includeModule('imbot') && $this->chatContext->botId === CopilotChatBot::getBotId()
			? CopilotChatBot::MESSAGE_COMPONENT_ID : ImBot::AI_ASSISTANT_MESSAGE_TYPE;
		$keyboard = ImBot::processKeyboard($message, $this->chatContext->botId)?->getArray() ?? [];
		if ((int)($row['MESSAGE_ID'] ?? 0) <= 0 || ($row['PARAM_VALUE'] ?? null) !== $token
			|| (int)($row['CHAT_ID'] ?? 0) !== $this->chatContext->chatId
			|| (int)($row['AUTHOR_ID'] ?? 0) !== $this->chatContext->botId
			|| ($row['MESSAGE_TEXT'] ?? null) !== $nativeText || (int)($row['NOTIFY_TYPE'] ?? -1) !== 0
			|| ($row['MATERIAL']['COMPONENT_ID'] ?? null) !== $component
			|| !ImBot::commandKeyboardsMatch($keyboard, $row['MATERIAL']['KEYBOARD'] ?? []))
		{
			throw new \RuntimeException('Callback command publication does not match its step');
		}
	}

	abstract protected function process(): void;

	abstract protected function validate(): bool;
}
