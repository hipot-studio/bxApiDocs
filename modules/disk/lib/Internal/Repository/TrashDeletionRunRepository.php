<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Repository;

use Bitrix\Main\Application;

/**
 * The runs of the deletions of objects to the trash can: one row per object deleted, with the run of its last
 * deletion. A run is taken in the transaction of the write of the object to the trash can, under the lock of the row
 * of the object, so the deletions of one object get runs in the order of their commits, whatever the clocks of the
 * servers say and wherever the run of an earlier deletion is kept for its pass (Bitrix24 task 798630).
 */
final class TrashDeletionRunRepository
{
	/**
	 * The first run of an object, 2^53: later than any run kept in the agents before this table - a time of the
	 * database in microseconds, below it for two centuries, or a random integer below 2^31.
	 */
	public const FIRST_RUN = 9007199254740992;

	private const TABLE = 'b_disk_trash_deletion_run';

	/**
	 * Takes the run of a new deletion of the object, one after the run of its last deletion; the caller holds the
	 * lock of the row of the object till the commit, so two deletions never take a run at once.
	 */
	public function takeNextOf(int $objectId): int
	{
		$connection = Application::getConnection();
		$last = $connection->queryScalar('SELECT RUN FROM ' . self::TABLE . ' WHERE OBJECT_ID = ' . $objectId);
		if ($last === null)
		{
			$connection->queryExecute(
				'INSERT INTO ' . self::TABLE . ' (OBJECT_ID, RUN) VALUES (' . $objectId . ', ' . self::FIRST_RUN . ')'
			);

			return self::FIRST_RUN;
		}

		$run = (int)$last + 1;
		$connection->queryExecute('UPDATE ' . self::TABLE . ' SET RUN = ' . $run . ' WHERE OBJECT_ID = ' . $objectId);

		return $run;
	}

	/**
	 * Forgets the runs of the objects deleted for good: they are never deleted again.
	 *
	 * @param int[] $objectIds
	 */
	public function deleteOf(array $objectIds): void
	{
		$objectIds = array_values(array_filter(array_map('intval', $objectIds), static fn(int $id): bool => $id > 0));
		if ($objectIds === [])
		{
			return;
		}

		Application::getConnection()->queryExecute(
			'DELETE FROM ' . self::TABLE . ' WHERE OBJECT_ID IN (' . implode(', ', $objectIds) . ')'
		);
	}
}
