<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\ScheduledTask\Dto\ScheduleSpec;
use Bitrix\AiAssistant\ScheduledTask\Enum\DeliveryMode;
use Bitrix\AiAssistant\ScheduledTask\Enum\ScheduleType;
use Bitrix\AiAssistant\ScheduledTask\Enum\TaskStatus;
use Bitrix\AiAssistant\ScheduledTask\Exception\InvalidScheduledTaskTransitionException;
use Bitrix\AiAssistant\ScheduledTask\Exception\ScheduledTaskConflictException;
use Bitrix\AiAssistant\ScheduledTask\Exception\ScheduledTaskLimitExceededException;
use Bitrix\AiAssistant\ScheduledTask\Exception\ScheduledTaskNotFoundException;
use Bitrix\AiAssistant\ScheduledTask\Exception\ScheduledTaskSubscriptionRequiredException;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRepository;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

final class ScheduledTaskManagementService
{
	private const MODULE_ID = 'aiassistant';

	// Per-portal override; raise for portals that legitimately keep more tasks in flight at once.
	public const MAX_UNFINISHED_TASKS_OPTION = 'scheduled_tasks_max_unfinished';
	public const DEFAULT_MAX_UNFINISHED_TASKS = 5;
	private const CREATE_LOCK_TIMEOUT_SECONDS = 5;

	private ScheduledTaskRepository $repository;
	private ScheduledTaskService $taskService;
	private ScheduleCalculator $calculator;
	private Connection $connection;
	private MarketplaceSubscriptionGuard $subscriptionGuard;
	private Feature $feature;

	public function __construct(
		?ScheduledTaskRepository $repository = null,
		?ScheduledTaskService $taskService = null,
		?ScheduleCalculator $calculator = null,
		?Connection $connection = null,
		?MarketplaceSubscriptionGuard $subscriptionGuard = null,
		?Feature $feature = null,
	)
	{
		$this->repository = $repository ?? new ScheduledTaskRepository();
		$this->taskService = $taskService ?? new ScheduledTaskService($this->repository);
		$this->calculator = $calculator ?? new ScheduleCalculator();
		$this->connection = $connection ?? Application::getConnection();
		$this->subscriptionGuard = $subscriptionGuard ?? new MarketplaceSubscriptionGuard();
		$this->feature = $feature ?? Feature::getInstance();
	}

	public static function getMaxUnfinishedTasks(): int
	{
		$limit = (int)Option::get(
			self::MODULE_ID,
			self::MAX_UNFINISHED_TASKS_OPTION,
			(string)self::DEFAULT_MAX_UNFINISHED_TASKS,
		);

		return $limit > 0 ? $limit : self::DEFAULT_MAX_UNFINISHED_TASKS;
	}

	public function get(int $userId, int $taskId): ?array
	{
		return $this->repository->findByIdForUser($taskId, $userId);
	}

	public function list(int $userId, int $limit = 100, int $offset = 0): array
	{
		return $this->repository->findForUser($userId, $limit, $offset);
	}

	public function create(
		int $userId,
		string $title,
		string $prompt,
		ScheduleSpec $schedule,
		?DeliveryMode $deliveryMode = null,
		?int $deliveryChatId = null,
	): array
	{
		if ($userId < 1)
		{
			throw new \InvalidArgumentException('User ID must be positive');
		}

		$this->requireFeatureEnabled();
		$this->requireActiveSubscription();

		$lockName = "aiassistant_scheduled_task_create_{$userId}";
		if (!$this->connection->lock($lockName, self::CREATE_LOCK_TIMEOUT_SECONDS))
		{
			throw new ScheduledTaskConflictException('Scheduled task creation is already in progress');
		}

		try
		{
			if ($this->repository->countUnfinishedForUser($userId) >= self::getMaxUnfinishedTasks())
			{
				throw new ScheduledTaskLimitExceededException('Scheduled task limit exceeded');
			}

			$result = $this->taskService->create(
				$userId,
				$title,
				$prompt,
				$schedule,
				deliveryMode: $deliveryMode,
				deliveryChatId: $deliveryChatId,
			);
			if (!$result->isSuccess())
			{
				throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
			}

			$task = $this->repository->findByIdForUser((int)$result->getId(), $userId);
			if ($task === null)
			{
				throw new \LogicException('Created scheduled task is unavailable');
			}

			return $task;
		}
		finally
		{
			$this->connection->unlock($lockName);
		}
	}

	public function update(
		int $userId,
		int $taskId,
		int $expectedVersion,
		string $title,
		string $prompt,
		ScheduleSpec $schedule,
		?DeliveryMode $deliveryMode = null,
		?int $deliveryChatId = null,
	): array
	{
		$this->requireFeatureEnabled();
		$this->requireActiveSubscription();

		$allowedStatuses = [TaskStatus::Active, TaskStatus::Paused, TaskStatus::Failed];
		$task = $this->requireTaskForMutation(
			$userId,
			$taskId,
			$expectedVersion,
			$allowedStatuses,
			'updated',
		);
		$updated = $this->taskService->updateForUser(
			$userId,
			$taskId,
			$expectedVersion,
			$title,
			$prompt,
			$schedule,
			deliveryMode: $deliveryMode,
			deliveryChatId: $deliveryChatId,
		);
		if (!$updated)
		{
			$this->throwMutationFailure(
				$userId,
				$taskId,
				$expectedVersion,
				$allowedStatuses,
				'updated',
			);
		}

		$updatedTask = $this->repository->findByIdForUser($taskId, $userId);
		if ($updatedTask === null)
		{
			throw new \LogicException('Updated scheduled task is unavailable');
		}

		return $updatedTask;
	}

	public function pause(int $userId, int $taskId, int $expectedVersion): array
	{
		$updated = $this->repository->updateForUserIfVersionAndStatus(
			$taskId,
			$userId,
			$expectedVersion,
			[TaskStatus::Active],
			[
				'STATUS' => TaskStatus::Paused->value,
				'VERSION' => $expectedVersion + 1,
				'UPDATED_AT' => new DateTime(),
			],
		);
		if (!$updated)
		{
			$this->throwMutationFailure(
				$userId,
				$taskId,
				$expectedVersion,
				[TaskStatus::Active],
				'paused',
			);
		}

		$task = $this->repository->findByIdForUser($taskId, $userId);
		if ($task === null)
		{
			throw new \LogicException('Paused scheduled task is unavailable');
		}

		return $task;
	}

	public function resume(int $userId, int $taskId, int $expectedVersion): array
	{
		$this->requireFeatureEnabled();
		$this->requireActiveSubscription();

		$allowedStatuses = [TaskStatus::Paused, TaskStatus::Failed];
		$task = $this->requireTaskForMutation(
			$userId,
			$taskId,
			$expectedVersion,
			$allowedStatuses,
			'resumed',
		);
		$nextExecution = $this->calculator->calculateNext(
			$this->buildScheduleSpec($task),
			new DateTime(),
		);
		if ($nextExecution === null)
		{
			throw new InvalidScheduledTaskTransitionException(
				'Scheduled task has no future execution and cannot be resumed',
			);
		}

		$updated = $this->repository->updateForUserIfVersionAndStatus(
			$taskId,
			$userId,
			$expectedVersion,
			$allowedStatuses,
			[
				'STATUS' => TaskStatus::Active->value,
				'NEXT_EXEC_AT' => $nextExecution,
				'VERSION' => $expectedVersion + 1,
				'UPDATED_AT' => new DateTime(),
			],
		);
		if (!$updated)
		{
			$this->throwMutationFailure(
				$userId,
				$taskId,
				$expectedVersion,
				$allowedStatuses,
				'resumed',
			);
		}

		$resumedTask = $this->repository->findByIdForUser($taskId, $userId);
		if ($resumedTask === null)
		{
			throw new \LogicException('Resumed scheduled task is unavailable');
		}

		return $resumedTask;
	}

	public function delete(int $userId, int $taskId, int $expectedVersion): bool
	{
		$allowedStatuses = [
			TaskStatus::Active,
			TaskStatus::Running,
			TaskStatus::Paused,
			TaskStatus::Completed,
			TaskStatus::Failed,
		];
		$updated = $this->repository->updateForUserIfVersionAndStatus(
			$taskId,
			$userId,
			$expectedVersion,
			$allowedStatuses,
			[
				'STATUS' => TaskStatus::Cancelled->value,
				'NEXT_EXEC_AT' => null,
				'VERSION' => $expectedVersion + 1,
				'UPDATED_AT' => new DateTime(),
			],
		);
		if (!$updated)
		{
			$this->throwMutationFailure(
				$userId,
				$taskId,
				$expectedVersion,
				$allowedStatuses,
				'deleted',
			);
		}

		return true;
	}

	private function requireActiveSubscription(): void
	{
		if (!$this->subscriptionGuard->isSubscriptionActive())
		{
			throw new ScheduledTaskSubscriptionRequiredException('Marketplace subscription is required');
		}
	}

	private function requireFeatureEnabled(): void
	{
		if (!$this->feature->isScheduledTasksEnabled())
		{
			throw new InvalidScheduledTaskTransitionException('Scheduled tasks feature is disabled');
		}
	}

	/**
	 * @param TaskStatus[] $allowedStatuses
	 */
	private function throwMutationFailure(
		int $userId,
		int $taskId,
		int $expectedVersion,
		array $allowedStatuses,
		string $operation,
	): never
	{
		$task = $this->repository->findByIdForUser($taskId, $userId);
		if ($task === null)
		{
			throw new ScheduledTaskNotFoundException('Scheduled task not found');
		}

		if ((int)$task['VERSION'] !== $expectedVersion)
		{
			throw new ScheduledTaskConflictException('Scheduled task version conflict');
		}

		$status = TaskStatus::tryFrom((string)$task['STATUS']);
		if (!in_array($status, $allowedStatuses, true))
		{
			throw new InvalidScheduledTaskTransitionException(
				"Scheduled task cannot be {$operation} from its current status",
			);
		}

		throw new ScheduledTaskConflictException('Scheduled task changed concurrently');
	}

	/**
	 * @param TaskStatus[] $allowedStatuses
	 */
	private function requireTaskForMutation(
		int $userId,
		int $taskId,
		int $expectedVersion,
		array $allowedStatuses,
		string $operation,
	): array
	{
		$task = $this->repository->findByIdForUser($taskId, $userId);
		if ($task === null)
		{
			throw new ScheduledTaskNotFoundException('Scheduled task not found');
		}
		if ((int)$task['VERSION'] !== $expectedVersion)
		{
			throw new ScheduledTaskConflictException('Scheduled task version conflict');
		}

		$status = TaskStatus::tryFrom((string)$task['STATUS']);
		if (!in_array($status, $allowedStatuses, true))
		{
			throw new InvalidScheduledTaskTransitionException(
				"Scheduled task cannot be {$operation} from its current status",
			);
		}

		return $task;
	}

	private function buildScheduleSpec(array $task): ScheduleSpec
	{
		$data = Json::decode((string)$task['SCHEDULE_DATA']);
		if (!is_array($data))
		{
			throw new \InvalidArgumentException('Schedule data must be a JSON object');
		}

		return new ScheduleSpec(
			type: ScheduleType::from((string)$task['SCHEDULE_TYPE']),
			timezone: (string)$task['TIMEZONE'],
			localAt: isset($data['localAt']) ? (string)$data['localAt'] : null,
			time: isset($data['time']) ? (string)$data['time'] : null,
			weekdays: isset($data['weekdays']) && is_array($data['weekdays']) ? $data['weekdays'] : [],
			day: isset($data['day']) ? (int)$data['day'] : null,
		);
	}
}
