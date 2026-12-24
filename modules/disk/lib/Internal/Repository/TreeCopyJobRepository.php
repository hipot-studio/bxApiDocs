<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Repository;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Internal\Dto\TreeCopy\TreeCopyWalkPortion;
use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyCleanupPhase;
use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyCopyFate;
use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyJobStatus;
use Bitrix\Disk\Internal\Model\TreeCopyJobTable;
use Bitrix\Disk\Internal\Model\TreeCopyObjectTable;
use Bitrix\Disk\Internals\ObjectPathTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;

/**
 * The job of a tree copy, its copy accounting and the walk over the tree it copies.
 *
 * The objects to copy are the own descendants of the source: not deleted, without links and without
 * the source itself. The walk goes by (DEPTH_LEVEL, OBJECT_ID) of b_disk_object_path under the source,
 * which is the order of its index IX_DISK_OP_1, so parents come ahead of their children.
 *
 * The walk reads the rows of the path alone, by the index, and loads the objects of them by the primary key:
 * a join from b_disk_object lets PostgreSQL misjudge REAL_OBJECT_ID = ID and scan the whole table.
 *
 * A copy made inside the tree it copies is a part of that tree: the walk of such a job leaves the subtree
 * of the copy out, or it would take the copies for objects to copy and never end.
 *
 * A running job is updated by the status, the phase and the cursor it was read with: a step that has lost
 * the race to another one changes nothing.
 *
 * A job is acknowledged once its owner waits for it no more: the owner has taken its result, or has stopped it.
 */
final class TreeCopyJobRepository
{
	/** The owner of a finished job is not known to wait for it no more, nor woken by the agent since. */
	public const NOT_ACKNOWLEDGED = 0;
	/** The owner waits for the job no more. */
	public const ACKNOWLEDGED = 1;
	/** The owner of a finished job is woken by the agent at TOUCHED_AT and has not acknowledged it yet. */
	public const WOKEN_BY_AGENT = 2;

	private const COUNT_PORTION = 5000;
	private const SCANNED_PER_PORTION = 10;

	/**
	 * @param ConditionTree|null $jobScope Condition on b_disk_tree_copy_job the selections of the jobs nobody drives
	 * keep to (the ones of the agent of the jobs); all the jobs by default.
	 */
	public function __construct(private readonly ?ConditionTree $jobScope = null)
	{
	}

	/**
	 * Whether the tree holds more objects to copy than the limit, asked in the request starting the copy:
	 * at most COUNT_PORTION rows of the path are read, in two batches. A tree that holds fewer objects to copy
	 * among them while its path goes on further (links and objects in the trash) is taken as a big one:
	 * a background job copies it as well, and the request stays bounded.
	 */
	public function hasMoreDescendantsToCopy(int $sourceId, int $limit): bool
	{
		$pathRows = $this->readPathAfter($sourceId, 0, 0, $limit + 1);
		if (count($pathRows) <= $limit)
		{
			return false;
		}

		$count = $this->countOwnNotDeleted(array_column($pathRows, 0));
		if ($count > $limit)
		{
			return true;
		}

		$rest = self::COUNT_PORTION - count($pathRows);
		[$objectId, $depth] = end($pathRows);
		$pathRows = $this->readPathAfter($sourceId, $depth, $objectId, $rest);
		if (count($pathRows) >= $rest)
		{
			return true;
		}

		return $pathRows && $count + $this->countOwnNotDeleted(array_column($pathRows, 0)) > $limit;
	}

	/**
	 * Counts the objects to copy in one portion of the path after the cursor, the way the walk reads them.
	 *
	 * @param int|null $excludedTreeId Root of a subtree left out of the count: the copy made inside the source.
	 * @return array{count: int, depth: int, objectId: int, isTreeEnd: bool} The count and the last row read.
	 */
	public function countPortion(int $sourceId, int $cursorDepth, int $cursorObjectId, ?int $excludedTreeId): array
	{
		$pathRows = $this->readPathAfter($sourceId, $cursorDepth, $cursorObjectId, self::COUNT_PORTION);
		if (!$pathRows)
		{
			return ['count' => 0, 'depth' => $cursorDepth, 'objectId' => $cursorObjectId, 'isTreeEnd' => true];
		}

		[$objectId, $depth] = end($pathRows);
		$ids = array_column($pathRows, 0);
		if ($excludedTreeId !== null)
		{
			$ids = $this->leaveOutTree($ids, $excludedTreeId);
		}

		return [
			'count' => $ids ? $this->countOwnNotDeleted($ids) : 0,
			'depth' => $depth,
			'objectId' => $objectId,
			'isTreeEnd' => count($pathRows) < self::COUNT_PORTION,
		];
	}

	/**
	 * Rows of the path under the folder after the cursor, the folder itself left out, in the order of the walk:
	 * every object of its tree, deleted ones and links included.
	 *
	 * @return array<array{int, int}> [OBJECT_ID, DEPTH_LEVEL].
	 */
	public function readTreeRows(int $folderId, int $cursorDepth, int $cursorObjectId, int $limit): array
	{
		return $this->readPathAfter($folderId, $cursorDepth, $cursorObjectId, $limit);
	}

	/**
	 * @param int[] $ids
	 * @return array<int, BaseObject> Id => object, whatever its state; the objects gone are left out.
	 */
	public function loadObjects(array $ids): array
	{
		$objects = [];
		foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $chunk)
		{
			$rows = ObjectTable::query()->setSelect(['*'])->whereIn('ID', $chunk)->exec();
			while ($row = $rows->fetch())
			{
				$objects[(int)$row['ID']] = BaseObject::buildFromArray($row);
			}
		}

		return $objects;
	}

	/**
	 * Locks the row of the root of the copy until the end of the transaction: a move of the root waits for it.
	 *
	 * @return array{PARENT_ID: int, STORAGE_ID: int, DELETED_TYPE: int}|null Null when the root is gone.
	 */
	public function lockCopyRoot(int $copyRootId): ?array
	{
		$connection = Application::getConnection();
		$tableName = $connection->getSqlHelper()->quote(ObjectTable::getTableName());
		$row = $connection->query(
			"SELECT PARENT_ID, STORAGE_ID, DELETED_TYPE FROM {$tableName} WHERE ID = {$copyRootId} FOR UPDATE"
		)->fetch();

		return $row
			? [
				'PARENT_ID' => (int)$row['PARENT_ID'],
				'STORAGE_ID' => (int)$row['STORAGE_ID'],
				'DELETED_TYPE' => (int)$row['DELETED_TYPE'],
			]
			: null
		;
	}

	/**
	 * Locks the path rows tying the folders to the root of the copy until the end of the transaction:
	 * a move of a folder out of the copy deletes those rows, so it waits for the commit.
	 *
	 * @param int[] $folderIds Folders of the copy.
	 * @return int[] Those of them still lying in the copy, the root itself included.
	 */
	public function lockFoldersInCopy(int $copyRootId, array $folderIds): array
	{
		$folderIds = array_values(array_unique(array_map('intval', $folderIds)));
		$inCopy = [];
		$connection = Application::getConnection();
		$tableName = $connection->getSqlHelper()->quote(ObjectPathTable::getTableName());
		foreach (array_chunk($folderIds, 500) as $chunk)
		{
			// by IX_DISK_OP_2 (OBJECT_ID, PARENT_ID); the root holds a row of depth 0 of its own
			$rows = $connection->query(
				"SELECT OBJECT_ID FROM {$tableName}"
				. " WHERE OBJECT_ID IN (" . implode(',', $chunk) . ") AND PARENT_ID = {$copyRootId} FOR UPDATE"
			);
			while ($row = $rows->fetch())
			{
				$inCopy[] = (int)$row['OBJECT_ID'];
			}
		}

		return $inCopy;
	}

	/**
	 * Whether the source holds an object to copy the job has not handled: neither copied nor left behind.
	 * One statement, so one snapshot on MySQL and PostgreSQL alike.
	 */
	public function hasObjectsNotHandledByJob(int $jobId, int $sourceId, ?int $excludedTreeId): bool
	{
		$connection = Application::getConnection();

		return (bool)$connection->query(
			$connection->getSqlHelper()->getTopSql(
				$this->buildNotHandledByJobSql('p.OBJECT_ID', $jobId, $sourceId, $excludedTreeId),
				1,
			)
		)->fetch();
	}

	/**
	 * The objects to copy of the source the job has not handled, by the statement of hasObjectsNotHandledByJob().
	 */
	public function countObjectsNotHandledByJob(int $jobId, int $sourceId, ?int $excludedTreeId): int
	{
		$row = Application::getConnection()->query(
			$this->buildNotHandledByJobSql('COUNT(1) AS CNT', $jobId, $sourceId, $excludedTreeId)
		)->fetch();

		return (int)($row['CNT'] ?? 0);
	}

	/**
	 * The rows of the path under the source (IX_DISK_OP_1) drive the statement; each object is judged by PK in
	 * a scalar subquery, not joined: PostgreSQL weighs REAL_OBJECT_ID = ID as 0.5 % of rows and would start
	 * from a full scan of b_disk_object. The accounting of the job is an anti-join by its PK (JOB_ID,
	 * SOURCE_OBJECT_ID); the subtree of a copy inside the source is left out by IX_DISK_OP_2.
	 *
	 * The check before the end of the job is up to three EXISTS and one COUNT, one at the end of each walk,
	 * in the background: each costs the size of the tree and is not bounded by the time of the step, so on
	 * a tree of about a million objects that step may go over its time by seconds. It is a plain SELECT that
	 * locks nothing.
	 */
	private function buildNotHandledByJobSql(
		string $select,
		int $jobId,
		int $sourceId,
		?int $excludedTreeId,
	): string
	{
		$helper = Application::getConnection()->getSqlHelper();
		$pathTable = $helper->quote(ObjectPathTable::getTableName());
		$objectTable = $helper->quote(ObjectTable::getTableName());
		$accountingTable = $helper->quote(TreeCopyObjectTable::getTableName());
		$none = ObjectTable::DELETED_TYPE_NONE;
		$excluded = '';
		if ($excludedTreeId !== null)
		{
			$excluded = " AND NOT EXISTS (SELECT 1 FROM {$pathTable} x"
				. " WHERE x.OBJECT_ID = p.OBJECT_ID AND x.PARENT_ID = {$excludedTreeId})";
		}

		return "SELECT {$select}"
			. " FROM {$pathTable} p"
			. " WHERE p.PARENT_ID = {$sourceId} AND p.DEPTH_LEVEL > 0"
			. " AND (SELECT CASE WHEN o.DELETED_TYPE = {$none} AND o.REAL_OBJECT_ID = o.ID THEN 1 ELSE 0 END"
			. " FROM {$objectTable} o WHERE o.ID = p.OBJECT_ID) = 1"
			. " AND NOT EXISTS (SELECT 1 FROM {$accountingTable} t"
			. " WHERE t.JOB_ID = {$jobId} AND t.SOURCE_OBJECT_ID = p.OBJECT_ID)"
			. $excluded
		;
	}

	/**
	 * @param int[] $objectIds Objects of the copy of the job.
	 * @return int[] Those of them the job has not made: added to the copy by somebody else.
	 */
	public function findObjectsNotCopiedByJob(int $jobId, array $objectIds): array
	{
		$objectIds = array_values(array_unique(array_map('intval', $objectIds)));
		$made = [];
		foreach (array_chunk($objectIds, 500) as $chunk)
		{
			// by IX_DISK_TREE_COPY_OBJECT_TARGET (JOB_ID, TARGET_OBJECT_ID)
			$rows = TreeCopyObjectTable::query()
				->setSelect(['TARGET_OBJECT_ID'])
				->where('JOB_ID', $jobId)
				->whereIn('TARGET_OBJECT_ID', $chunk)
				->exec()
			;
			while ($row = $rows->fetch())
			{
				$made[(int)$row['TARGET_OBJECT_ID']] = true;
			}
		}

		return array_values(array_filter($objectIds, static fn(int $id): bool => !isset($made[$id])));
	}

	/**
	 * Whether the object lies in the tree of the folder, the folder itself included.
	 */
	public function isInTree(int $objectId, int $folderId): bool
	{
		return (bool)ObjectPathTable::query()
			->setSelect(['ID'])
			->where('OBJECT_ID', $objectId)
			->where('PARENT_ID', $folderId)
			->setLimit(1)
			->fetch()
		;
	}

	/**
	 * The rows of the path left out on the way (links, deleted objects, the subtree of the copy) do not count
	 * toward the limit: the walk reads further until the portion is full or the tree ends, but no more than
	 * SCANNED_PER_PORTION portions of rows a call. A portion left short of that tells how far the walk has looked:
	 * the next call goes on from there, so a long run of rows left out is passed in several steps.
	 *
	 * @param int|null $excludedTreeId Root of a subtree left out of the walk: the copy made inside the source.
	 * @param int|null $accountedJobId Job whose accounted objects are left out of the walk as well: the catch-up
	 * walk reads the objects the job has not handled alone.
	 */
	public function readPortion(
		int $sourceId,
		int $cursorDepth,
		int $cursorObjectId,
		int $limit,
		?int $excludedTreeId = null,
		?int $accountedJobId = null,
	): TreeCopyWalkPortion
	{
		$portion = [];
		$depth = $cursorDepth;
		$objectId = $cursorObjectId;
		$scannedDepth = null;
		$scannedObjectId = null;
		$toScan = self::SCANNED_PER_PORTION * $limit;
		$batch = $limit;
		$round = 0;
		while (true)
		{
			$pathRows = $this->readPathAfter($sourceId, $depth, $objectId, $batch);
			if (!$pathRows)
			{
				return new TreeCopyWalkPortion($portion, $scannedDepth, $scannedObjectId, true);
			}

			[$objectId, $depth] = end($pathRows);
			[$scannedObjectId, $scannedDepth] = [$objectId, $depth];
			$toScan -= count($pathRows);
			foreach ($this->loadObjectsToCopy($pathRows, $excludedTreeId, $accountedJobId) as $entry)
			{
				$portion[] = $entry;
				if (count($portion) >= $limit)
				{
					$last = end($portion);

					return new TreeCopyWalkPortion($portion, $last['depth'], (int)$last['object']->getId(), false);
				}
			}

			if (count($pathRows) < $batch)
			{
				return new TreeCopyWalkPortion($portion, $scannedDepth, $scannedObjectId, true);
			}
			if ($toScan <= 0)
			{
				return new TreeCopyWalkPortion($portion, $scannedDepth, $scannedObjectId, false);
			}

			// the count still missing, times 2^round: a few rows left out cost a small read, a long run of them
			// grows to big batches of the covering index; the objects are loaded for the rows read alone
			$batch = min(self::COUNT_PORTION, $toScan, ($limit - count($portion)) << $round++);
		}
	}

	/**
	 * @throws SystemException When the job is not written.
	 */
	public function addJob(array $fields): int
	{
		$result = TreeCopyJobTable::add($fields);
		if (!$result->isSuccess())
		{
			throw new SystemException(implode('; ', $result->getErrorMessages()));
		}

		return (int)$result->getId();
	}

	public function getJob(int $jobId): ?array
	{
		$job = TreeCopyJobTable::query()
			->setSelect(['*'])
			->where('ID', $jobId)
			->fetch()
		;

		return $job ?: null;
	}

	/**
	 * Locks the row of the job until the end of the transaction, unless another step has moved it on since
	 * the job was read: two steps of one job taking the same portion meet here, the second one after the commit
	 * of the first.
	 *
	 * @param array $job The job as it was read.
	 * @return bool Whether the job is as it was read.
	 */
	public function lockAsRead(array $job): bool
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$status = TreeCopyJobStatus::from((string)$job['STATUS']);
		$phaseField = $status === TreeCopyJobStatus::Cleaning ? 'CLEANUP_PHASE' : 'PHASE';
		$row = $connection->query(
			'SELECT ID FROM ' . $helper->quote(TreeCopyJobTable::getTableName())
			. ' WHERE ID = ' . (int)$job['ID']
			. " AND STATUS = '" . $helper->forSql($status->value) . "'"
			. ' AND ' . $phaseField . " = '" . $helper->forSql((string)$job[$phaseField]) . "'"
			. ' AND CURSOR_DEPTH = ' . (int)$job['CURSOR_DEPTH']
			. ' AND CURSOR_OBJECT_ID = ' . (int)$job['CURSOR_OBJECT_ID']
			. ' FOR UPDATE'
		)->fetch();

		return (bool)$row;
	}

	/**
	 * Moves the cursor of a running or cleaning job, unless another step has moved it since the job was read.
	 *
	 * @param array $job The job as it was read: its status, the phase of the status and the cursor.
	 */
	public function advance(array $job, array $fields): bool
	{
		// the attempts are counted for the portion at the cursor alone
		$fields['ATTEMPTS'] = 0;

		return $this->updateAsRead($job, $fields);
	}

	/**
	 * Counts one more attempt of the portion at the cursor, outside of the transaction of the portion:
	 * the count survives a portion taken back and a hit that dies on it.
	 */
	public function countAttempt(array $job): void
	{
		$this->updateAsRead($job, ['ATTEMPTS' => new SqlExpression('?# + 1', 'ATTEMPTS')]);
	}

	/**
	 * Stops a running job: it cleans its partial copy up before it ends in the status given.
	 * A job stopped before is left as it is.
	 */
	public function startCleaning(int $jobId, TreeCopyJobStatus $finalStatus, ?string $error): bool
	{
		return $this->updateInStatus($jobId, TreeCopyJobStatus::Running, [
			'STATUS' => TreeCopyJobStatus::Cleaning->value,
			'FINAL_STATUS' => $finalStatus->value,
			'ERROR' => $error,
			'CLEANUP_PHASE' => TreeCopyCleanupPhase::Check->value,
			'CURSOR_DEPTH' => 0,
			'CURSOR_OBJECT_ID' => 0,
			'ATTEMPTS' => 0,
		]);
	}

	/**
	 * Ends a running job at once, its partial copy left as it is.
	 */
	public function stop(int $jobId, TreeCopyJobStatus $status, ?string $error, TreeCopyCopyFate $fate): bool
	{
		return $this->updateInStatus($jobId, TreeCopyJobStatus::Running, [
			'STATUS' => $status->value,
			'ERROR' => $error,
			'COPY_FATE' => $fate->value,
		]);
	}

	/**
	 * Ends a cleaning job in the status it was stopped for.
	 */
	public function finishCleaning(int $jobId, TreeCopyCopyFate $fate): bool
	{
		return $this->updateInStatus($jobId, TreeCopyJobStatus::Cleaning, [
			'STATUS' => new SqlExpression('?#', 'FINAL_STATUS'),
			'COPY_FATE' => $fate->value,
		]);
	}

	/**
	 * @param array<array{SOURCE_OBJECT_ID: int, TARGET_OBJECT_ID: int, IS_FOLDER: bool}> $rows
	 * @throws SystemException When the rows are not written.
	 */
	public function addObjects(int $jobId, array $rows): void
	{
		if (!$rows)
		{
			return;
		}

		foreach ($rows as &$row)
		{
			$row['JOB_ID'] = $jobId;
		}
		unset($row);

		$result = TreeCopyObjectTable::addMulti($rows, true);
		if (!$result->isSuccess())
		{
			throw new SystemException(implode('; ', $result->getErrorMessages()));
		}
	}

	/**
	 * @param int[] $sourceIds
	 * @return array<int, int> Source object id => its copy, 0 for an object left behind; unknown ids are left out.
	 */
	public function findTargets(int $jobId, array $sourceIds): array
	{
		$sourceIds = array_values(array_unique(array_map('intval', $sourceIds)));
		if (!$sourceIds)
		{
			return [];
		}

		$targets = [];
		foreach (array_chunk($sourceIds, 500) as $chunk)
		{
			$rows = TreeCopyObjectTable::query()
				->setSelect(['SOURCE_OBJECT_ID', 'TARGET_OBJECT_ID'])
				->where('JOB_ID', $jobId)
				->whereIn('SOURCE_OBJECT_ID', $chunk)
				->exec()
			;
			while ($row = $rows->fetch())
			{
				$targets[(int)$row['SOURCE_OBJECT_ID']] = (int)$row['TARGET_OBJECT_ID'];
			}
		}

		return $targets;
	}

	/**
	 * Running jobs not touched since the moment, the oldest first, after the given position of (TOUCHED_AT, ID).
	 *
	 * @return array[]
	 */
	public function findRunningTouchedBefore(
		DateTime $moment,
		int $limit,
		?DateTime $afterTouchedAt = null,
		int $afterId = 0,
	): array
	{
		$query = $this->queryScopedJobs()->where('STATUS', TreeCopyJobStatus::Running->value);

		return $this->findTouchedBefore($query, $moment, $limit, $afterTouchedAt, $afterId);
	}

	/**
	 * Finished jobs nobody has acknowledged, not touched since the moment, the oldest first, after the given
	 * position of (TOUCHED_AT, ID): their owner may not have taken the result.
	 *
	 * @return array[]
	 */
	public function findUnacknowledgedFinishedTouchedBefore(
		DateTime $moment,
		int $limit,
		?DateTime $afterTouchedAt = null,
		int $afterId = 0,
	): array
	{
		$query = $this->queryScopedJobs()
			->whereIn('ACKNOWLEDGED', [self::NOT_ACKNOWLEDGED, self::WOKEN_BY_AGENT])
			->whereIn('STATUS', self::getFinalStatusValues())
		;

		return $this->findTouchedBefore($query, $moment, $limit, $afterTouchedAt, $afterId);
	}

	/**
	 * Marks the job as one its owner waits for no more, whatever its status.
	 */
	public function acknowledge(int $jobId): void
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$connection->queryExecute(
			'UPDATE ' . $helper->quote(TreeCopyJobTable::getTableName()) . ' SET ACKNOWLEDGED = ' . self::ACKNOWLEDGED
			. ' WHERE ID = ' . $jobId . ' AND ACKNOWLEDGED <> ' . self::ACKNOWLEDGED
		);
	}

	/**
	 * Moves a job nobody has acknowledged to the back of its queue, its mark kept. TOUCHED_AT of a job not woken
	 * by the agent is the place in the queue alone; of a job woken it only grows, so a save before it acknowledges
	 * nothing.
	 */
	public function moveUnacknowledgedToBack(int $jobId): void
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		[$update] = $helper->prepareUpdate(TreeCopyJobTable::getTableName(), ['TOUCHED_AT' => new DateTime()]);
		$connection->queryExecute(
			'UPDATE ' . $helper->quote(TreeCopyJobTable::getTableName()) . ' SET ' . $update
			. ' WHERE ID = ' . $jobId . ' AND ACKNOWLEDGED <> ' . self::ACKNOWLEDGED
		);
	}

	/**
	 * Marks a finished job nobody has acknowledged as woken by the agent at the moment, and moves it to the back
	 * of its queue.
	 */
	public function markWokenByAgent(int $jobId, DateTime $wokenAt): void
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		[$update] = $helper->prepareUpdate(TreeCopyJobTable::getTableName(), [
			'ACKNOWLEDGED' => self::WOKEN_BY_AGENT,
			'TOUCHED_AT' => $wokenAt,
		]);
		$connection->queryExecute(
			'UPDATE ' . $helper->quote(TreeCopyJobTable::getTableName()) . ' SET ' . $update
			. ' WHERE ID = ' . $jobId . ' AND ACKNOWLEDGED <> ' . self::ACKNOWLEDGED
		);
	}

	/**
	 * @return array[]
	 */
	private function findTouchedBefore(
		Query $query,
		DateTime $moment,
		int $limit,
		?DateTime $afterTouchedAt,
		int $afterId,
	): array
	{
		$query
			->setSelect(['ID', 'OWNER_WORKFLOW_ID', 'OWNER_ACTIVITY', 'TOUCHED_AT', 'ACKNOWLEDGED'])
			->where('TOUCHED_AT', '<', $moment)
			->setOrder(['TOUCHED_AT' => 'ASC', 'ID' => 'ASC'])
			->setLimit($limit)
		;
		if ($afterTouchedAt !== null)
		{
			$query->where(
				Query::filter()
					->logic('or')
					->where('TOUCHED_AT', '>', $afterTouchedAt)
					->where(
						Query::filter()
							->where('TOUCHED_AT', $afterTouchedAt)
							->where('ID', '>', $afterId)
					)
			);
		}

		return $query->fetchAll();
	}

	/**
	 * Cleaning jobs not touched since the moment, the oldest first: nobody steps them.
	 *
	 * @return int[]
	 */
	public function findCleaningTouchedBefore(DateTime $moment, int $limit): array
	{
		$rows = $this->queryScopedJobs()
			->setSelect(['ID'])
			->where('STATUS', TreeCopyJobStatus::Cleaning->value)
			->where('TOUCHED_AT', '<', $moment)
			->setOrder(['TOUCHED_AT' => 'ASC', 'ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'ID'));
	}

	/**
	 * Whether any job is cleaning its copy up, by IX_DISK_TREE_COPY_JOB_STATUS_TOUCHED.
	 */
	public function hasCleaningJobs(): bool
	{
		return (bool)$this->queryScopedJobs()
			->setSelect(['ID'])
			->where('STATUS', TreeCopyJobStatus::Cleaning->value)
			->setLimit(1)
			->fetch()
		;
	}

	/**
	 * Moves a running job to the back of the stale queue.
	 */
	public function touch(int $jobId): void
	{
		$this->updateInStatus($jobId, TreeCopyJobStatus::Running, []);
	}

	/**
	 * Jobs that have copy accounting, after the given id, the job row itself may be gone already.
	 * One seek of the primary key a job: the jobs cleaned before are not met again.
	 *
	 * @return int[] Ascending.
	 */
	public function findJobIdsWithObjects(int $afterJobId, int $limit): array
	{
		$jobIds = [];
		while (count($jobIds) < $limit)
		{
			$row = TreeCopyObjectTable::query()
				->registerRuntimeField(new ExpressionField('NEXT_JOB_ID', 'MIN(%s)', 'JOB_ID'))
				->setSelect(['NEXT_JOB_ID'])
				->where('JOB_ID', '>', $afterJobId)
				->fetch()
			;
			if (!$row || $row['NEXT_JOB_ID'] === null)
			{
				break;
			}

			$afterJobId = (int)$row['NEXT_JOB_ID'];
			$jobIds[] = $afterJobId;
		}

		return $jobIds;
	}

	/**
	 * @param int[] $jobIds
	 * @return int[] Those of the jobs which are over: finished or not stored anymore. A cleaning job still needs
	 * its accounting: it tells the objects of the copy the job has made. A stored job out of the scope is kept.
	 */
	public function filterFinished(array $jobIds): array
	{
		$jobIds = array_map('intval', $jobIds);
		if (!$jobIds)
		{
			return [];
		}

		$kept = Query::filter()
			->logic('or')
			->whereIn('STATUS', [TreeCopyJobStatus::Running->value, TreeCopyJobStatus::Cleaning->value])
		;
		if ($this->jobScope !== null)
		{
			$kept->where((clone $this->jobScope)->negative());
		}
		$going = TreeCopyJobTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $jobIds)
			->where($kept)
			->fetchAll()
		;

		return array_values(array_diff($jobIds, array_map('intval', array_column($going, 'ID'))));
	}

	/**
	 * Deletes the copy accounting of the job, one portion, by a range of the primary key.
	 *
	 * @return int Rows deleted; less than the limit means none is left.
	 */
	public function deleteObjectsOfJob(int $jobId, int $limit): int
	{
		$last = TreeCopyObjectTable::query()
			->setSelect(['SOURCE_OBJECT_ID'])
			->where('JOB_ID', $jobId)
			->setOrder(['SOURCE_OBJECT_ID' => 'ASC'])
			->setOffset(max($limit - 1, 0))
			->setLimit(1)
			->fetch()
		;

		$connection = Application::getConnection();
		$connection->queryExecute(
			'DELETE FROM ' . TreeCopyObjectTable::getTableName() . ' WHERE JOB_ID = ' . $jobId
			. ($last ? ' AND SOURCE_OBJECT_ID <= ' . (int)$last['SOURCE_OBJECT_ID'] : '')
		);

		return $last ? $limit : $connection->getAffectedRowsCount();
	}

	/**
	 * Deletes the finished jobs not touched since the moment, one portion after the given id, the ones whose
	 * accounting is all cleaned by {@see deleteObjectsOfJob()}: a job with accounting left waits for it.
	 * A job its owner has not acknowledged is kept, however old: the agent goes on waking its workflow, and
	 * acknowledges it once the workflow is gone or is saved after a wake-up of the agent.
	 *
	 * @return array{scanned: int, lastId: int} Jobs looked at, and the id the next portion goes on after.
	 */
	public function deleteFinishedJobsTouchedBefore(DateTime $moment, int $afterId, int $limit): array
	{
		$rows = $this->queryScopedJobs()
			->setSelect(['ID'])
			->whereIn('STATUS', self::getFinalStatusValues())
			->where('ACKNOWLEDGED', self::ACKNOWLEDGED)
			->where('TOUCHED_AT', '<', $moment)
			->where('ID', '>', $afterId)
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;
		if (!$rows)
		{
			return ['scanned' => 0, 'lastId' => $afterId];
		}

		$ids = array_map('intval', array_column($rows, 'ID'));
		$withoutObjects = array_values(array_filter($ids, fn(int $id): bool => !$this->hasObjects($id)));
		if ($withoutObjects)
		{
			Application::getConnection()->queryExecute(
				'DELETE FROM ' . TreeCopyJobTable::getTableName()
				. ' WHERE ID IN (' . implode(',', $withoutObjects) . ')'
			);
		}

		return ['scanned' => count($ids), 'lastId' => max($ids)];
	}

	private function queryScopedJobs(): Query
	{
		$query = TreeCopyJobTable::query();
		if ($this->jobScope !== null)
		{
			$query->where($this->jobScope);
		}

		return $query;
	}

	/**
	 * @return string[]
	 */
	private static function getFinalStatusValues(): array
	{
		return array_map(
			static fn(TreeCopyJobStatus $status): string => $status->value,
			TreeCopyJobStatus::finalCases(),
		);
	}

	/**
	 * One seek of the primary key of the accounting.
	 */
	private function hasObjects(int $jobId): bool
	{
		return (bool)TreeCopyObjectTable::query()
			->setSelect(['JOB_ID'])
			->where('JOB_ID', $jobId)
			->setLimit(1)
			->fetch()
		;
	}

	/**
	 * @param int[] $ids
	 */
	private function countOwnNotDeleted(array $ids): int
	{
		// links are told apart in the select, not in WHERE: see isOwnObject()
		$row = ObjectTable::query()
			->registerRuntimeField(new ExpressionField(
				'CNT',
				'SUM(CASE WHEN %s = %s THEN 1 ELSE 0 END)',
				['REAL_OBJECT_ID', 'ID'],
			))
			->setSelect(['CNT'])
			->whereIn('ID', $ids)
			->where('DELETED_TYPE', ObjectTable::DELETED_TYPE_NONE)
			->fetch()
		;

		return (int)($row['CNT'] ?? 0);
	}

	/**
	 * @param int[] $ids
	 * @return int[] The ids out of the tree of the folder, in the same order.
	 */
	private function leaveOutTree(array $ids, int $folderId): array
	{
		// by IX_DISK_OP_2 (OBJECT_ID, PARENT_ID), before the load: the objects of a copy are not read
		$inTree = ObjectPathTable::query()
			->setSelect(['OBJECT_ID'])
			->whereIn('OBJECT_ID', $ids)
			->where('PARENT_ID', $folderId)
			->exec()
		;
		$inTreeIds = [];
		while ($row = $inTree->fetch())
		{
			$inTreeIds[(int)$row['OBJECT_ID']] = true;
		}

		return array_values(array_filter($ids, static fn(int $id): bool => !isset($inTreeIds[$id])));
	}

	/**
	 * Rows of the path under the source after the cursor, the source itself left out, in the order of the walk.
	 *
	 * Two queries instead of one with OR: each of them is a single ordered range of IX_DISK_OP_1 on MySQL and
	 * on PostgreSQL. The order is written by hand: the ORM would add NULLS FIRST, which PostgreSQL cannot read
	 * from the index; DEPTH_LEVEL may be NULL in the schema, but the conditions leave such rows out.
	 *
	 * @return array<array{int, int}> [OBJECT_ID, DEPTH_LEVEL].
	 */
	private function readPathAfter(int $sourceId, int $depth, int $objectId, int $limit): array
	{
		$rows = [];
		// the depth 0 holds the source alone
		if ($depth > 0)
		{
			$rows = $this->queryPath($sourceId, "DEPTH_LEVEL = {$depth} AND OBJECT_ID > {$objectId}", $limit);
		}
		if (count($rows) < $limit)
		{
			array_push(
				$rows,
				...$this->queryPath($sourceId, 'DEPTH_LEVEL > ' . max($depth, 0), $limit - count($rows)),
			);
		}

		return $rows;
	}

	/**
	 * @param string $condition Built of integers alone.
	 * @return array<array{int, int}> [OBJECT_ID, DEPTH_LEVEL].
	 */
	private function queryPath(int $sourceId, string $condition, int $limit): array
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$tableName = $helper->quote(ObjectPathTable::getTableName());
		$sql = <<<SQL
			SELECT OBJECT_ID, DEPTH_LEVEL
			FROM {$tableName}
			WHERE PARENT_ID = {$sourceId} AND {$condition}
			ORDER BY DEPTH_LEVEL ASC, OBJECT_ID ASC
			SQL;

		$rows = [];
		$result = $connection->query($helper->getTopSql($sql, $limit));
		while ($row = $result->fetch())
		{
			$rows[] = [(int)$row['OBJECT_ID'], (int)$row['DEPTH_LEVEL']];
		}

		return $rows;
	}

	/**
	 * @param array<array{int, int}> $pathRows [OBJECT_ID, DEPTH_LEVEL] in the order of the walk.
	 * @param int|null $accountedJobId Job whose accounted objects are left out.
	 * @return array<array{object: BaseObject, depth: int}> The objects to copy among them, in the same order.
	 */
	private function loadObjectsToCopy(array $pathRows, ?int $excludedTreeId, ?int $accountedJobId): array
	{
		$ids = array_column($pathRows, 0);
		if ($excludedTreeId !== null)
		{
			$ids = $this->leaveOutTree($ids, $excludedTreeId);
		}
		if ($accountedJobId !== null && $ids)
		{
			// by the primary key (JOB_ID, SOURCE_OBJECT_ID), before the load: the objects handled are not read
			$accounted = $this->findTargets($accountedJobId, $ids);
			$ids = array_values(array_filter($ids, static fn(int $id): bool => !isset($accounted[$id])));
		}
		if (!$ids)
		{
			return [];
		}

		$objects = [];
		$rows = ObjectTable::query()
			->setSelect(['*'])
			->whereIn('ID', $ids)
			->where('DELETED_TYPE', ObjectTable::DELETED_TYPE_NONE)
			->exec()
		;
		while ($row = $rows->fetch())
		{
			if (self::isOwnObject($row))
			{
				$objects[(int)$row['ID']] = $row;
			}
		}

		$portion = [];
		foreach ($pathRows as [$objectId, $depth])
		{
			if (isset($objects[$objectId]))
			{
				$portion[] = ['object' => BaseObject::buildFromArray($objects[$objectId]), 'depth' => $depth];
			}
		}

		return $portion;
	}

	/**
	 * Not a link. Compared here and not by REAL_OBJECT_ID = ID in the query: next to ID IN (...) MySQL carries
	 * the list over to REAL_OBJECT_ID and weighs its indexes for every value, which costs more than the read.
	 */
	private static function isOwnObject(array $row): bool
	{
		return (int)$row['REAL_OBJECT_ID'] === (int)$row['ID'];
	}

	/**
	 * Updates the job unless it has changed its status, the phase of the status or the cursor since it was read.
	 */
	private function updateAsRead(array $job, array $fields): bool
	{
		$status = TreeCopyJobStatus::from((string)$job['STATUS']);
		$phaseField = $status === TreeCopyJobStatus::Cleaning ? 'CLEANUP_PHASE' : 'PHASE';
		$helper = Application::getConnection()->getSqlHelper();

		return $this->updateInStatus(
			(int)$job['ID'],
			$status,
			$fields,
			' AND ' . $phaseField . " = '" . $helper->forSql((string)$job[$phaseField]) . "'"
			. ' AND CURSOR_DEPTH = ' . (int)$job['CURSOR_DEPTH']
			. ' AND CURSOR_OBJECT_ID = ' . (int)$job['CURSOR_OBJECT_ID'],
		);
	}

	private function updateInStatus(int $jobId, TreeCopyJobStatus $status, array $fields, string $condition = ''): bool
	{
		$fields['TOUCHED_AT'] = new DateTime();
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$tableName = TreeCopyJobTable::getTableName();
		[$update] = $helper->prepareUpdate($tableName, $fields);

		$connection->queryExecute(
			'UPDATE ' . $helper->quote($tableName) . ' SET ' . $update
			. ' WHERE ID = ' . $jobId
			. " AND STATUS = '" . $helper->forSql($status->value) . "'"
			. $condition
		);

		return $connection->getAffectedRowsCount() > 0;
	}
}
