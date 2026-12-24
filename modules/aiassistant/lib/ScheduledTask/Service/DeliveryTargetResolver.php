<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\AiAssistant\ScheduledTask\Dto\DeliveryTarget;
use Bitrix\AiAssistant\ScheduledTask\Enum\DeliveryMode;
use Bitrix\AiAssistant\ScheduledTask\Exception\PermanentExecutionException;
use Bitrix\AiAssistant\ScheduledTask\Exception\RecoverableExecutionException;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRepository;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Permission\Action;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;

/**
 * Resolves the target chat of a scheduled run right before execution.
 * Access to a chat-bound target is re-checked on every run: stored task state
 * must never grant more than the owner's current rights.
 */
class DeliveryTargetResolver
{
	public const ERROR_DELIVERY_TARGET_INVALID = 'DELIVERY_TARGET_INVALID';
	public const ERROR_DELIVERY_TARGET_CHANGED = 'DELIVERY_TARGET_CHANGED';
	public const ERROR_DELIVERY_CHAT_ACCESS_DENIED = 'DELIVERY_CHAT_ACCESS_DENIED';
	public const ERROR_DELIVERY_CHAT_CREATION_FAILED = 'DELIVERY_CHAT_CREATION_FAILED';

	private const TASK_LOCK_PREFIX = 'aia_sched_chat_';
	private const TASK_LOCK_TIMEOUT_SECONDS = 5;

	public function __construct(
		private readonly ?ScheduledTaskChatFactory $chatFactory = null,
		private readonly ?ScheduledTaskRepository $taskRepository = null,
	)
	{
	}

	public function resolve(array $task): DeliveryTarget
	{
		$mode = DeliveryMode::from(
			(string)($task['DELIVERY_MODE'] ?? ''),
		);
		$userId = (int)($task['USER_ID'] ?? 0);

		switch ($mode)
		{
			case DeliveryMode::Origin:
			case DeliveryMode::Custom:
				$chatId = (int)($task['DELIVERY_CHAT_ID'] ?? 0);
				if ($chatId <= 0)
				{
					throw new PermanentExecutionException(self::ERROR_DELIVERY_TARGET_INVALID, true);
				}

				if (!$this->hasChatAccess($chatId, $userId))
				{
					throw new PermanentExecutionException(self::ERROR_DELIVERY_CHAT_ACCESS_DENIED, true);
				}

				$botId = $this->getDedicatedChatBotId();

				return new DeliveryTarget($chatId, $botId > 0 ? $botId : null);

			case DeliveryMode::New:
				return new DeliveryTarget(
					$this->resolveDedicatedChat($task, $userId),
					$this->getDedicatedChatBotId(),
				);
		}

		throw new PermanentExecutionException(self::ERROR_DELIVERY_TARGET_INVALID, true);
	}

	/**
	 * The dedicated chat is materialized on the first run and reused afterwards. A chat that
	 * the owner deleted or left is recreated: the task keeps working instead of dying on
	 * routine chat list cleanup.
	 */
	private function resolveDedicatedChat(array $task, int $userId): int
	{
		if ($userId < 1)
		{
			throw new PermanentExecutionException(self::ERROR_DELIVERY_TARGET_INVALID, true);
		}

		$storedChatId = (int)($task['DELIVERY_CHAT_ID'] ?? 0);
		if ($this->isChatUsable($storedChatId, $userId))
		{
			return $storedChatId;
		}

		$taskId = (int)($task['ID'] ?? 0);
		if ($taskId < 1)
		{
			throw new PermanentExecutionException(self::ERROR_DELIVERY_TARGET_INVALID, true);
		}

		$lockName = self::TASK_LOCK_PREFIX . $taskId;
		if (!$this->lockTask($lockName))
		{
			throw new RecoverableExecutionException(self::ERROR_DELIVERY_CHAT_CREATION_FAILED);
		}

		try
		{
			$currentTask = $this->readTask($taskId);
			if (
				($currentTask['DELIVERY_MODE'] ?? null) !== DeliveryMode::New->value
				|| (int)($currentTask['VERSION'] ?? 0) !== (int)($task['VERSION'] ?? 0)
			)
			{
				throw new RecoverableExecutionException(self::ERROR_DELIVERY_TARGET_CHANGED);
			}

			// A concurrent run of the same task may have created the chat while we waited.
			$concurrentChatId = (int)($currentTask['DELIVERY_CHAT_ID'] ?? 0);
			if ($concurrentChatId !== $storedChatId && $this->isChatUsable($concurrentChatId, $userId))
			{
				return $concurrentChatId;
			}

			$chatId = $this->createDedicatedChat($userId, (string)($task['TITLE'] ?? ''));
			if (!$this->rememberDedicatedChat($taskId, (int)($task['VERSION'] ?? 0), $chatId))
			{
				try
				{
					$this->deleteDedicatedChat($chatId);
				}
				catch (\Throwable)
				{
				}

				throw new RecoverableExecutionException(self::ERROR_DELIVERY_TARGET_CHANGED);
			}

			return $chatId;
		}
		catch (RecoverableExecutionException $exception)
		{
			throw $exception;
		}
		catch (\Throwable $exception)
		{
			throw new RecoverableExecutionException(
				self::ERROR_DELIVERY_CHAT_CREATION_FAILED,
				0,
				$exception,
			);
		}
		finally
		{
			$this->unlockTask($lockName);
		}
	}

	private function isChatUsable(int $chatId, int $userId): bool
	{
		return $chatId > 0 && $this->isChatAlive($chatId) && $this->hasChatAccess($chatId, $userId);
	}

	protected function hasChatAccess(int $chatId, int $userId): bool
	{
		if (!Loader::includeModule('im'))
		{
			return false;
		}

		$chat = $this->getChat($chatId)->withContextUser($userId);

		return $chat->checkAccess()->isSuccess() && $chat->canDo(Action::Send);
	}

	protected function getChat(int $chatId): Chat
	{
		return Chat::getInstance($chatId);
	}

	protected function isChatAlive(int $chatId): bool
	{
		if (!Loader::includeModule('im'))
		{
			return false;
		}

		return Chat::getInstance($chatId)->getChatId() !== null;
	}

	protected function lockTask(string $lockName): bool
	{
		return Application::getConnection()->lock($lockName, self::TASK_LOCK_TIMEOUT_SECONDS);
	}

	protected function unlockTask(string $lockName): void
	{
		Application::getConnection()->unlock($lockName);
	}

	protected function readTask(int $taskId): ?array
	{
		return $this->getTaskRepository()->findById($taskId);
	}

	protected function createDedicatedChat(int $userId, string $title): int
	{
		return $this->getChatFactory()->create($userId, $title);
	}

	protected function deleteDedicatedChat(int $chatId): void
	{
		$this->getChatFactory()->delete($chatId);
	}

	protected function rememberDedicatedChat(int $taskId, int $expectedVersion, int $chatId): bool
	{
		return $this->getTaskRepository()->updateDeliveryChat($taskId, $expectedVersion, $chatId);
	}

	protected function getDedicatedChatBotId(): int
	{
		return $this->getChatFactory()->getChatBotId();
	}

	private function getChatFactory(): ScheduledTaskChatFactory
	{
		return $this->chatFactory ?? new ScheduledTaskChatFactory();
	}

	private function getTaskRepository(): ScheduledTaskRepository
	{
		return $this->taskRepository ?? new ScheduledTaskRepository();
	}
}
