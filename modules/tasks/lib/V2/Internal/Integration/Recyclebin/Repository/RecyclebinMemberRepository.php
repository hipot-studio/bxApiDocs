<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Recyclebin\Repository;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Recyclebin\Recyclebin;
use Bitrix\Tasks\Integration\Recyclebin\Manager;
use Bitrix\Tasks\V2\Internal\Model\RecyclebinMemberPendingTable;
use Bitrix\Tasks\V2\Internal\Model\RecyclebinMemberTable;

class RecyclebinMemberRepository
{
	private const INSERT_CHUNK_SIZE = 1000;
	protected const READ_CHUNK_SIZE = 1000;

	public function add(int $recyclebinId, int $taskId, array $userIds): void
	{
		$this->addMany([$recyclebinId => [$taskId, $userIds]]);
	}

	/**
	 * Replaces the members of several records, adding them with one statement per INSERT_CHUNK_SIZE rows.
	 *
	 * @param array<int, array{0: int, 1: array}> $members [task id, user ids] by recycle bin record id.
	 */
	public function addMany(array $members): void
	{
		$recyclebinIds = [];
		$values = [];
		foreach ($members as $recyclebinId => [$taskId, $userIds])
		{
			$recyclebinId = (int)$recyclebinId;
			$taskId = (int)$taskId;
			if ($recyclebinId <= 0 || $taskId <= 0)
			{
				continue;
			}

			$recyclebinIds[] = $recyclebinId;
			foreach ($this->normalizeIds($userIds) as $userId)
			{
				$values[] = "({$recyclebinId}, {$taskId}, {$userId})";
			}
		}

		// a record whose rows were not removed with it leaves them to the next record that takes its id:
		// INSERT IGNORE would keep such a row in place of the member of that record
		$this->deleteByRecyclebinIds($recyclebinIds);

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		foreach (array_chunk($values, self::INSERT_CHUNK_SIZE) as $chunk)
		{
			$connection->queryExecute(
				$sqlHelper->getInsertIgnore(
					RecyclebinMemberTable::getTableName(),
					' (RECYCLEBIN_ID, TASK_ID, USER_ID)',
					' VALUES ' . implode(', ', $chunk),
				),
			);
		}
	}

	public function deleteByRecyclebinIds(array $recyclebinIds): void
	{
		$recyclebinIds = $this->normalizeIds($recyclebinIds);
		if (empty($recyclebinIds))
		{
			return;
		}

		$table = RecyclebinMemberTable::getTableName();
		$ids = implode(', ', $recyclebinIds);

		Application::getConnection()->queryExecute("DELETE FROM {$table} WHERE RECYCLEBIN_ID IN ({$ids})");
	}

	/**
	 * Puts the records whose members have failed to go to the index in the queue of the index stepper,
	 * with one statement: a record already there stays as it is.
	 */
	public function addPending(array $recyclebinIds): void
	{
		$recyclebinIds = $this->normalizeIds($recyclebinIds);
		if (empty($recyclebinIds))
		{
			return;
		}

		$connection = Application::getConnection();

		$connection->queryExecute(
			$connection->getSqlHelper()->getInsertIgnore(
				RecyclebinMemberPendingTable::getTableName(),
				' (RECYCLEBIN_ID)',
				' VALUES (' . implode('), (', $recyclebinIds) . ')',
			),
		);
	}

	/**
	 * @return int[] A portion of the records in the queue past the record, in the order of the records.
	 */
	public function getPendingIds(int $lastRecyclebinId, int $limit): array
	{
		if ($limit <= 0)
		{
			return [];
		}

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		// Raw SQL: the ORM adds NULLS FIRST/LAST to ORDER BY on PostgreSQL, so the index order is not used.
		// Return to the ORM query after task 759089.
		$sql = 'SELECT RECYCLEBIN_ID FROM ' . $sqlHelper->quote(RecyclebinMemberPendingTable::getTableName())
			. ' WHERE RECYCLEBIN_ID > ' . $lastRecyclebinId
			. ' ORDER BY RECYCLEBIN_ID ASC'
		;
		$rows = $connection->query($sqlHelper->getTopSql($sql, $limit));

		$recyclebinIds = [];
		while ($row = $rows->fetch())
		{
			$recyclebinIds[] = (int)$row['RECYCLEBIN_ID'];
		}

		return $recyclebinIds;
	}

	public function deletePending(array $recyclebinIds): void
	{
		$recyclebinIds = $this->normalizeIds($recyclebinIds);
		if (empty($recyclebinIds))
		{
			return;
		}

		$table = RecyclebinMemberPendingTable::getTableName();
		$ids = implode(', ', $recyclebinIds);

		Application::getConnection()->queryExecute("DELETE FROM {$table} WHERE RECYCLEBIN_ID IN ({$ids})");
	}

	/**
	 * Tasks of the user whose records are still in the recycle bin. A row of the index counts only when its
	 * record exists and holds the task: the record may be gone and its id taken by another one. The rows are
	 * read and checked in portions, so only the tasks found are held.
	 *
	 * @return int[]
	 */
	public function getTaskIdsByUser(int $userId): array
	{
		if ($userId <= 0 || !Loader::includeModule('recyclebin'))
		{
			return [];
		}

		$taskIds = [];
		$lastRecyclebinId = 0;

		do
		{
			$taskIdsByRecord = $this->selectTaskIdsByRecord($userId, $lastRecyclebinId);
			if (empty($taskIdsByRecord))
			{
				break;
			}

			$entityIds = Recyclebin::getEntityIds(
				Manager::MODULE_ID,
				Manager::TASKS_RECYCLEBIN_ENTITY,
				array_keys($taskIdsByRecord),
			);

			foreach ($taskIdsByRecord as $recyclebinId => $taskId)
			{
				if (isset($entityIds[$recyclebinId]) && (int)$entityIds[$recyclebinId] === $taskId)
				{
					$taskIds[$taskId] = $taskId;
				}
			}

			$lastRecyclebinId = array_key_last($taskIdsByRecord);
		}
		while (count($taskIdsByRecord) === static::READ_CHUNK_SIZE);

		return array_values($taskIds);
	}

	/**
	 * @return array<int, int> Task ids by record id, a portion of the rows of the user past the record.
	 */
	private function selectTaskIdsByRecord(int $userId, int $lastRecyclebinId): array
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		// Raw SQL: the ORM adds NULLS FIRST/LAST to ORDER BY on PostgreSQL, so the index order is not used.
		// Return to the ORM query after task 759089.
		$sql = 'SELECT RECYCLEBIN_ID, TASK_ID FROM ' . $sqlHelper->quote(RecyclebinMemberTable::getTableName())
			. ' WHERE USER_ID = ' . $userId . ' AND RECYCLEBIN_ID > ' . $lastRecyclebinId
			. ' ORDER BY RECYCLEBIN_ID ASC'
		;
		$rows = $connection->query($sqlHelper->getTopSql($sql, static::READ_CHUNK_SIZE));

		$taskIds = [];
		while ($row = $rows->fetch())
		{
			$taskIds[(int)$row['RECYCLEBIN_ID']] = (int)$row['TASK_ID'];
		}

		return $taskIds;
	}

	/**
	 * @return int[]
	 */
	private function normalizeIds(array $ids): array
	{
		$ids = array_map(static fn (mixed $id): int => is_scalar($id) ? (int)$id : 0, $ids);
		$ids = array_filter($ids, static fn (int $id): bool => $id > 0);

		return array_values(array_unique($ids));
	}
}
