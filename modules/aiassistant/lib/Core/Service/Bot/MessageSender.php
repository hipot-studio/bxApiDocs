<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Bot;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Message\ErrorMessage;
use Bitrix\AiAssistant\Core\Message\Message;
use Bitrix\AiAssistant\Core\Message\StatusMessage;
use Bitrix\AiAssistant\Core\Repository\MessageRepository;
use Bitrix\Ai\Services\MarkdownToBBCodeTranslationService;
use Bitrix\Im\Bot;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\MessageCollection;
use Bitrix\Im\V2\Reading\Counter\CountersUpdater;
use Bitrix\Main\DI\ServiceLocator;

class MessageSender
{
	public function __construct(
		private readonly MessageRepository $messageRepository,
		private readonly BotManager $botManager,
		private readonly MarkdownToBBCodeTranslationService $markdownToBBCodeTranslationService,
		private readonly SourceMarkerConverter $sourceMarkerConverter = new SourceMarkerConverter(),
	)
	{
	}

	public function sendMessage(int $chatId, Message $message, ?int $botId = null): int
	{
		$message->setContent(
			self::applyMarkdownGate(
				$this->markdownToBBCodeTranslationService,
				$message->getContent(),
				$this->sourceMarkerConverter,
				$message->getSources(),
			),
		);

		return $this->postMessage($chatId, $message, $botId);
	}

	/**
	 * Publishes as the user, not as the bot: a scheduled run has to show in the chat what was asked,
	 * and the chat history of later turns has to carry that intent. The run marker travels in PARAMS
	 * so the bot recognizes the message it submitted itself and stays silent
	 * (see ImBot::isScheduledTaskRequest()).
	 */
	public function sendUserMessage(int $chatId, int $userId, string $text, array $params = []): int
	{
		$messageId = (int)\CIMMessenger::Add([
			'TO_CHAT_ID' => $chatId,
			'FROM_USER_ID' => $userId,
			'MESSAGE' => $text,
			'SYSTEM' => 'N',
			'PARAMS' => $params,
		]);
		if ($messageId > 0)
		{
			$this->markMessageReadByBot($chatId, $messageId);
		}

		return $messageId;
	}

	/** Clears bot unread state without exposing an automatic read receipt in group chats. */
	private function markMessageReadByBot(int $chatId, int $messageId): void
	{
		try
		{
			$chat = Chat::getInstance($chatId);
			$botId = $this->botManager->getMartaBotId();
			if (!$chat->getRelationByUserId($botId))
			{
				return;
			}

			$messages = new MessageCollection([$messageId]);
			if ($chat->getUserCount() !== 2)
			{
				ServiceLocator::getInstance()->get(CountersUpdater::class)
					->delete()->byMessages($messages)->forUser($botId)->execute()
				;

				return;
			}

			$chat
				->withContextUser($botId)
				->readMessages($messages)
			;
		}
		catch (\Throwable)
		{
		}
	}

	public function sendMessageWithoutMark(Chat $chat, int $botId, string $message): void
	{
		$messageObject
			= (new \Bitrix\Im\V2\Message())
				->setMessage($message)
				->setAuthorId($botId)
				->setChat($chat)
		;

		$chat->sendMessage($messageObject);
	}

	public function sendStatusMessage(int $chatId, StatusMessage $message): void
	{
		$chat = Chat::getInstance($chatId);
		$lastMessage = $this->messageRepository->getMessageById($chat->getLastMessageId());
		if ($lastMessage !== null && $lastMessage->type === MessageType::StatusMessage)
		{
			\CIMMessenger::Update(
				$lastMessage->id,
				$message->getContent(),
				true,
				false,
				$this->botManager->getMartaBotId(),
			);
		}
		else
		{
			$this->sendMessage($chatId, $message);
		}
	}

	public function sendError(int $chatId, ErrorMessage $message, ?int $botId = null): int
	{
		return ImBot::addMessage($chatId, $message, $botId);
	}

	public function deleteMessage(int $messageId): bool
	{
		return ImBot::deleteMessage($messageId);
	}

	public function sendNotifyMessage(array $message): void
	{
		Bot::addMessage(['BOT_ID' => ImBot::getBotId()], $message);
	}

	protected function postMessage(int $chatId, Message $message, ?int $botId): int
	{
		return ImBot::addMessage($chatId, $message, $botId);
	}

	/**
	 * The one place the native-Markdown rule lives, so the two publication points cannot drift
	 * apart. The service is an argument because one caller injects it and the other only has the
	 * locator.
	 */
	public static function applyMarkdownGate(
		MarkdownToBBCodeTranslationService $service,
		string $text,
		SourceMarkerConverter $markers,
		array $sources,
	): string
	{
		if (!ServiceLocator::getInstance()->get(Feature::class)->isNativeMarkdownEnabled())
		{
			// Markers last here: the converter reads Markdown, and a source label is a host - one
			// spelled "_docs_" would publish as "[i]docs[/i]".
			return $markers->convert($service->convert($text), $sources);
		}

		// Markers first here: the gate refuses an answer the chat would cut, and only the text the
		// markers have already grown is the text the chat measures.
		$text = $markers->convert($text, $sources);

		// Module ai updates on its own schedule: an older one has the service but not the method.
		return method_exists($service, 'convertInlineMath') ? $service->convertInlineMath($text) : $text;
	}
}
