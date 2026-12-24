<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Command;

use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Im\ServiceBlockAvailability;
use Bitrix\AiAssistant\Core\Model\MartaSessionTable;
use Bitrix\AiAssistant\Core\Regeneration\Service\AnswerVersionService;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Repository\SessionRepository;
use Bitrix\AiAssistant\Core\Service\SimpleReasoning\ReasoningPlanBuilder;
use Bitrix\AiAssistant\Core\Service\SimpleReasoning\ReasoningPlanLifecycle;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Integration\AI\RoleManager;
use Bitrix\Im\V2\Message as ImMessage;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Im\V2\Message\Send\SendingConfig;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockItem;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Builder as BlocksBuilder;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Creates the silent "thinking" placeholder bubble, shared by the early-dispatch
 * path (AiClient) and the report_step path (SendContextualStatus). Two entry points
 * separate locking from the under-lock create so the SendContextualStatus caller,
 * which already holds the pending lock, never re-locks (self-deadlock guard).
 *
 * With $withReasoningPlan the same bubble additionally carries the reasoning plan of a
 * simple-mode turn; how it is sent stays identical to the agent bubble.
 */
class PendingPlaceholderCreator
{
	public const REQUEST_COPILOT_ROLE_KEY = 'requestCopilotRole';
	private readonly RoleManager $roleManager;

	/**
	 * COMPONENT_PARAMS flag marking the message as the transient "thinking" placeholder,
	 * mirroring imbot CopilotChatBot::MESSAGE_PARAMS_ERROR ('COPILOT_ERROR'). Set once at
	 * creation; never written as false - the placeholder is deleted, not cleared.
	 */
	public const COPILOT_PROCESS = 'COPILOT_PROCESS';

	public function __construct(?RoleManager $roleManager = null)
	{
		$this->roleManager = $roleManager ?? new RoleManager();
	}

	/**
	 * Lock-acquiring entry for callers that hold no lock (AiClient early path).
	 * Best-effort: a null lock key or a lock miss is a clean no-op.
	 */
	public function ensurePlaceholder(
		int $chatId,
		?string $contextId,
		?int $botId,
		bool $shouldReplyToParent,
		int $replyToMessageId,
		?string $initialStatusLine,
		bool $withReasoningPlan = false,
		array $additionalMessageParams = [],
	): void
	{
		$lockKey = SendContextualStatus::buildPendingLockKey($chatId, $contextId);
		if ($lockKey === null)
		{
			return;
		}

		$conn = Application::getConnection();
		if (!$conn->lock($lockKey, SendContextualStatus::PENDING_LOCK_TIMEOUT))
		{
			return;
		}

		try
		{
			$this->createPlaceholderUnderLock(
				Chat::getInstance($chatId),
				$contextId,
				$botId,
				$shouldReplyToParent,
				$replyToMessageId,
				$initialStatusLine,
				$withReasoningPlan,
				$additionalMessageParams,
			);
		}
		finally
		{
			$conn->unlock($lockKey);
		}
	}

	/**
	 * Under-lock create for callers that already hold the pending lock. NEVER locks.
	 * Returns true when a placeholder was sent, false on idempotent/anti-orphan skip
	 * or build/send failure (the caller decides any fallback).
	 */
	public function createPlaceholderUnderLock(
		Chat $chat,
		?string $contextId,
		?int $botId,
		bool $shouldReplyToParent,
		int $replyToMessageId,
		?string $initialStatusLine,
		bool $withReasoningPlan = false,
		array $additionalMessageParams = [],
		bool $chatLockHeld = false,
	): bool
	{
		if ($contextId === null || $contextId === '')
		{
			return false;
		}

		$sessionRepo = $this->getSessionRepository();
		$guard = $sessionRepo->getPlaceholderGuardState($contextId);
		// Idempotent skip when a placeholder already exists; anti-orphan skip when the
		// session row is gone (cleaned up before this under-lock create reached it).
		if ($guard['agentMessageId'] !== null || !$guard['exists'])
		{
			return false;
		}

		// One reference point, so the plan's startedAt matches the date of the placeholder.
		$startedAt = time();
		$reasoningPlan = $withReasoningPlan ? $this->getReasoningPlanBuilder()->build($startedAt) : [];
		if ($reasoningPlan !== [])
		{
			$initialStatusLine ??= $this->resolveFirstPlanLine($reasoningPlan);
		}

		$hasInitialLine = $initialStatusLine !== null && $initialStatusLine !== '';

		// The search block rejects an empty text at build time; the empty thinking bubble
		// carries a single space so the animation + title render with no status line.
		$blockText = $hasInitialLine ? $initialStatusLine : ' ';

		$builder = new BlocksBuilder($chat);
		if (ServiceBlockAvailability::isAvailable())
		{
			$builder->addBlock(
				BlockItem::createAiAssistantSearchBlock(
					SendContextualStatus::getThinkingTitle(),
					$blockText,
					SendContextualStatus::THINKING_SEARCH_BLOCK_ID,
				)->asService(),
			);
		}
		else
		{
			$builder->addAiAssistantSearchBlock(
				SendContextualStatus::getThinkingTitle(),
				$blockText,
				id: SendContextualStatus::THINKING_SEARCH_BLOCK_ID,
			);
		}

		$builderResult = $builder->build();

		if (!$builderResult->isSuccess())
		{
			return false;
		}

		$builder = $builderResult->getBlocksBuilder();

		$message = (new ImMessage())
			->setMessage($builder->getPayloadText())
			->setBlocksBuilder($builder)
			->setAuthorId($botId ?? 0)
			->setChat($chat)
			->disableNotify()
		;

		$message->addParam(Params::COMPONENT_ID, SendContextualStatus::resolveComponentId($botId));
		if (SendContextualStatus::isCopilotSender($botId))
		{
			$copilotRole = $this->resolveCopilotRole($chat->getChatId(), $replyToMessageId);
			if ($copilotRole !== null)
			{
				$message->addParam(Params::COPILOT_ROLE, $copilotRole);
			}
		}
		$message->addParam(Params::COMPONENT_PARAMS, [self::COPILOT_PROCESS => true]);

		if ($shouldReplyToParent)
		{
			$message->addParam(Params::REPLY_ID, $replyToMessageId);
		}

		// Before the save, unlike the params written below: the pull event about the new
		// message carries only what the message already holds.
		if ($reasoningPlan !== [])
		{
			$message->addParam(ReasoningPlanLifecycle::PLAN_PARAM, $reasoningPlan);
		}

		// The disallowed push still lets the plan reach every client: the MessageSend pull event is
		// published unconditionally, the flag only suppresses the mobile push of the bubble.
		$sendingConfig = (new SendingConfig())
			->disallowSendPush()
			->enableSkipCounterIncrements()
		;

		$messageId = $this->postPlaceholderMessage($chat, $message, $sendingConfig);
		if (!$messageId)
		{
			return false;
		}

		if ($reasoningPlan !== [])
		{
			// After the send, not at build time: an unsent plan in the log is a false trail.
			$this->logReasoningPlanBuilt($contextId, $chat->getChatId(), $reasoningPlan);
		}

		$persisted = false;
		try
		{
			$metadataSaved = $this->getMessageParamsRepository()->setMessageParams(
				$messageId,
				$chat->getChatId(),
				[
					...$additionalMessageParams,
					'messageType' => MessageType::PendingResponse->value,
					'isSystem' => false,
					SendContextualStatus::THINKING_STARTED_AT_KEY => $startedAt,
					SendContextualStatus::THINKING_HISTORY_KEY => $hasInitialLine ? [$initialStatusLine] : [],
					...($reasoningPlan !== [] && $hasInitialLine ? [
						SendContextualStatus::THINKING_PLAN_HISTORY_ITEMS_KEY => 1,
					] : []),
					SendContextualStatus::CONTEXT_ID_KEY => $contextId,
				],
			);

			$persisted = $metadataSaved
				&& $this->linkVersionedPlaceholder($chat->getChatId(), $contextId, $messageId, $chatLockHeld)
				&& $sessionRepo->setAgentMessageId($contextId, $messageId);
		}
		finally
		{
			if (!$persisted)
			{
				$this->deletePlaceholderMessage($messageId);
			}
		}

		return $persisted;
	}

	protected function deletePlaceholderMessage(int $messageId): void
	{
		ImBot::deleteMessage($messageId);
	}

	protected function linkVersionedPlaceholder(
		int $chatId, string $contextId, int $messageId, bool $chatLockHeld = false,
	): bool
	{
		$session = MartaSessionTable::getRowById($contextId);
		if (!$session)
		{
			return true;
		}
		$triggerId = (int)$session['MESSAGE_ID'];
		$service = $this->getAnswerVersionService();
		$inspection = $service->inspectCallback($chatId, $triggerId, $contextId);
		if ($inspection['kind'] === 'unversioned')
		{
			return true;
		}

		return $inspection['kind'] === 'current' && $service->recordOutput(
			$triggerId, $inspection['attempt']['id'], $contextId, $messageId, 'status', chatLockHeld: $chatLockHeld,
		);
	}

	protected function getAnswerVersionService(): AnswerVersionService
	{
		return ServiceLocator::getInstance()->get(AnswerVersionService::class);
	}

	protected function postPlaceholderMessage(Chat $chat, ImMessage $message, SendingConfig $sendingConfig): ?int
	{
		return $chat->sendMessage($message, $sendingConfig)->getMessageId() ?: null;
	}

	private function resolveCopilotRole(int $chatId, int $requestMessageId): ?string
	{
		try
		{
			if ($requestMessageId > 0)
			{
				$requestParams = $this->getMessageParamsRepository()->getMessageParams($requestMessageId);
				$requestRole = $requestParams[self::REQUEST_COPILOT_ROLE_KEY] ?? null;
				if (is_string($requestRole) && $requestRole !== '')
				{
					return $requestRole;
				}
			}

			$role = $this->roleManager->getMainRole($chatId);

			return is_string($role) && $role !== '' ? $role : null;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function logReasoningPlanBuilt(string $contextId, int $chatId, array $plan): void
	{
		$this->getTracedLogger()->info(sprintf(
			'Simple reasoning plan built. Context ID: %s, Chat ID: %s, Plan length: %s',
			$contextId,
			$chatId,
			count($plan[ReasoningPlanBuilder::STEPS_KEY] ?? []),
		));
	}

	private function resolveFirstPlanLine(array $plan): ?string
	{
		$firstStep = $plan[ReasoningPlanBuilder::STEPS_KEY][0] ?? null;
		if (!is_array($firstStep))
		{
			return null;
		}

		return $this->getReasoningPlanBuilder()->resolveStepText($firstStep) ?: null;
	}

	private function getReasoningPlanBuilder(): ReasoningPlanBuilder
	{
		return ServiceLocator::getInstance()->get(ReasoningPlanBuilder::class);
	}

	private function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	private function getSessionRepository(): SessionRepository
	{
		return ServiceLocator::getInstance()->get(SessionRepository::class);
	}

	private function getMessageParamsRepository(): MessageParamsRepository
	{
		return ServiceLocator::getInstance()->get(MessageParamsRepository::class);
	}
}
