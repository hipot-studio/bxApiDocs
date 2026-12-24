<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Message\DefaultMessage;
use Bitrix\AiAssistant\Core\Repository\ChatRouterModeRepository;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Trigger\Action\BaseAction;
use Bitrix\AiAssistant\Trigger\Dto\ChatContextDto;
use Bitrix\AiAssistant\Trigger\Repository\ChatMapRepository;
use Bitrix\AiAssistant\Trigger\Service\Dto\ChatResolutionResult;
use Bitrix\AiAssistant\Trigger\Service\Exception\ChatResolutionLockException;
use Bitrix\AiAssistant\Trigger\Service\Exception\ExistingMessageSendFailedException;
use Bitrix\AiAssistant\Trigger\Service\Exception\InitialMessageSendFailedException;
use Bitrix\AiAssistant\Trigger\Service\Exception\InvalidRequestException;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

class ChatResolutionService
{
	private const LOCK_TIMEOUT_SECONDS = 5;
	private const MARK_REFUSED_REASON = 'router mode storage refused the write';

	/**
	 * The last three dependencies are resolved lazily when they are not given: an action whose
	 * chats are not agent-routed, and a portal with the rollout switch off, must not pay for them.
	 */
	public function __construct(
		private readonly ChatMapRepository $mapRepo,
		private readonly ChatExistenceChecker $chatExistenceChecker,
		private readonly ChatFactory $chatFactory,
		private readonly MessageSender $messageSender,
		private readonly ?ChatRouterModeRepository $routerModeRepository = null,
		private readonly ?Feature $feature = null,
		private readonly ?TracedLogger $logger = null,
	) {}

	public function resolve(
		int $triggerId,
		int $userId,
		?string $entityId,
		ChatContextDto $context,
		BaseAction $action,
		bool $isEntityBound,
		bool $postInitialMessage = true,
	): ChatResolutionResult
	{
		if ($isEntityBound && ($entityId === null))
		{
			throw new \LogicException('entityId must not be null when isEntityBound is true');
		}

		$context = $this->applyActionTitle($action, $entityId, $context);

		if (!$isEntityBound)
		{
			return $this->createChat($userId, $entityId, $context, $action, $postInitialMessage);
		}

		$lockName = $this->buildLockName($userId, $triggerId, $entityId);
		$dbConnection = $this->getConnection();
		if (!$dbConnection->lock($lockName, self::LOCK_TIMEOUT_SECONDS))
		{
			throw new ChatResolutionLockException(
				"Failed to acquire chat resolution lock for user={$userId} trigger={$triggerId} entity={$entityId}"
			);
		}

		try
		{
			$existing = $this->mapRepo->findChatId($userId, $triggerId, $entityId);
			if (($existing !== null) && $this->chatExistenceChecker->isAlive($existing))
			{
				$this->markChatAsAgentRouted($existing, $userId, $action);

				return new ChatResolutionResult($existing, isNew: false);
			}

			return $this->createAndMap($triggerId, $userId, $entityId, $context, $action, $postInitialMessage);
		}
		finally
		{
			$dbConnection->unlock($lockName);
		}
	}

	/**
	 * Non-entity-bound resolution without a trigger id: always creates a fresh
	 * copilot chat and posts the action's initial message. Used by the welcome
	 * branch (first-msg family), where runAction() has no trigger id and chat
	 * uniqueness is guaranteed by trigger progress, not by chat mapping.
	 */
	public function resolveWithoutEntity(
		int $userId,
		ChatContextDto $context,
		BaseAction $action,
		bool $postInitialMessage = true,
	): ChatResolutionResult
	{
		$context = $this->applyActionTitle($action, null, $context);

		return $this->createChat($userId, null, $context, $action, $postInitialMessage);
	}

	/**
	 * Publishes the action's follow-up message into the chat already mapped for
	 * the user, trigger and entity. Creates nothing: a missing, dead or no longer
	 * joined chat is an addressability error of the request, not a reason to make
	 * a new one, and the map row is left as it is.
	 *
	 * context.existingMessage only selects this mode; its value is never
	 * published. The text and the buttons come from the action alone, so a
	 * client payload can never enter the history of a chat other people may
	 * join later.
	 */
	public function postToExistingChat(
		int $triggerId,
		int $userId,
		?string $entityId,
		ChatContextDto $context,
		BaseAction $action,
		bool $isEntityBound,
	): ChatResolutionResult
	{
		if (!$isEntityBound || $entityId === null)
		{
			throw new InvalidRequestException(
				'existing_chat_unavailable',
				'This trigger requires an entity-bound chat',
			);
		}

		$chatId = $this->mapRepo->findChatId($userId, $triggerId, $entityId);
		if ($chatId === null || !$this->chatExistenceChecker->isAlive($chatId))
		{
			throw new InvalidRequestException(
				'existing_chat_unavailable',
				'The trigger chat is unavailable',
			);
		}

		if (!$this->chatExistenceChecker->isMember($chatId, $userId))
		{
			throw new InvalidRequestException(
				'existing_chat_unavailable',
				'The user is not a member of the trigger chat',
			);
		}

		// An unavailable bot is a delivery failure, not an unsupported message:
		// the send would either do nothing or fail late, so the bot is checked
		// before the payload is even read.
		$copilotBotId = $this->resolveCopilotBotId();
		if ($copilotBotId <= 0)
		{
			throw new ExistingMessageSendFailedException('Copilot bot is unavailable');
		}

		$text = $action->getExistingChatMessage($entityId);
		$buttons = $action->getExistingChatButtons($userId, $entityId, $chatId);
		if ($text === '' && $buttons === [])
		{
			throw new InvalidRequestException(
				'existing_message_not_supported',
				'The trigger action does not provide a message for an existing chat',
			);
		}

		try
		{
			$sent = $this->sendBotMessage($chatId, $text, $buttons, notify: false, allowDialogTitle: false);
		}
		catch (\Throwable $throwable)
		{
			throw new ExistingMessageSendFailedException(
				'Failed to send message to the existing trigger chat',
				$throwable,
			);
		}

		if (!$sent)
		{
			throw new ExistingMessageSendFailedException('Failed to send message to the existing trigger chat');
		}

		$this->markChatAsAgentRouted($chatId, $userId, $action);

		return new ChatResolutionResult($chatId, isNew: false);
	}

	private function applyActionTitle(BaseAction $action, ?string $entityId, ChatContextDto $context): ChatContextDto
	{
		$title = $action->getSuggestedTitle($entityId) ?? $context->suggestedTitle;
		if ($title === $context->suggestedTitle)
		{
			return $context;
		}

		return new ChatContextDto(
			entityId: $context->entityId,
			contextData: $context->contextData,
			suggestedTitle: $title,
			initialMessage: $context->initialMessage,
		);
	}

	private function buildLockName(int $userId, int $triggerId, string $entityId): string
	{
		return 'aia_trig_chat_' . md5("{$userId}|{$triggerId}|{$entityId}");
	}

	private function getConnection(): Connection
	{
		return Application::getConnection();
	}

	private function createAndMap(
		int $triggerId,
		int $userId,
		string $entityId,
		ChatContextDto $context,
		BaseAction $action,
		bool $postInitialMessage = true,
	): ChatResolutionResult
	{
		$result = $this->createChat($userId, $entityId, $context, $action, $postInitialMessage);
		if ($result->initialMessageSent !== false)
		{
			$this->mapRepo->upsert($userId, $triggerId, $entityId, $result->chatId);
		}

		return $result;
	}

	/**
	 * Pins the agent routing mode to a chat of an action that declares its chats agent-routed.
	 * Best effort by design: a failed mark leaves the chat with the previous routing, while a
	 * thrown one would leave the user without a chat at all.
	 *
	 * The switch is asked first, so a portal with the rollout off pays neither a read nor a write.
	 * The decision comes from the action resolved by the server alone - no client data takes part.
	 *
	 * The journal line names its fields as placeholders: the file logger renders context values
	 * into the message and drops whatever the message does not mention. The line that states the
	 * mark is written only after the repository confirms the chat is left in the agent mode.
	 */
	private function markChatAsAgentRouted(int $chatId, int $userId, BaseAction $action): void
	{
		if ($chatId <= 0)
		{
			return;
		}

		if (!$this->getFeature()->isSitesAiForceAgentModeEnabled())
		{
			return;
		}

		if (!$action->isAgentRoutedChat())
		{
			return;
		}

		try
		{
			$isMarked = $this->getRouterModeRepository()->setOrchestratedMode($chatId);
		}
		catch (\Throwable $throwable)
		{
			$this->logMarkFailureBestEffort($chatId, $userId, $throwable->getMessage());

			return;
		}

		if (!$isMarked)
		{
			$this->logMarkFailureBestEffort($chatId, $userId, self::MARK_REFUSED_REASON);

			return;
		}

		$this->getLogger()->info(
			'agent-routed chat marked: chat {chatId}, user {userId}, trigger {triggerCode}, flag {flag}',
			[
				'chatId' => $chatId,
				'userId' => $userId,
				'triggerCode' => $action::getCode(),
				'flag' => 'Y',
			],
		);
	}

	private function logMarkFailureBestEffort(int $chatId, int $userId, string $reason): void
	{
		try
		{
			$this->getLogger()->error(
				'agent-routed chat mark failed: chat {chatId}, user {userId}, error {error}',
				[
					'chatId' => $chatId,
					'userId' => $userId,
					'error' => $reason,
				],
			);
		}
		catch (\Throwable)
		{
			// An unavailable logger must not break chat resolution either.
		}
	}

	private function getFeature(): Feature
	{
		return $this->feature ?? Feature::getInstance();
	}

	private function getRouterModeRepository(): ChatRouterModeRepository
	{
		return $this->routerModeRepository
			?? ServiceLocator::getInstance()->get(ChatRouterModeRepository::class)
		;
	}

	private function getLogger(): TracedLogger
	{
		return $this->logger ?? ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	/**
	 * Creates a chat and posts the action's initial message into it. Transport
	 * preconditions are validated before the chat is created: when the initial
	 * text cannot be delivered, failing early avoids leaving orphan empty chats
	 * (the web chat and its mobile twin) on the portal.
	 *
	 * Every path that creates a chat comes here, so the mark of the agent routing
	 * mode is asked for here too - and only for a chat that survives the delivery.
	 */
	private function createChat(
		int $userId,
		?string $entityId,
		ChatContextDto $context,
		BaseAction $action,
		bool $postInitialMessage,
	): ChatResolutionResult
	{
		if ($postInitialMessage)
		{
			$this->ensureInitialMessageDeliverable($userId, $entityId, $action, $context);
		}

		$chatId = $this->chatFactory->create($userId, $context);
		try
		{
			$initialMessageSent = $postInitialMessage
				? $this->postInitialMessage($chatId, $userId, $entityId, $action, $context)
				: null
			;
		}
		catch (\Throwable $throwable)
		{
			$this->deleteChatBestEffort($chatId);

			throw new InitialMessageSendFailedException(
				'Failed to send initial trigger message',
				$chatId,
				$throwable,
			);
		}

		if ($initialMessageSent === false)
		{
			$this->deleteChatBestEffort($chatId);
		}
		else
		{
			$this->markChatAsAgentRouted($chatId, $userId, $action);
		}

		return new ChatResolutionResult($chatId, isNew: true, initialMessageSent: $initialMessageSent);
	}

	/**
	 * Best-effort rollback for callers that created a chat through this service
	 * but failed to persist their own state afterwards.
	 */
	public function rollbackCreatedChat(int $chatId): void
	{
		$this->deleteChatBestEffort($chatId);
	}

	private function deleteChatBestEffort(int $chatId): void
	{
		try
		{
			$this->chatFactory->delete($chatId);
		}
		catch (\Throwable)
		{
			// Cleanup must not hide the original delivery failure.
		}
	}

	/**
	 * Buttons are intentionally not evaluated here: they require the created
	 * chat id, so a buttons-only payload is still resolved after creation.
	 */
	private function ensureInitialMessageDeliverable(
		int $userId,
		?string $entityId,
		BaseAction $action,
		ChatContextDto $context,
	): void
	{
		if ($this->resolveInitialText($entityId, $action, $context) === '')
		{
			return;
		}

		if ($this->resolveCopilotBotId() <= 0)
		{
			throw new \RuntimeException(
				"Copilot bot is unavailable, initial message for user={$userId} cannot be delivered"
			);
		}
	}

	/**
	 * Returns true when the message was sent or there was legitimately nothing
	 * to send; false when the transport failed (sendMessage() returned no id).
	 */
	private function postInitialMessage(
		int $chatId,
		int $userId,
		?string $entityId,
		BaseAction $action,
		ChatContextDto $context,
	): bool
	{
		$text = $this->resolveInitialText($entityId, $action, $context);
		$buttons = $action->getInitialButtons($userId, $entityId, $chatId);

		return $this->sendBotMessage($chatId, $text, $buttons, $action->shouldNotifyInitialMessage());
	}

	/**
	 * Returns true when the message was sent or there was legitimately nothing
	 * to send; false when the transport failed (sendMessage() returned no id).
	 * Exceptions of the sender are not caught here.
	 */
	private function sendBotMessage(
		int $chatId,
		string $text,
		array $buttons,
		bool $notify,
		bool $allowDialogTitle = true,
	): bool
	{
		if ($text === '' && $buttons === [])
		{
			return true;
		}

		$copilotBotId = $this->resolveCopilotBotId();
		if ($copilotBotId <= 0)
		{
			return false;
		}

		$message = new DefaultMessage($text);
		$message->setNotify($notify);
		$message->setDialogTitleAllowed($allowDialogTitle);
		foreach ($buttons as $button)
		{
			$message->addButton(
				title: $button->title,
				text: $button->text,
				link: $button->link,
				command: $button->command,
				commandData: $button->commandData,
				buttonStyle: $button->style,
				keepActive: $button->keepActive,
			);
		}

		return $this->messageSender->sendMessage($chatId, $message, $copilotBotId) > 0;
	}

	private function resolveInitialText(?string $entityId, BaseAction $action, ChatContextDto $context): string
	{
		$text = $action->getMessage($entityId);
		if ($text === '')
		{
			$text = $context->initialMessage ?? '';
		}

		return $text;
	}

	protected function resolveCopilotBotId(): int
	{
		if (!Loader::includeModule('imbot'))
		{
			return 0;
		}

		return (int)CopilotChatBot::getBotId();
	}
}
