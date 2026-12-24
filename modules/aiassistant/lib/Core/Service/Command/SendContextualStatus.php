<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Command;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Helper\ChatScenarioHelper;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Im\ServiceBlockAvailability;
use Bitrix\AiAssistant\Core\Message\StatusMessage;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Service\StopPresentationService;
use Bitrix\AiAssistant\Core\Repository\MessageRepository;
use Bitrix\AiAssistant\Core\Repository\SessionRepository;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\AiAssistant\Core\Service\SimpleReasoning\ReasoningPlanLifecycle;
use Bitrix\AiAssistant\Core\Service\SimpleReasoning\ReasoningPlanPosition;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockItem;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockService;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;

/**
 * Updates the bot's "thinking" placeholder in chat: one AiAssistantSearch block whose
 * status text changes on every substep, then is replaced by fold-list + final answer
 * in AiServiceCallback. contextId scopes the placeholder per request to avoid races.
 */
class SendContextualStatus extends BaseCommand
{
	public const COMMAND_NAME = 'sendContextualStatus';
	public const THINKING_SEARCH_BLOCK_ID = 'aiassistant-thinking-search';
	public const THINKING_FOLD_BLOCK_ID = 'aiassistant-thinking-fold';
	public const THINKING_HISTORY_KEY = 'thinkingHistory';
	public const THINKING_PLAN_HISTORY_ITEMS_KEY = 'thinkingPlanHistoryItems';
	public const THINKING_STARTED_AT_KEY = 'thinkingStartedAt';
	public const CONTEXT_ID_KEY = 'contextId';

	public const PENDING_LOCK_TIMEOUT = 5;

	private const THINKING_HISTORY_MAX_ITEMS = 50;

	public static function buildPendingLockKey(int $chatId, ?string $contextId): ?string
	{
		if ($contextId === null || $contextId === '')
		{
			return null;
		}

		return "aiassistant_pending_{$chatId}_{$contextId}";
	}

	protected function validate(): bool
	{
		return isset($this->args['message']) && is_string($this->args['message']);
	}

	protected function process(): void
	{
		if ($this->chatContext->chatId <= 0)
		{
			return;
		}

		$rawMessage = $this->args['message'];
		if (trim($rawMessage) === '')
		{
			return;
		}

		$chat = $this->resolveChat($this->chatContext->chatId);
		$chatId = $chat->getChatId();
		if ($chatId === null || $chatId <= 0)
		{
			return;
		}

		$contextId = $this->chatContext->contextId;
		if ($contextId === null || $contextId === '')
		{
			$this->appendLegacyStatus($rawMessage);

			return;
		}

		$agentMessageId = $this->getSessionRepository()->getAgentMessageId($contextId);
		if (
			$agentMessageId === null
			&& !ServiceLocator::getInstance()->get(Feature::class)->isContextualStatusSupported()
			&& !$this->supportsLateAgentStop($chat)
		)
		{
			$this->appendLegacyStatus($rawMessage);

			return;
		}

		$newLine = trim(\CTextParser::clearAllTags($rawMessage));
		if ($newLine === '')
		{
			return;
		}

		$lockKey = self::buildPendingLockKey($chatId, $contextId);
		if ($lockKey === null)
		{
			return;
		}

		$conn = Application::getConnection();
		if (!$conn->lock($lockKey, self::PENDING_LOCK_TIMEOUT))
		{
			return;
		}

		try
		{
			if ($this->tryReplaceCurrentStatus($chat, $newLine))
			{
				return;
			}

			if (!$this->getSessionRepository()->existsByContextId($contextId))
			{
				return;
			}

			$this->sendNewPendingMessage($chat, $newLine, $this->chatContext->botId);
		}
		finally
		{
			$conn->unlock($lockKey);
		}
	}

	/** @internal protected as a test seam for a chat deleted before the callback arrived. */
	protected function resolveChat(int $chatId): Chat
	{
		return Chat::getInstance($chatId);
	}

	/** @internal protected only as a test seam; group requests always carry the dormant stop callback. */
	protected function supportsLateAgentStop(Chat $chat): bool
	{
		return ChatScenarioHelper::isRealGroupChat($chat);
	}

	private function tryReplaceCurrentStatus(Chat $chat, string $newLine): bool
	{
		$pendingMessageId = $this->getSessionRepository()->getAgentMessageId($this->chatContext->contextId);
		if ($pendingMessageId === null)
		{
			return false;
		}

		$imMessage = $chat->getMessage($pendingMessageId);
		if ($imMessage === null)
		{
			return false;
		}
		$chatId = $chat->getChatId();
		if ($chatId === null)
		{
			return false;
		}

		$paramsRepo = $this->getMessageParamsRepository();
		$existingParams = $paramsRepo->getMessageParams($pendingMessageId);
		if (in_array(
			$existingParams[StopPresentationService::STATE_PARAM] ?? null,
			[StopPresentationService::STATE_STOPPING, StopPresentationService::STATE_STOPPED],
			true,
		))
		{
			return true;
		}

		// The route turned out to be the agent one: preserve the plan steps already shown before this
		// bubble starts accumulating agent substeps, then stop carrying the simple-mode plan.
		$planPositionService = $this->getReasoningPlanPosition();
		$plan = $planPositionService->readFromMessage($imMessage);
		$planPosition = $plan !== [] ? $planPositionService->position($plan, time()) : null;
		if ($planPosition !== null)
		{
			$history = is_array($existingParams[self::THINKING_HISTORY_KEY] ?? null)
				? $existingParams[self::THINKING_HISTORY_KEY]
				: [];
			$planHistoryItems = $existingParams[self::THINKING_PLAN_HISTORY_ITEMS_KEY] ?? null;
			$planHistoryItems = is_int($planHistoryItems)
				? $planHistoryItems
				: ($history === [] ? 0 : 1);
			$existingParams[self::THINKING_HISTORY_KEY] = $planPositionService->foldTexts(
				$plan,
				$planPosition,
				$history,
				$planHistoryItems,
			);
			$existingParams[self::THINKING_PLAN_HISTORY_ITEMS_KEY] = count(
				$planPositionService->foldTexts($plan, $planPosition),
			);
			if (count($existingParams[self::THINKING_HISTORY_KEY]) > self::THINKING_HISTORY_MAX_ITEMS)
			{
				$existingParams[self::THINKING_HISTORY_KEY] = array_slice(
					$existingParams[self::THINKING_HISTORY_KEY],
					-self::THINKING_HISTORY_MAX_ITEMS,
				);
			}
		}
		if ($planPosition === null)
		{
			$this->getReasoningPlanLifecycle()->dropPlanParam($imMessage, $this->chatContext->contextId);
		}
		$saveParams = fn(array $params): bool => $this->saveTransitionParams(
			$paramsRepo,
			$imMessage,
			$pendingMessageId,
			$chatId,
			$params,
			$planPosition,
		);

		if ($imMessage->getBlocksBuilder() === null)
		{
			if ($planPosition !== null)
			{
				$saveParams($existingParams);
			}

			return true;
		}

		// Thinking block gone — final merge already finalized this bubble; drop late substep.
		if ($imMessage->getBlocksBuilder()->getBlockById(self::THINKING_SEARCH_BLOCK_ID) === null)
		{
			if ($planPosition !== null)
			{
				$saveParams($existingParams);
			}

			return true;
		}

		$history = is_array($existingParams[self::THINKING_HISTORY_KEY] ?? null)
			? $existingParams[self::THINKING_HISTORY_KEY]
			: [];
		$history[] = $newLine;

		if (count($history) > self::THINKING_HISTORY_MAX_ITEMS)
		{
			$history = array_slice($history, -self::THINKING_HISTORY_MAX_ITEMS);
		}

		$existingParams[self::THINKING_HISTORY_KEY] = $history;
		$existingParams['messageType'] = MessageType::PendingResponse->value;
		if (!$saveParams($existingParams))
		{
			// The current bubble exists, but its history is not durable. Consume the callback without
			// updating the block so process() cannot publish the same status through a legacy fallback.
			return true;
		}

		$blockItem = BlockItem::createAiAssistantSearchBlock(
			self::getThinkingTitle(),
			$newLine,
			self::THINKING_SEARCH_BLOCK_ID,
		);
		if (ServiceBlockAvailability::isAvailable())
		{
			$blockItem = $blockItem->asService();
		}

		$updateResult = (new BlockService())->updateBlock(
			$imMessage,
			self::THINKING_SEARCH_BLOCK_ID,
			$blockItem,
		);

		if (!$updateResult->isSuccess())
		{
			return true;
		}

		return true;
	}

	private function saveTransitionParams(
		MessageParamsRepository $paramsRepository,
		Message $message,
		int $messageId,
		int $chatId,
		array $params,
		?int $planPosition,
	): bool
	{
		$saved = $paramsRepository->setMessageParams($messageId, $chatId, $params);
		if ($saved && $planPosition !== null)
		{
			$this->getReasoningPlanLifecycle()->dropPlanParam(
				$message,
				$this->chatContext->contextId,
				position: $planPosition,
			);
		}

		return $saved;
	}

	/** @internal protected only as a test seam (routing tests stub the real chat send); not a stable override point. */
	protected function sendNewPendingMessage(Chat $chat, string $newLine, ?int $botId): void
	{
		// process() already holds the pending lock here, so use the under-lock create
		// (re-locking would self-deadlock). Fall back to the legacy status on failure.
		$created = (new PendingPlaceholderCreator())->createPlaceholderUnderLock(
			$chat,
			$this->chatContext->contextId,
			$botId,
			$this->chatContext->shouldReplyToParent,
			$this->chatContext->lastMessageId,
			$newLine,
		);

		if (!$created)
		{
			$this->appendLegacyStatus($newLine);
		}
	}

	/** @internal shared with PendingPlaceholderCreator so the early bubble and the report_step path render one title. */
	public static function getThinkingTitle(): string
	{
		return (string)Loc::getMessage('AIASSISTANT_THINKING_TITLE');
	}

	/**
	 * Fallback step seeded when the agent answered without any report_step, so the final message
	 * still renders the standard dimmed, collapsible thinking fold instead of a bare duration line.
	 */
	public static function getGenericThinkingStep(): string
	{
		return (string)Loc::getMessage('AIASSISTANT_THINKING_GENERIC_STEP');
	}

	public static function resolveComponentId(?int $botId): string
	{
		if (self::isCopilotSender($botId))
		{
			return CopilotChatBot::MESSAGE_COMPONENT_ID;
		}

		return ImBot::AI_ASSISTANT_MESSAGE_TYPE;
	}

	public static function isCopilotSender(?int $botId): bool
	{
		return $botId !== null && $botId !== ImBot::getBotId();
	}

	private function getReasoningPlanLifecycle(): ReasoningPlanLifecycle
	{
		return ServiceLocator::getInstance()->get(ReasoningPlanLifecycle::class);
	}

	private function getReasoningPlanPosition(): ReasoningPlanPosition
	{
		return ServiceLocator::getInstance()->get(ReasoningPlanPosition::class);
	}

	private function getMessageParamsRepository(): MessageParamsRepository
	{
		return ServiceLocator::getInstance()->get(MessageParamsRepository::class);
	}

	private function getSessionRepository(): SessionRepository
	{
		return ServiceLocator::getInstance()->get(SessionRepository::class);
	}

	private function appendLegacyStatus(string $rawMessage): void
	{
		$newLine = trim($rawMessage);
		if ($newLine === '')
		{
			return;
		}

		$contextId = $this->chatContext->contextId;
		if (!empty($contextId) && !$this->getSessionRepository()->existsByContextId($contextId))
		{
			return;
		}

		$chatId = $this->chatContext->chatId;
		$chat = Chat::getInstance($chatId);
		$messageRepository = ServiceLocator::getInstance()->get(MessageRepository::class);
		$lastMessage = $messageRepository->getMessageById($chat->getLastMessageId());
		$botId = $this->chatContext->botId;

		if ($lastMessage?->type === MessageType::StatusMessage)
		{
			$imMessage = $chat->getMessage($lastMessage->id);
			if ($imMessage !== null)
			{
				$baseText = $imMessage->getMessage() ?? $lastMessage->content;
				$saveResult = $imMessage->setMessage($baseText . "\n" . $newLine)->save();
				if ($saveResult->isSuccess())
				{
					$chat->sendPushUpdateMessage($imMessage);

					return;
				}
			}
		}

		ServiceLocator::getInstance()->get(MessageSender::class)
			->sendMessage(
				$chatId,
				(new StatusMessage($newLine))->setNotify(false),
				$botId
			)
		;
	}
}
