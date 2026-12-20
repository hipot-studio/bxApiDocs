<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Repository\Thumbnail;

use Bitrix\Disk\Internal\Entity\Thumbnail\ThumbnailQueueItem;
use Bitrix\Disk\Internal\Enum\Thumbnail\ThumbnailKind;
use Bitrix\Disk\Internal\Model\ThumbnailQueueTable;
use Bitrix\Disk\Internals\AttachedObjectTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Internals\VersionTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\FileTable;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UI\Viewer\FilePreviewTable;

/**
 * Single access point to the queue of background thumbnails. One row per b_file, enforced by the unique index:
 * adding a file that already has a row, in any status, changes nothing.
 */
class ThumbnailQueueRepository
{
	private const SELECT = [
		'ID',
		'FILE_ID',
		'OBJECT_ID',
		'KIND',
		'PRIORITY',
		'STATUS',
		'ATTEMPTS',
		'NOT_BEFORE',
		'SENT_AT',
		'ERROR_CODE',
	];

	private const ALL_STATUSES = [
		ThumbnailQueueTable::STATUS_PENDING,
		ThumbnailQueueTable::STATUS_SENT,
		ThumbnailQueueTable::STATUS_DONE,
		ThumbnailQueueTable::STATUS_FAILED,
		ThumbnailQueueTable::STATUS_DROPPED,
		ThumbnailQueueTable::STATUS_LAZY_PENDING,
		ThumbnailQueueTable::STATUS_RESUMED_PENDING,
		ThumbnailQueueTable::STATUS_RESUMED_SENT,
		ThumbnailQueueTable::STATUS_RESUMED_DONE,
		ThumbnailQueueTable::STATUS_RESUMED_FAILED,
		ThumbnailQueueTable::STATUS_RESUMED_DROPPED,
	];

	private const PRIORITIES = [
		ThumbnailQueueTable::PRIORITY_UPLOAD,
		ThumbnailQueueTable::PRIORITY_LAZY,
	];

	private const IN_CHUNK_SIZE = 500;

	/**
	 * Inserts the row unless its file already has one.
	 *
	 * @return bool whether the row was inserted
	 */
	public function add(ThumbnailQueueItem $item): bool
	{
		return $this->addMany([$item]) > 0;
	}

	/**
	 * Inserts the rows with a single statement, skipping files that already have a row. Ids are not filled.
	 *
	 * @param ThumbnailQueueItem[] $items
	 * @return int number of inserted rows
	 */
	public function addMany(array $items): int
	{
		if (empty($items))
		{
			return 0;
		}

		$connection = $this->getConnection();
		$helper = $connection->getSqlHelper();
		$now = $helper->convertToDbDateTime(new DateTime());

		$values = [];
		foreach ($items as $item)
		{
			$values[] = '(' . implode(', ', [
				(int)$item->getFileId(),
				(int)$item->getObjectId(),
				$helper->convertToDbString((string)$item->getKind()?->value),
				(int)$item->getPriority(),
				(int)($item->getStatus() ?? ThumbnailQueueTable::STATUS_PENDING),
				$item->getAttempts(),
				$helper->convertToDbDateTime($item->getNotBefore() ?? new DateTime()),
				$now,
				$now,
			]) . ')';
		}

		$sql = $helper->getInsertIgnore(
			$helper->quote(ThumbnailQueueTable::getTableName()),
			' (FILE_ID, OBJECT_ID, KIND, PRIORITY, STATUS, ATTEMPTS, NOT_BEFORE, CREATED_AT, UPDATED_AT)',
			' VALUES ' . implode(', ', $values),
		);

		$connection->queryExecute($sql);

		return (int)$connection->getAffectedRowsCount();
	}

	/**
	 * Pending rows whose time has come, the upload ones first.
	 *
	 * Every pair of a kind and a priority is read on its own with equalities on the leading columns of the index
	 * (STATUS, KIND, PRIORITY, NOT_BEFORE, ID): deferred rows of a priority and rows of a kind that is not asked for
	 * are not scanned. Resumed videos have their own bounded read. Parts merge by PRIORITY, NOT_BEFORE, ID to the limit.
	 *
	 * @param ThumbnailKind[]|null $kinds Only these kinds; null is any kind.
	 * @return ThumbnailQueueItem[]
	 */
	public function findPending(int $limit, ?array $kinds = null): array
	{
		if ($limit <= 0 || $kinds === [])
		{
			return [];
		}

		$kindValues = array_values(array_unique(array_map(
			static fn(ThumbnailKind $kind): string => $kind->value,
			$kinds ?? ThumbnailKind::cases(),
		)));
		$now = new DateTime();

		$rows = [];
		foreach (self::PRIORITIES as $priority)
		{
			// The rows of a later priority go after all the rows already found, so a full set needs none of them.
			if (count($rows) >= $limit)
			{
				break;
			}

			foreach ($kindValues as $kindValue)
			{
				$statuses = [ThumbnailQueueTable::STATUS_PENDING];
				if ($kindValue === ThumbnailKind::Video->value)
				{
					$statuses[] = ThumbnailQueueTable::STATUS_LAZY_PENDING;
					$statuses[] = ThumbnailQueueTable::STATUS_RESUMED_PENDING;
				}

				foreach ($statuses as $status)
				{
					$part = ThumbnailQueueTable::query()
						->setSelect(self::SELECT)
						->where('STATUS', $status)
						->where('KIND', $kindValue)
						->where('PRIORITY', $priority)
						->where('NOT_BEFORE', '<=', $now)
						->setOrder(['NOT_BEFORE' => 'ASC', 'ID' => 'ASC'])
						->setLimit($limit)
						->fetchAll()
					;
					array_push($rows, ...$part);
				}
			}
		}

		usort(
			$rows,
			static fn(array $left, array $right): int => [
				(int)$left['PRIORITY'],
				self::toTimestamp($left['NOT_BEFORE']),
				(int)$left['ID'],
			] <=> [
				(int)$right['PRIORITY'],
				self::toTimestamp($right['NOT_BEFORE']),
				(int)$right['ID'],
			],
		);

		return array_map($this->toItem(...), array_slice($rows, 0, $limit));
	}

	/**
	 * Whether any pending row may go now, of any kind and priority. One read by the index (STATUS, NOT_BEFORE):
	 * the pick index bounds only STATUS here, and deferred rows would be scanned every tick.
	 */
	public function hasPendingDue(DateTime $now): bool
	{
		$row = ThumbnailQueueTable::query()
			->setSelect(['ID'])
			->whereIn('STATUS', ThumbnailQueueTable::PENDING_STATUSES)
			->where('NOT_BEFORE', '<=', $now)
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}

	private static function toTimestamp(mixed $value): int
	{
		return $value instanceof DateTime ? $value->getTimestamp() : 0;
	}

	/**
	 * Commands sent since the moment, whatever has become of them after: a send spends the budget once made.
	 * Every status is listed, so the read goes by the index (STATUS, SENT_AT, KIND) rather than over the table.
	 */
	public function countSentSince(DateTime $since, ?ThumbnailKind $kind = null): int
	{
		$query = ThumbnailQueueTable::query()
			->setSelect(['CNT'])
			->registerRuntimeField('CNT', ['expression' => ['COUNT(*)'], 'data_type' => 'integer'])
			->whereIn('STATUS', self::ALL_STATUSES)
			->where('SENT_AT', '>=', $since)
		;

		if ($kind !== null)
		{
			$query->where('KIND', $kind->value);
		}

		return (int)($query->fetch()['CNT'] ?? 0);
	}

	/**
	 * Commands sent since the moment, the earlier sends of a retried row included: a retry after a failed command
	 * (a missed deadline) sends a new command and moves SENT_AT of the same row. Every attempt of a row sent within
	 * the window is taken for a send of it, so the count may only exceed the real one.
	 * The daily budget includes these earlier attempts; the short-window count keeps its existing row-based contract.
	 */
	public function countSendsSince(DateTime $since): int
	{
		$row = ThumbnailQueueTable::query()
			->setSelect(['CNT'])
			->registerRuntimeField('CNT', [
				'expression' => [
					'SUM(%s + 1 + CASE WHEN %s IN ('
						. implode(', ', ThumbnailQueueTable::RESUMED_STATUSES) . ') THEN 1 ELSE 0 END)',
					'ATTEMPTS',
					'STATUS',
				],
				'data_type' => 'integer',
			])
			->whereIn('STATUS', self::ALL_STATUSES)
			->where('SENT_AT', '>=', $since)
			->fetch()
		;

		return (int)($row['CNT'] ?? 0);
	}

	public function findByFileId(int $fileId): ?ThumbnailQueueItem
	{
		$row = ThumbnailQueueTable::query()
			->setSelect(self::SELECT)
			->where('FILE_ID', $fileId)
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? $this->toItem($row) : null;
	}

	/**
	 * File ids already queued; a showing may exclude parked and pending historical uploads it can resume.
	 *
	 * @param int[] $fileIds
	 * @return int[]
	 */
	public function findQueuedFileIds(
		array $fileIds,
		bool $includeDropped = true,
		bool $includeHistoricalUploads = true,
	): array
	{
		$fileIds = $this->normalizeIds($fileIds);
		$queued = [];
		foreach (array_chunk($fileIds, self::IN_CHUNK_SIZE) as $chunk)
		{
			$query = ThumbnailQueueTable::query()
				->setSelect(['FILE_ID'])
				->whereIn('FILE_ID', $chunk)
			;
			if (!$includeDropped)
			{
				$query->whereNotIn('STATUS', [
					ThumbnailQueueTable::STATUS_DROPPED,
					ThumbnailQueueTable::STATUS_RESUMED_DROPPED,
				]);
			}
			if (!$includeHistoricalUploads)
			{
				$video = $this->getConnection()->getSqlHelper()->convertToDbString(ThumbnailKind::Video->value);
				$query->whereExpr(
					'NOT (%s = ' . $video
					. ' AND %s = ' . ThumbnailQueueTable::PRIORITY_UPLOAD
					. ' AND %s IN (' . implode(', ', ThumbnailQueueTable::PENDING_STATUSES) . ')'
					. ' AND ' . $this->getVersionCondition('%s', '%s', false) . ')',
					['KIND', 'PRIORITY', 'STATUS', 'OBJECT_ID', 'FILE_ID'],
				);
			}
			array_push($queued, ...array_map('intval', array_column($query->fetchAll(), 'FILE_ID')));
		}

		return $queued;
	}

	/**
	 * Accepts a showing of parked or pending historical video uploads without resetting a pending delay.
	 *
	 * @param int[] $fileIds
	 * @return int number of resumed rows
	 */
	public function reactivateDroppedForLazy(array $fileIds): int
	{
		$fileIds = $this->normalizeIds($fileIds);
		if (empty($fileIds))
		{
			return 0;
		}

		$connection = $this->getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(ThumbnailQueueTable::getTableName());
		$now = $helper->convertToDbDateTime(new DateTime());
		$dropped = implode(', ', [
			ThumbnailQueueTable::STATUS_DROPPED,
			ThumbnailQueueTable::STATUS_RESUMED_DROPPED,
		]);
		$resumed = 0;
		foreach (array_chunk($fileIds, self::IN_CHUNK_SIZE) as $chunk)
		{
			$connection->queryExecute(
				'UPDATE ' . $table
				. ' SET NOT_BEFORE = CASE WHEN STATUS IN (' . $dropped . ') THEN ' . $now . ' ELSE NOT_BEFORE END'
				. ', STATUS = ' . $this->getRevivedStatusExpression()
				. ', PRIORITY = ' . ThumbnailQueueTable::PRIORITY_LAZY
				. ', UPDATED_AT = ' . $now
				. ', ERROR_CODE = NULL'
				. ' WHERE FILE_ID IN (' . implode(', ', $chunk) . ')'
				. ' AND PRIORITY = ' . ThumbnailQueueTable::PRIORITY_UPLOAD
				. ' AND KIND = ' . $helper->convertToDbString(ThumbnailKind::Video->value)
				. ' AND (STATUS IN (' . $dropped . ') OR (STATUS IN ('
				. implode(', ', ThumbnailQueueTable::PENDING_STATUSES) . ') AND '
				. $this->getVersionCondition($table . '.OBJECT_ID', $table . '.FILE_ID', false) . '))',
			);
			$resumed += (int)$connection->getAffectedRowsCount();
		}

		return $resumed;
	}

	/** Restores current video work after deletion of the head version, keeping earlier send accounting. */
	public function reactivateDroppedForCurrentVideo(int $fileId, int $objectId, DateTime $notBefore): void
	{
		$connection = $this->getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(ThumbnailQueueTable::getTableName());
		$connection->queryExecute(
			'UPDATE ' . $table
			. ' SET STATUS = ' . $this->getRevivedStatusExpression()
			. ', NOT_BEFORE = ' . $helper->convertToDbDateTime($notBefore)
			. ', UPDATED_AT = ' . $helper->convertToDbDateTime(new DateTime())
			. ', ERROR_CODE = NULL'
			. ' WHERE FILE_ID = ' . $fileId
			. ' AND OBJECT_ID = ' . $objectId
			. ' AND KIND = ' . $helper->convertToDbString(ThumbnailKind::Video->value)
			. ' AND PRIORITY = ' . ThumbnailQueueTable::PRIORITY_UPLOAD
			. ' AND STATUS IN (' . implode(', ', [
				ThumbnailQueueTable::STATUS_DROPPED,
				ThumbnailQueueTable::STATUS_RESUMED_DROPPED,
			]) . ')'
			. ' AND ' . $this->getVersionCondition($table . '.OBJECT_ID', $table . '.FILE_ID', true),
		);
	}

	/** Drops only the still-historical upload from the attempt, never a newly accepted showing or current file. */
	public function dropHistoricalUpload(ThumbnailQueueItem $item): void
	{
		if (
			$item->getKind() !== ThumbnailKind::Video
			|| $item->getPriority() !== ThumbnailQueueTable::PRIORITY_UPLOAD
			|| !in_array($item->getStatus(), ThumbnailQueueTable::PENDING_STATUSES, true)
		)
		{
			return;
		}

		$connection = $this->getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(ThumbnailQueueTable::getTableName());
		$cutoff = $helper->convertToDbDateTime((new DateTime())->add('-1 day'));
		$where = ' WHERE ID = ' . (int)$item->getId()
			. ' AND FILE_ID = ' . (int)$item->getFileId()
			. ' AND OBJECT_ID = ' . (int)$item->getObjectId()
			. ' AND KIND = ' . $helper->convertToDbString(ThumbnailKind::Video->value)
			. ' AND PRIORITY = ' . ThumbnailQueueTable::PRIORITY_UPLOAD
			. ' AND STATUS = ' . (int)$item->getStatus()
			. ' AND ' . $this->getVersionCondition($table . '.OBJECT_ID', $table . '.FILE_ID', false);
		$parkedStatus = in_array($item->getStatus(), ThumbnailQueueTable::RESUMED_STATUSES, true)
			? ThumbnailQueueTable::STATUS_RESUMED_DROPPED
			: ThumbnailQueueTable::STATUS_DROPPED;
		$connection->queryExecute(
			'UPDATE ' . $table
			. ' SET STATUS = ' . $parkedStatus
			. ', UPDATED_AT = ' . $helper->convertToDbDateTime(new DateTime())
			. $where . ' AND SENT_AT >= ' . $cutoff,
		);
		$connection->queryExecute(
			'DELETE FROM ' . $table . $where . ' AND (SENT_AT IS NULL OR SENT_AT < ' . $cutoff . ')',
		);
	}

	private function getRevivedStatusExpression(): string
	{
		return 'CASE WHEN STATUS = ' . ThumbnailQueueTable::STATUS_RESUMED_DROPPED
			. ' THEN ' . ThumbnailQueueTable::STATUS_RESUMED_PENDING
			. ' WHEN STATUS = ' . ThumbnailQueueTable::STATUS_DROPPED
			. ' OR (STATUS = ' . ThumbnailQueueTable::STATUS_PENDING . ' AND SENT_AT IS NOT NULL)'
			. ' THEN ' . ThumbnailQueueTable::STATUS_LAZY_PENDING
			. ' ELSE STATUS END';
	}

	private function getVersionCondition(string $objectId, string $fileId, bool $isCurrent): string
	{
		$table = $this->getConnection()->getSqlHelper()->quote(ObjectTable::getTableName());

		return 'EXISTS (SELECT 1 FROM ' . $table . ' thumbnail_object'
			. ' WHERE thumbnail_object.ID = ' . $objectId
			. ' AND thumbnail_object.FILE_ID ' . ($isCurrent ? '= ' : '<> ') . $fileId . ')';
	}

	/**
	 * File ids of the list that already have a thumbnail picture in b_file_preview.
	 *
	 * @param int[] $fileIds
	 * @return int[]
	 */
	public function findFileIdsWithPreviewImage(array $fileIds): array
	{
		$fileIds = $this->normalizeIds($fileIds);
		if (empty($fileIds))
		{
			return [];
		}

		$rows = FilePreviewTable::query()
			->setSelect(['FILE_ID'])
			->whereIn('FILE_ID', $fileIds)
			->where('PREVIEW_IMAGE_ID', '>', 0)
			->fetchAll()
		;

		return array_values(array_unique(array_map('intval', array_column($rows, 'FILE_ID'))));
	}

	/**
	 * Updates the row of the item, or inserts it when the item has no id yet.
	 *
	 * @throws PersistenceException
	 */
	public function save(ThumbnailQueueItem $item): void
	{
		$fields = [
			'FILE_ID' => (int)$item->getFileId(),
			'OBJECT_ID' => (int)$item->getObjectId(),
			'KIND' => (string)$item->getKind()?->value,
			'PRIORITY' => (int)$item->getPriority(),
			'STATUS' => (int)($item->getStatus() ?? ThumbnailQueueTable::STATUS_PENDING),
			'ATTEMPTS' => $item->getAttempts(),
			'NOT_BEFORE' => $item->getNotBefore() ?? new DateTime(),
			'SENT_AT' => $item->getSentAt(),
			'ERROR_CODE' => $item->getErrorCode(),
			'UPDATED_AT' => new DateTime(),
		];

		if (
			$item->getId() !== null
			&& $item->getKind() === ThumbnailKind::Video
			&& $item->getPriority() === ThumbnailQueueTable::PRIORITY_UPLOAD
		)
		{
			// A display can promote the persisted row while the sender still holds the upload item.
			$fields['PRIORITY'] = new SqlExpression(
				'CASE WHEN ?# = ?i THEN ?i ELSE ?i END',
				'PRIORITY',
				ThumbnailQueueTable::PRIORITY_LAZY,
				ThumbnailQueueTable::PRIORITY_LAZY,
				ThumbnailQueueTable::PRIORITY_UPLOAD,
			);
			if (in_array($fields['STATUS'], [ThumbnailQueueTable::STATUS_PENDING, ThumbnailQueueTable::STATUS_SENT], true))
			{
				$fields['STATUS'] = new SqlExpression(
					'CASE WHEN ?# = ?i AND ?# = ?i THEN ?i ELSE ?i END',
					'PRIORITY',
					ThumbnailQueueTable::PRIORITY_LAZY,
					'STATUS',
					ThumbnailQueueTable::STATUS_LAZY_PENDING,
					$fields['STATUS'] === ThumbnailQueueTable::STATUS_SENT
						? ThumbnailQueueTable::STATUS_RESUMED_SENT
						: ThumbnailQueueTable::STATUS_LAZY_PENDING,
					$fields['STATUS'],
				);
			}
		}

		try
		{
			$id = $item->getId();
			$result = $id === null
				? ThumbnailQueueTable::add($fields)
				: ThumbnailQueueTable::update($id, $fields);
		}
		catch (\Throwable $exception)
		{
			throw new PersistenceException(message: $exception->getMessage(), previous: $exception);
		}

		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				message: 'Unable to save thumbnail queue item',
				errors: $result->getErrorMessages(),
			);
		}

		if ($item->getId() === null)
		{
			$item->setId((int)$result->getId());
		}
	}

	public function delete(int $id): void
	{
		$this->deleteByIds([$id]);
	}

	/**
	 * Ids of the list that still have their b_file.
	 *
	 * @param int[] $fileIds
	 * @return int[]
	 */
	public function findExistingFileIds(array $fileIds): array
	{
		$fileIds = $this->normalizeIds($fileIds);
		if (empty($fileIds))
		{
			return [];
		}

		$rows = FileTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $fileIds)
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'ID'));
	}

	/**
	 * Ids of the list that still have their b_disk_object.
	 *
	 * @param int[] $objectIds
	 * @return int[]
	 */
	public function findExistingObjectIds(array $objectIds): array
	{
		$objectIds = $this->normalizeIds($objectIds);
		if (empty($objectIds))
		{
			return [];
		}

		$rows = ObjectTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $objectIds)
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'ID'));
	}

	/**
	 * Drops pending earlier versions, retaining content pinned to an attachment that still waits for its thumbnail.
	 *
	 * @return int number of dropped rows
	 */
	public function deletePendingOfObjectExcept(int $objectId, int $fileId): int
	{
		$connection = $this->getConnection();
		$helper = $connection->getSqlHelper();
		$queueTable = $helper->quote(ThumbnailQueueTable::getTableName());

		$connection->queryExecute(
			'DELETE FROM ' . $queueTable
			. ' WHERE OBJECT_ID = ' . $objectId
			. ' AND STATUS = ' . ThumbnailQueueTable::STATUS_PENDING
			. ' AND FILE_ID <> ' . $fileId
			. ' AND NOT EXISTS (SELECT 1 FROM ' . $helper->quote(AttachedObjectTable::getTableName())
			. ' direct_attachment INNER JOIN ' . $helper->quote(VersionTable::getTableName()) . ' direct_version'
			. ' ON direct_version.ID = direct_attachment.VERSION_ID'
			. ' WHERE direct_attachment.OBJECT_ID = ' . $objectId
			. ' AND direct_version.OBJECT_ID = ' . $objectId
			. ' AND direct_version.FILE_ID = ' . $queueTable . '.FILE_ID)'
			. ' AND NOT EXISTS (SELECT 1 FROM ' . $helper->quote(ObjectTable::getTableName()) . ' pinned_object'
			. ' INNER JOIN ' . $helper->quote(AttachedObjectTable::getTableName()) . ' pinned_attachment'
			. ' ON pinned_attachment.OBJECT_ID = pinned_object.ID'
			. ' INNER JOIN ' . $helper->quote(VersionTable::getTableName()) . ' pinned_version'
			. ' ON pinned_version.ID = pinned_attachment.VERSION_ID'
			. ' WHERE pinned_object.REAL_OBJECT_ID = ' . $objectId
			. ' AND pinned_version.OBJECT_ID = ' . $objectId
			. ' AND pinned_version.FILE_ID = ' . $queueTable . '.FILE_ID)',
		);

		return $connection->getAffectedRowsCount();
	}

	/**
	 * Rows sent before the moment and still waiting for their callback.
	 *
	 * @return ThumbnailQueueItem[]
	 */
	public function findSentBefore(DateTime $before, int $limit): array
	{
		if ($limit <= 0)
		{
			return [];
		}

		$rows = [];
		foreach (ThumbnailQueueTable::SENT_STATUSES as $status)
		{
			$part = ThumbnailQueueTable::query()
				->setSelect(self::SELECT)
				->where('STATUS', $status)
				->where('SENT_AT', '<', $before)
				->setOrder(['SENT_AT' => 'ASC', 'ID' => 'ASC'])
				->setLimit($limit)
				->fetchAll()
			;
			array_push($rows, ...$part);
		}

		usort(
			$rows,
			static fn(array $left, array $right): int => [self::toTimestamp($left['SENT_AT']), (int)$left['ID']]
				<=> [self::toTimestamp($right['SENT_AT']), (int)$right['ID']],
		);

		return array_map($this->toItem(...), array_slice($rows, 0, $limit));
	}

	/**
	 * Completed previews and parked uploads go after retention, by the index (STATUS, UPDATED_AT).
	 *
	 * @return int number of deleted rows
	 */
	public function deleteDoneBefore(DateTime $before, int $limit): int
	{
		if ($limit <= 0)
		{
			return 0;
		}

		$terminalStatuses = [
			ThumbnailQueueTable::STATUS_DONE,
			ThumbnailQueueTable::STATUS_DROPPED,
			ThumbnailQueueTable::STATUS_RESUMED_DONE,
			ThumbnailQueueTable::STATUS_RESUMED_DROPPED,
		];
		$rows = ThumbnailQueueTable::query()
			->setSelect(['ID'])
			->whereIn('STATUS', $terminalStatuses)
			->where('UPDATED_AT', '<', $before)
			->setLimit($limit)
			->fetchAll()
		;

		$ids = $this->normalizeIds(array_column($rows, 'ID'));
		if (empty($ids))
		{
			return 0;
		}

		$connection = $this->getConnection();
		$helper = $connection->getSqlHelper();
		$connection->queryExecute(
			'DELETE FROM ' . $helper->quote(ThumbnailQueueTable::getTableName())
			. ' WHERE ID IN (' . implode(', ', $ids) . ')'
			. ' AND STATUS IN (' . implode(', ', $terminalStatuses) . ')'
			. ' AND UPDATED_AT < ' . $helper->convertToDbDateTime($before),
		);

		return (int)$connection->getAffectedRowsCount();
	}

	/**
	 * The least and the greatest id of the queue, read off the primary key.
	 *
	 * @return array{0: int, 1: int}|null null when the queue is empty
	 */
	public function findIdBounds(): ?array
	{
		$row = ThumbnailQueueTable::query()
			->setSelect(['MIN_ID', 'MAX_ID'])
			->registerRuntimeField('MIN_ID', ['expression' => ['MIN(%s)', 'ID'], 'data_type' => 'integer'])
			->registerRuntimeField('MAX_ID', ['expression' => ['MAX(%s)', 'ID'], 'data_type' => 'integer'])
			->fetch()
		;

		$maxId = (int)($row['MAX_ID'] ?? 0);

		return $maxId > 0 ? [(int)$row['MIN_ID'], $maxId] : null;
	}

	/**
	 * Refusals are kept while their b_file lives, so the file is never queued again; the rest go.
	 * Only the rows with ids in (afterId, lastId] are looked at, so the primary key bounds the read.
	 *
	 * @return int number of deleted rows
	 */
	public function deleteFailedOfMissingFiles(int $afterId, int $lastId): int
	{
		if ($lastId <= $afterId)
		{
			return 0;
		}

		$rows = ThumbnailQueueTable::query()
			->setSelect(['ID', 'FILE_ID'])
			->where('ID', '>', $afterId)
			->where('ID', '<=', $lastId)
			->whereIn('STATUS', ThumbnailQueueTable::FAILED_STATUSES)
			->fetchAll()
		;
		if (empty($rows))
		{
			return 0;
		}

		$existingFileIds = [];
		foreach (array_chunk(array_column($rows, 'FILE_ID'), self::IN_CHUNK_SIZE) as $fileIds)
		{
			$existingFileIds += array_flip($this->findExistingFileIds($fileIds));
		}

		$ids = [];
		foreach ($rows as $row)
		{
			if (!isset($existingFileIds[(int)$row['FILE_ID']]))
			{
				$ids[] = (int)$row['ID'];
			}
		}

		$deleted = 0;
		foreach (array_chunk($ids, self::IN_CHUNK_SIZE) as $chunk)
		{
			$deleted += $this->deleteByIds($chunk);
		}

		return $deleted;
	}

	/**
	 * Deletes the rows by one query: the caller keeps the list within an IN chunk.
	 *
	 * @param int[] $ids
	 */
	public function deleteByIds(array $ids): int
	{
		$ids = $this->normalizeIds($ids);
		if (empty($ids))
		{
			return 0;
		}

		$connection = $this->getConnection();
		$connection->queryExecute(
			'DELETE FROM ' . $connection->getSqlHelper()->quote(ThumbnailQueueTable::getTableName())
			. ' WHERE ID IN (' . implode(', ', $ids) . ')',
		);

		return (int)$connection->getAffectedRowsCount();
	}

	/**
	 * @return int[]
	 */
	private function normalizeIds(array $ids): array
	{
		$ids = array_map('intval', $ids);

		return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
	}

	private function toItem(array $row): ThumbnailQueueItem
	{
		return (new ThumbnailQueueItem())
			->setId((int)$row['ID'])
			->setFileId((int)$row['FILE_ID'])
			->setObjectId((int)$row['OBJECT_ID'])
			->setKind(ThumbnailKind::tryFrom((string)$row['KIND']))
			->setPriority((int)$row['PRIORITY'])
			->setStatus((int)$row['STATUS'])
			->setAttempts((int)$row['ATTEMPTS'])
			->setNotBefore($row['NOT_BEFORE'] instanceof DateTime ? $row['NOT_BEFORE'] : null)
			->setSentAt($row['SENT_AT'] instanceof DateTime ? $row['SENT_AT'] : null)
			->setErrorCode($row['ERROR_CODE'] === null ? null : (int)$row['ERROR_CODE'])
		;
	}

	private function getConnection(): Connection
	{
		return Application::getConnection(ThumbnailQueueTable::getConnectionName());
	}
}
