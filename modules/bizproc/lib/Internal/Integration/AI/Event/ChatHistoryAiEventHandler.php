<?php

namespace Bitrix\Bizproc\Internal\Integration\AI\Event;

use Bitrix\Bizproc\Integration\ImBot\BizprocBot;
use Bitrix\Bizproc\Internal\Integration\AI\DTO\MessageCollection;
use Bitrix\Bizproc\Internal\Integration\AI\Security\ChatHistoryParamsSigner;
use Bitrix\Bizproc\Internal\Integration\ImBot\Builder\ChatHistory;
use Bitrix\Im\V2\Message;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Psr\Log\LoggerInterface;

class ChatHistoryAiEventHandler
{
	public const PARAM_MESSAGE_ID = 'messageId';
	public const PARAM_SALT = 'salt';
	public const PARAM_USE_PSEUDONYMIZER = 'usePseudonymizer';
	public const PARAM_BOT_ID = 'botId';
	public const PARAMETER_PARAMS = 'params';
	public const PARAM_SIGNATURE = 'signature';
	private const CONTEXT_AMOUNT_DEFAULT = 25;
	private const LOGGER_ID = 'bizproc.ai.chatHistory';

	private static ?LoggerInterface $logger = null;

	/**
	 * Replaces the logger of the rejected pairs, null brings back the one of LoggerFactory.
	 */
	public static function setLogger(?LoggerInterface $logger): void
	{
		self::$logger = $logger;
	}

	/**
	 * @param Event $event
	 *
	 * @return array{messages: list<array{content: string, role: string}>} Messages in descending order from new to old
	 */
	public static function makeChatHistoryResponse(Event $event): array
	{
		$messageId = (int)($event->getParameter(self::PARAMETER_PARAMS)[self::PARAM_MESSAGE_ID] ?? 0);
		$botId = (int)($event->getParameter(self::PARAMETER_PARAMS)[self::PARAM_BOT_ID] ?? 0);
		$signature = $event->getParameter(self::PARAMETER_PARAMS)[self::PARAM_SIGNATURE] ?? null;

		// the pair comes from the caller of ai, only the signature of the bot proves it was not chosen there
		if (!(new ChatHistoryParamsSigner())->isValid($messageId, $botId, $signature))
		{
			self::logRejectedPair($messageId, $botId);

			return self::makeEmptyResponse();
		}

		$salt = (int)($event->getParameter(self::PARAM_SALT) ?? 0);
		$usePseudonymizer = (int)($event->getParameter(self::PARAM_USE_PSEUDONYMIZER) ?? false);

		if (!$messageId || !$botId)
		{
			return self::makeEmptyResponse();
		}

		if (!ChatHistory::isSupported())
		{
			return self::makeEmptyResponse();
		}

		$message = new Message($messageId);
		if (!$message->getId() || !$message->getChatId())
		{
			return self::makeEmptyResponse();
		}

		$chat = $message->getChat();
		if (!in_array($botId, $chat->getBotInChat(), true))
		{
			return self::makeEmptyResponse();
		}

		if (!BizprocBot::isExistsById($botId))
		{
			return self::makeEmptyResponse();
		}

		return (new ChatHistory($message, self::CONTEXT_AMOUNT_DEFAULT, $botId, $salt, $usePseudonymizer))
			->build()
		;
	}

	private static function logRejectedPair(int $messageId, int $botId): void
	{
		// BizprocBot extends a class of imbot; pairs of other bots, e.g. OpenlinesBizprocBot, are not signed by design
		if ($botId <= 0 || !Loader::includeModule('imbot') || !BizprocBot::isExistsById($botId))
		{
			return;
		}

		$logger = self::$logger ?? (new LoggerFactory())->createById(self::LOGGER_ID);
		$logger?->warning(
			'The chat history pair of message {messageId} and bot {botId} is rejected: {reason}',
			['reason' => 'invalid_signature', 'messageId' => $messageId, 'botId' => $botId],
		);
	}

	private static function makeEmptyResponse(): array
	{
		return (new MessageCollection())->toArray();
	}
}
