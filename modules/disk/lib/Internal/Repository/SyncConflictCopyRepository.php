<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Repository;

use Bitrix\Disk\Internal\Model\SyncConflictCopyTable;
use Bitrix\Main\Type\DateTime;

/**
 * Storage of the expected and linked copies of sync conflicts: a row is an expectation while COPY_ID is null
 * and a link once the copy is uploaded.
 */
final class SyncConflictCopyRepository
{
	private const IDS_PER_QUERY = 500;

	public function addExpectation(
		int $originalId,
		int $userId,
		int $folderId,
		string $baseName,
		string $extension,
	): void
	{
		SyncConflictCopyTable::add([
			'ORIGINAL_ID' => $originalId,
			'USER_ID' => $userId,
			'FOLDER_ID' => $folderId,
			'BASE_NAME' => $baseName,
			'EXTENSION' => $extension,
			'CREATE_TIME' => new DateTime(),
		]);
	}

	/**
	 * @return list<array{id: int, originalId: int, baseName: string, extension: string}> the open expectations
	 *     of the user in the folder made since the given time, the newest first
	 */
	public function findOpenExpectations(int $userId, int $folderId, DateTime $since): array
	{
		$rows = SyncConflictCopyTable::query()
			->setSelect(['ID', 'ORIGINAL_ID', 'BASE_NAME', 'EXTENSION'])
			->where('USER_ID', $userId)
			->where('FOLDER_ID', $folderId)
			->where('CREATE_TIME', '>=', $since)
			->whereNull('COPY_ID')
			->setOrder(['CREATE_TIME' => 'DESC', 'ID' => 'DESC'])
			->fetchAll()
		;

		return array_map(static fn(array $row): array => [
			'id' => (int)$row['ID'],
			'originalId' => (int)$row['ORIGINAL_ID'],
			'baseName' => (string)$row['BASE_NAME'],
			'extension' => (string)$row['EXTENSION'],
		], $rows);
	}

	/**
	 * Links the copy to the expectation unless another upload took it first.
	 */
	public function claim(int $expectationId, int $copyId): bool
	{
		$connection = SyncConflictCopyTable::getEntity()->getConnection();
		$connection->queryExecute(
			'UPDATE ' . SyncConflictCopyTable::getTableName()
			. ' SET COPY_ID = ' . $copyId
			. ' WHERE ID = ' . $expectationId . ' AND COPY_ID IS NULL'
		);

		return $connection->getAffectedRowsCount() > 0;
	}

	public function findOriginalIdByCopyId(int $copyId): ?int
	{
		$row = SyncConflictCopyTable::query()
			->setSelect(['ORIGINAL_ID'])
			->where('COPY_ID', $copyId)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return $row ? (int)$row['ORIGINAL_ID'] : null;
	}

	/**
	 * Drops the rows of the object, whether it is the copy or the original.
	 */
	public function deleteByObjectId(int $objectId): void
	{
		SyncConflictCopyTable::deleteByFilter(['=COPY_ID' => $objectId]);
		SyncConflictCopyTable::deleteByFilter(['=ORIGINAL_ID' => $objectId]);
	}

	/**
	 * Drops a portion of the expectations no copy came for until the given time.
	 *
	 * @return int how many were dropped
	 */
	public function deleteOpenExpectationsBefore(DateTime $before, int $limit): int
	{
		$ids = array_map('intval', array_column(
			SyncConflictCopyTable::query()
				->setSelect(['ID'])
				->whereNull('COPY_ID')
				->where('CREATE_TIME', '<', $before)
				->setLimit($limit)
				->fetchAll(),
			'ID',
		));
		foreach (array_chunk($ids, self::IDS_PER_QUERY) as $chunk)
		{
			// An expectation older than the window of linking can no longer be claimed, so no recheck is needed.
			SyncConflictCopyTable::deleteByFilter(['@ID' => $chunk]);
		}

		return count($ids);
	}
}
