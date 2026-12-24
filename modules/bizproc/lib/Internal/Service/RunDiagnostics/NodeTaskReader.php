<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

use Bitrix\Bizproc\Workflow\Task\TaskUserTable;

/**
 * The running tasks of a run the user is still to answer, by the top level node of the scheme they belong to.
 * A delegated task belongs to the user it is delegated to: the delegation rewrites the assignee of the task.
 */
final class NodeTaskReader
{
	public const LIMIT = 50;

	/**
	 * @return array<string, list<array{id: int, name: string}>> node name => tasks of the node
	 */
	public function read(string $workflowId, int $userId, ActivityOwnerMap $map): array
	{
		if ($workflowId === '' || $userId <= 0)
		{
			return [];
		}

		$rows = TaskUserTable::query()
			->setSelect([
				'TASK_ID',
				'ACTIVITY_NAME' => 'USER_TASKS.ACTIVITY_NAME',
				'NAME' => 'USER_TASKS.NAME',
			])
			->where('USER_ID', $userId)
			->where('STATUS', \CBPTaskUserStatus::Waiting)
			->where('USER_TASKS.WORKFLOW_ID', $workflowId)
			->where('USER_TASKS.STATUS', \CBPTaskStatus::Running)
			->setOrder(['TASK_ID' => 'ASC'])
			->setLimit(self::LIMIT)
			->fetchAll()
		;

		return self::group($rows, $map);
	}

	/**
	 * @param iterable<array{TASK_ID: int|string, ACTIVITY_NAME: ?string, NAME: ?string}> $rows
	 * @return array<string, list<array{id: int, name: string}>>
	 */
	public static function group(iterable $rows, ActivityOwnerMap $map): array
	{
		$tasks = [];
		$seen = [];
		foreach ($rows as $row)
		{
			$owner = $map->ownerOf((string)($row['ACTIVITY_NAME'] ?? ''));
			$id = (int)($row['TASK_ID'] ?? 0);
			if ($owner === null || isset($seen[$id]))
			{
				continue;
			}

			$seen[$id] = true;
			$tasks[$owner][] = ['id' => $id, 'name' => (string)($row['NAME'] ?? '')];
		}

		return $tasks;
	}
}
