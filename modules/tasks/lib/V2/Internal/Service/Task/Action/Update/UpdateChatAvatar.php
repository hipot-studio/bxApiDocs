<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Action\Update;

use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Integration\Im\Chat;
use Bitrix\Tasks\V2\Internal\Integration\Im\ChatAvatar;
use Bitrix\Tasks\V2\Internal\LoggerInterface;
use Bitrix\Tasks\V2\Internal\Model\TaskChatTable;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\TaskStatusMapper;
use Bitrix\Tasks\V2\Internal\Service\Task\TaskChatAvatarLock;
use Bitrix\Tasks\V2\Internal\Service\Task\TaskChatAvatarRetrySchedulerInterface;
use Bitrix\Tasks\Internals\TaskTable;
use Throwable;

class UpdateChatAvatar
{
	private const FAILURE_MARKER = 'TASKS_CHAT_AVATAR_UPDATE_FAILED';
	private const SCHEDULE_FAILURE_MARKER = 'TASKS_CHAT_AVATAR_RETRY_SCHEDULE_FAILED';

	public function __construct(
		private readonly ?Chat $chat = null,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?TaskChatAvatarRetrySchedulerInterface $retryScheduler = null,
		private readonly ?TaskChatAvatarLock $taskLock = null,
		private readonly ?ChatAvatar $chatAvatar = null,
	)
	{
	}

	public function __invoke(Task $taskBefore, Task $taskAfter): void
	{
		$changes = $taskAfter->diff($taskBefore);

		if (!array_key_exists('deadlineTs', $changes) && !array_key_exists('status', $changes))
		{
			return;
		}
		if (!$this->isFeatureEnabled())
		{
			return;
		}

		$taskId = $taskAfter->id;
		if ($taskId === null || $taskId <= 0)
		{
			return;
		}
		$currentTask = null;
		$result = null;
		$errors = [];
		try
		{
			$acquired = $this->getTaskLock()->run(
				$taskId,
				5,
				function (bool $taskExists) use ($taskAfter, &$currentTask, &$result): void {
					if (!$taskExists || !$this->isFeatureEnabled())
					{
						return;
					}
					$currentTask = $this->getCurrentAvatarTask($taskAfter);
					if ($currentTask === null)
					{
						return;
					}
					$chatAvatarType = $this->getChatAvatar()->getTypeByTask($currentTask);
					$result = ($this->chat ?? new Chat())->updateChatAvatar($currentTask, $chatAvatarType);
				},
			);
			if (!$acquired)
			{
				$errors[] = ['code' => 'LOCK_UNAVAILABLE', 'message' => 'Task chat avatar lock is unavailable'];
			}
		}
		catch (Throwable $exception)
		{
			$errors[] = ['code' => $exception->getCode(), 'message' => $exception->getMessage()];
		}
		if (!$this->isFeatureEnabled() || ($result === null && !$errors))
		{
			return;
		}
		if (!$errors && $result?->isSuccess())
		{
			return;
		}

		foreach ($result?->getErrors() ?? [] as $error)
		{
			$errors[] = [
				'code' => $error->getCode(),
				'message' => $error->getMessage(),
			];
		}
		$chatId = $currentTask !== null ? $currentTask->chatId : $taskAfter->chatId;

		try
		{
			($this->logger ?? Container::getInstance()->getLogger())->logWarning(
				[
					'taskId' => $taskId,
					'chatId' => $chatId,
					'errors' => $errors,
				],
				self::FAILURE_MARKER,
			);
		}
		catch (Throwable)
		{
			// Avatar diagnostics must not change the task save result.
		}

		if ($chatId === null || $chatId <= 0)
		{
			return;
		}

		try
		{
			$scheduled = $this->getRetryScheduler()->scheduleRetry($taskId, $chatId);
			if (!$scheduled)
			{
				$this->logSchedulingFailure($taskId, $chatId, $errors, 'Agent registration failed');
			}
		}
		catch (Throwable $exception)
		{
			$this->logSchedulingFailure($taskId, $chatId, $errors, $exception->getMessage());
		}
	}

	protected function getTaskLock(): TaskChatAvatarLock
	{
		return $this->taskLock ?? new TaskChatAvatarLock();
	}

	protected function getRetryScheduler(): TaskChatAvatarRetrySchedulerInterface
	{
		return $this->retryScheduler ?? Container::getInstance()->get(TaskChatAvatarRetrySchedulerInterface::class);
	}

	protected function getChatAvatar(): ChatAvatar
	{
		return $this->chatAvatar ?? new ChatAvatar();
	}

	private function isFeatureEnabled(): bool
	{
		try
		{
			return $this->getChatAvatar()->isEnabled();
		}
		catch (Throwable)
		{
			return false;
		}
	}

	protected function getCurrentAvatarTask(Task $taskAfter): ?Task
	{
		$taskId = $taskAfter->id;
		$taskData = TaskTable::getRow([
			'select' => ['STATUS', 'DEADLINE'],
			'filter' => ['=ID' => $taskId],
		]);
		if ($taskData === false || $taskData === null)
		{
			return null;
		}
		$chat = TaskChatTable::getRow([
			'select' => ['CHAT_ID'],
			'filter' => ['=TASK_ID' => $taskId],
		]);

		return new Task(
			id: $taskId,
			chatId: $chat ? (int)$chat['CHAT_ID'] : null,
			deadlineTs: $taskData['DEADLINE']?->getTimestamp(),
			status: (new TaskStatusMapper())->mapToEnum((int)$taskData['STATUS']),
		);
	}

	private function logSchedulingFailure(int $taskId, int $chatId, array $errors, string $reason): void
	{
		try
		{
			($this->logger ?? Container::getInstance()->getLogger())->logWarning(
				[
					'taskId' => $taskId,
					'chatId' => $chatId,
					'errors' => $errors,
					'reason' => $reason,
				],
				self::SCHEDULE_FAILURE_MARKER,
			);
		}
		catch (Throwable)
		{
			// Avatar diagnostics must not change the task save result.
		}
	}
}
