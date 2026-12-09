<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowState;

use Bitrix\Bizproc\Integration\Im\ChatMemberSync;
use Bitrix\Bizproc\Integration\Push\WorkflowPush;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserTable;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Main\Application;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;

/**
 * Whether a workflow has participants of tasks, known without reading its tasks.
 * The mark of the root activity answers within the current pass; outside of it the rows of WorkflowUser do,
 * and every task writes its participants there right away to keep that true.
 */
final class TasksPresence
{
	private const NO_TASKS = 'N';
	private const HAS_TASKS = 'Y';
	private const BATCH_SIZE = 500;
	private const WRITTEN_MEMORY_LIMIT = 1000;

	/** @var array<string, list<int>> */
	private static array $writtenInPass = [];

	public static function markNewWorkflow(\CBPActivity $root): void
	{
		if ($root instanceof TasksPresenceHolder)
		{
			$root->setTasksPresence(self::NO_TASKS);
		}
	}

	/**
	 * @param \CBPActivity|null $root the root of the workflow loaded in this process, null if it is not loaded
	 * @param int[] $executorIds participants waiting for an answer, written as TASK_STATUS_ACTIVE
	 * @param int[] $answeredIds participants that have answered (not Waiting), written as TASK_STATUS_COMPLETED;
	 *   a user found in both lists is an executor and stays ACTIVE
	 */
	public static function onTaskParticipants(
		string $workflowId,
		?\CBPActivity $root,
		array $executorIds,
		array $answeredIds,
		?DateTime $overdueDate = null,
	): void
	{
		if (!self::acceptsParticipants($root))
		{
			return;
		}

		$taskStatuses = self::getTaskStatuses($executorIds, $answeredIds);
		if (!$taskStatuses || ($overdueDate !== null && $overdueDate->getTimestamp() <= time()))
		{
			return;
		}

		try
		{
			self::insertParticipants($workflowId, $taskStatuses);

			$userIds = array_keys($taskStatuses);
			// The next full sync finds these rows already written and takes the people for changed ones,
			// so a chat the process already has gets its new performers here or never.
			ChatMemberSync::apply($workflowId, $userIds, [], []);
			if ($root !== null)
			{
				self::rememberWritten($workflowId, $userIds);
			}
			WorkflowPush::pushAdded($workflowId, $userIds);
		}
		catch (\Exception $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}

		if ($root instanceof TasksPresenceHolder)
		{
			$root->setTasksPresence(self::HAS_TASKS);
		}
	}

	/**
	 * Whether participants of a new task of the workflow are to be written: its root is not loaded in this
	 * process, or it is and still has no tasks.
	 */
	public static function acceptsParticipants(?\CBPActivity $root): bool
	{
		return $root === null || self::hasNoTasksMark($root);
	}

	/**
	 * @param bool $observed the workflow is observed: the rows of such users carry no task, and a task whose
	 *   participants were written over them leaves no trace there, so the tasks of the workflow are looked into
	 * @return bool|null null when the workflow cannot tell, then the rows of its tasks have to be read
	 */
	public static function hasTasks(
		string $workflowId,
		\CBPActivity $root,
		bool $isNew,
		int $status,
		bool $observed = false,
	): ?bool
	{
		if (!$root instanceof TasksPresenceHolder)
		{
			return null;
		}

		$mark = $root->getTasksPresence();
		if ($mark === null)
		{
			return null;
		}

		if ($mark === self::HAS_TASKS)
		{
			return true;
		}

		if ($isNew && $status === \CBPWorkflowStatus::Suspended)
		{
			return false;
		}

		$row = WorkflowUserTable::query()
			->setSelect(['USER_ID'])
			->where('WORKFLOW_ID', $workflowId)
			// the row of the author of a Live Feed process is no trace of a task
			->where('TASK_STATUS', '>', WorkflowUserTable::TASK_STATUS_NONE)
			->setLimit(1)
			->fetch()
		;
		if (!$row && (!$observed || !self::hasStoredTasks($workflowId)))
		{
			return false;
		}

		$root->setTasksPresence(self::HAS_TASKS);

		return true;
	}

	/**
	 * @return list<int> USER_ID written for the workflow in this process, forgotten once taken
	 */
	public static function takeWrittenInPass(string $workflowId): array
	{
		$userIds = self::$writtenInPass[$workflowId] ?? [];
		unset(self::$writtenInPass[$workflowId]);

		return $userIds;
	}

	private static function hasStoredTasks(string $workflowId): bool
	{
		$task = TaskTable::query()
			->setSelect(['ID'])
			->where('WORKFLOW_ID', $workflowId)
			->setLimit(1)
			->fetch()
		;

		return (bool)$task;
	}

	private static function hasNoTasksMark(\CBPActivity $root): bool
	{
		return $root instanceof TasksPresenceHolder && $root->getTasksPresence() === self::NO_TASKS;
	}

	/**
	 * @return array<int, int> TASK_STATUS by USER_ID in ascending order
	 */
	private static function getTaskStatuses(array $executorIds, array $answeredIds): array
	{
		$taskStatuses = [];
		foreach ($answeredIds as $userId)
		{
			$taskStatuses[(int)$userId] = WorkflowUserTable::TASK_STATUS_COMPLETED;
		}
		foreach ($executorIds as $userId)
		{
			$taskStatuses[(int)$userId] = WorkflowUserTable::TASK_STATUS_ACTIVE;
		}
		unset($taskStatuses[0]);
		ksort($taskStatuses);

		return $taskStatuses;
	}

	private static function insertParticipants(string $workflowId, array $taskStatuses): void
	{
		$modified = new DateTime();
		$rows = [];
		foreach ($taskStatuses as $userId => $taskStatus)
		{
			$rows[] = [
				'USER_ID' => $userId,
				'WORKFLOW_ID' => $workflowId,
				'IS_AUTHOR' => 0,
				'WORKFLOW_STATUS' => WorkflowUserTable::WORKFLOW_STATUS_ACTIVE,
				'TASK_STATUS' => $taskStatus,
				'MODIFIED' => $modified,
			];
		}

		foreach (array_chunk($rows, self::BATCH_SIZE) as $batch)
		{
			$result = WorkflowUserTable::addInsertIgnoreMulti($batch, true);
			if (!$result->isSuccess())
			{
				throw new SystemException(implode('; ', $result->getErrorMessages()));
			}
		}
	}

	private static function rememberWritten(string $workflowId, array $userIds): void
	{
		$known = self::takeWrittenInPass($workflowId);
		if (count(self::$writtenInPass) >= self::WRITTEN_MEMORY_LIMIT)
		{
			unset(self::$writtenInPass[array_key_first(self::$writtenInPass)]);
		}

		$userIds = array_values(array_unique(array_merge($known, $userIds)));
		sort($userIds);
		self::$writtenInPass[$workflowId] = $userIds;
	}
}
