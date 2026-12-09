<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowState;

use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserTable;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Bizproc\Workflow\Task\TaskUserTable;
use Bitrix\Bizproc\Workflow\WorkflowUserCounters;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;

/**
 * Removes the running tasks of the workflows whose instance is gone: such a task can be neither opened nor done,
 * yet it stays in the lists of its users. The participant rows of the workflow are left as of a finished process.
 *
 * b_bp_task has no index to find such tasks by, so the table is walked by windows of its existing ids: each run
 * reads a bounded range of the primary key and removes a bounded number of tasks, and the position is kept
 * between the runs. A finished walk is not repeated until it is started over.
 */
final class OrphanTaskCleaner
{
	public const CURSOR_OPTION = 'orphan_task_cleaner_last_id';
	public const WINDOW_OPTION = 'orphan_task_cleaner_window';
	public const TASK_LIMIT = 50;
	private const MODULE_ID = 'bizproc';
	private const DEFAULT_WINDOW = 10000;
	private const WALK_DONE = -1;
	// a workflow in its first hit may write a task before its instance row
	private const GRACE_PERIOD = '-1 day';

	/**
	 * Cleans the next window of tasks and moves the position.
	 *
	 * @return bool whether the walk goes on
	 */
	public function cleanNextWindow(): bool
	{
		$afterId = (int)Option::get(self::MODULE_ID, self::CURSOR_OPTION, 0);
		if ($afterId === self::WALK_DONE)
		{
			return false;
		}

		$toId = $this->getWindowEnd($afterId);
		$nextId = $this->clean($afterId, $toId) ?? $toId;
		Option::set(self::MODULE_ID, self::CURSOR_OPTION, $nextId ?? self::WALK_DONE);

		return $nextId !== null;
	}

	public function startOver(): void
	{
		Option::delete(self::MODULE_ID, ['name' => self::CURSOR_OPTION]);
	}

	/**
	 * Removes the orphan tasks with ids in ($afterId, $toId], up to TASK_LIMIT of them.
	 *
	 * @param int|null $toId null - up to the last task
	 * @return int|null the id of the last task taken when the limit stopped the cleaning, null when the range is done
	 */
	public function clean(int $afterId, ?int $toId): ?int
	{
		$query = TaskTable::query()
			->setSelect(['ID', 'WORKFLOW_ID'])
			->where('ID', '>', $afterId)
			->where('STATUS', \CBPTaskStatus::Running)
			->where('MODIFIED', '<', $this->getGraceBorder())
			->whereNull('WORKFLOW_INSTANCE.ID')
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::TASK_LIMIT)
		;
		if ($toId !== null)
		{
			$query->where('ID', '<=', $toId);
		}
		$rows = $query->fetchAll();

		$taskIdsByWorkflow = [];
		foreach ($rows as $row)
		{
			$taskIdsByWorkflow[(string)$row['WORKFLOW_ID']][] = (int)$row['ID'];
		}

		foreach ($taskIdsByWorkflow as $workflowId => $taskIds)
		{
			$workflowId = (string)$workflowId;
			if (!WorkflowInstanceTable::exists($workflowId) && !$this->hasFreshRunningTask($workflowId))
			{
				$this->removeTasks($workflowId, $taskIds);
			}
		}

		return count($rows) === self::TASK_LIMIT ? (int)end($rows)['ID'] : null;
	}

	/**
	 * One transaction: once the tasks are gone, nothing would find the workflow to finish its participant rows.
	 * The counters of the waiting users are counted anew, as they may already have been counted without the tasks.
	 *
	 * @param list<int> $taskIds
	 */
	private function removeTasks(string $workflowId, array $taskIds): void
	{
		$waitingUserIds = array_column(
			TaskUserTable::query()
				->setSelect(['USER_ID'])
				->setDistinct()
				->whereIn('TASK_ID', $taskIds)
				->where('STATUS', \CBPTaskUserStatus::Waiting)
				->fetchAll(),
			'USER_ID',
		);

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			foreach ($taskIds as $taskId)
			{
				\CBPTaskService::delete($taskId);
			}
			WorkflowUserTable::syncOnTaskUpdated($workflowId);
			WorkflowUserTable::completeWorkflow($workflowId);

			foreach ($waitingUserIds as $userId)
			{
				$userId = (int)$userId;
				(new WorkflowUserCounters($userId))->setTask((int)(\CBPTaskService::getCounters($userId)['*'] ?? 0));
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	private function hasFreshRunningTask(string $workflowId): bool
	{
		return (bool)TaskTable::query()
			->setSelect(['ID'])
			->where('WORKFLOW_ID', $workflowId)
			->where('STATUS', \CBPTaskStatus::Running)
			->where('MODIFIED', '>=', $this->getGraceBorder())
			->setLimit(1)
			->fetch()
		;
	}

	/**
	 * @return int|null the id the window of existing tasks after $afterId ends at, null when fewer tasks remain
	 */
	private function getWindowEnd(int $afterId): ?int
	{
		$window = max((int)Option::get(self::MODULE_ID, self::WINDOW_OPTION, self::DEFAULT_WINDOW), 1);
		$row = TaskTable::query()
			->setSelect(['ID'])
			->where('ID', '>', $afterId)
			->setOrder(['ID' => 'ASC'])
			->setOffset($window - 1)
			->setLimit(1)
			->fetch()
		;

		return $row ? (int)$row['ID'] : null;
	}

	private function getGraceBorder(): DateTime
	{
		return (new DateTime())->add(self::GRACE_PERIOD);
	}
}
