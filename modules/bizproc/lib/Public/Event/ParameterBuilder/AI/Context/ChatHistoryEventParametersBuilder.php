<?php

namespace Bitrix\Bizproc\Public\Event\ParameterBuilder\AI\Context;

use Bitrix\Bizproc\Internal\Integration\AI\Event\ChatHistoryAiEventHandler;
use Bitrix\Bizproc\Integration\ImBot\BizprocBot;
use Bitrix\Bizproc\Internal\Integration\ImBot\Builder\ChatHistory;
use Bitrix\Bizproc\Internal\Integration\AI\Event\EventHandler;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Loader;
use Psr\Log\LoggerInterface;

class ChatHistoryEventParametersBuilder
{
	private const LOGGER_ID = 'bizproc.ai.chatHistory';

	public function __construct(
		private readonly array $workflowTriggerData,
		private readonly ?LoggerInterface $logger = null,
	) {}

	public function isSupported(): bool
	{
		if (!Loader::includeModule('im') || !Loader::includeModule('imbot'))
		{
			return false;
		}

		return ChatHistory::isSupported();
	}

	public function getContextId(): string
	{
		return EventHandler::CONTEXT_ID_CHAT_HISTORY;
	}

	public function getContextModule(): string
	{
		return EventHandler::CONTEXT_MODULE;
	}

	public function getParams(): array
	{
		if (!$this->isSupported())
		{
			return [];
		}

		$botId = (int)($this->workflowTriggerData[BizprocBot::FIELD_BOT_ID] ?? 0);
		$messageId = (int)($this->workflowTriggerData[BizprocBot::FIELD_ID] ?? 0);
		if (!$botId || !$messageId)
		{
			return [];
		}

		$params = [
			ChatHistoryAiEventHandler::PARAM_MESSAGE_ID => $messageId,
			ChatHistoryAiEventHandler::PARAM_BOT_ID => $botId,
		];

		// the signature is made by the bot when the message starts the workflow, never here
		$signature = $this->workflowTriggerData[BizprocBot::FIELD_CHAT_HISTORY_SIGNATURE] ?? null;
		if (is_string($signature) && $signature !== '')
		{
			$params[ChatHistoryAiEventHandler::PARAM_SIGNATURE] = $signature;
		}
		else
		{
			$this->logUnsignedTriggerData($messageId, $botId);
		}

		return $params;
	}

	private function logUnsignedTriggerData(int $messageId, int $botId): void
	{
		// pairs of other bots, e.g. OpenlinesBizprocBot, are not signed by design
		if (!BizprocBot::isExistsById($botId))
		{
			return;
		}

		$logger = $this->logger ?? (new LoggerFactory())->createById(self::LOGGER_ID);
		$logger?->warning(
			'The trigger data of message {messageId} and bot {botId} has no chat history signature: {reason}',
			['reason' => 'unsigned_trigger_data', 'messageId' => $messageId, 'botId' => $botId],
		);
	}
}