<?php

namespace Bitrix\Disk\Internals\Index;

use Bitrix\Disk\Configuration;
use Bitrix\Main\Application;
use Bitrix\Main\DB\PgsqlConnection;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Fields;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;

/**
 * Class ObjectExtendedIndexTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ObjectExtendedIndex_Query query()
 * @method static EO_ObjectExtendedIndex_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ObjectExtendedIndex_Result getById($id)
 * @method static EO_ObjectExtendedIndex_Result getList(array $parameters = [])
 * @method static EO_ObjectExtendedIndex_Entity getEntity()
 * @method static \Bitrix\Disk\Internals\Index\EO_ObjectExtendedIndex createObject($setDefaultValues = true)
 * @method static \Bitrix\Disk\Internals\Index\EO_ObjectExtendedIndex_Collection createCollection()
 * @method static \Bitrix\Disk\Internals\Index\EO_ObjectExtendedIndex wakeUpObject($row)
 * @method static \Bitrix\Disk\Internals\Index\EO_ObjectExtendedIndex_Collection wakeUpCollection($rows)
 */
class ObjectExtendedIndexTable extends BaseIndexTable
{
	use AddInsertIgnoreTrait;

	public const STATUS_SHORT    = 2;
	public const STATUS_EXTENDED = 3;
	public const STATUS_BOARD_WAITING = 4;
	public const STATUS_BOARD_READY = 5;
	public const STATUS_BOARD_FAILED = 6;

	public static function getMap()
	{
		return array_merge(parent::getMap(), [
			(new Fields\EnumField('STATUS'))
				->configureValues([
					static::STATUS_SHORT,
					static::STATUS_EXTENDED,
					static::STATUS_BOARD_WAITING,
					static::STATUS_BOARD_READY,
					static::STATUS_BOARD_FAILED,
				])
				->configureDefaultValue(static::STATUS_SHORT),
		]);
	}

	public static function getTableName()
	{
		return 'b_disk_object_extended_index';
	}

	public static function getMaxIndexSize()
	{
		return Configuration::getMaxExtendedIndexSize();
	}

	public static function upsert($objectId, $searchIndex, $status = self::STATUS_SHORT)
	{
		$objectId = (int)$objectId;
		$searchIndex = trim($searchIndex);

		static::mergeOrSkip([
			'OBJECT_ID' => $objectId,
			'SEARCH_INDEX' => $searchIndex,
			'UPDATE_TIME' => new DateTime(),
			'STATUS' => $status,
		]);
	}

	public static function invalidateContentIfExists(int $objectId, string $searchIndex): void
	{
		try
		{
			static::updateBatch(
				[
					'SEARCH_INDEX' => static::limitValue(trim($searchIndex)),
					'STATUS' => self::STATUS_SHORT,
					'UPDATE_TIME' => new DateTime(),
				],
				['=OBJECT_ID' => $objectId],
			);
		}
		catch (SqlQueryException $exception)
		{
			static::logSkippedWrite($objectId, $exception);
		}
	}

	/**
	 * Writes the fields only while the row still holds the search index and the status that were read, so a value
	 * written by another process in between is not overwritten. A failed write is reported as in mergeOrSkip().
	 *
	 * @param array{SEARCH_INDEX: string, STATUS: int|string} $read The row as it was read.
	 * @return bool|null True when the row is replaced, false when it was changed in between, null when the write
	 * failed.
	 */
	public static function replaceIfUnchanged(int $objectId, array $read, array $fields): ?bool
	{
		if (array_key_exists('SEARCH_INDEX', $fields))
		{
			$fields['SEARCH_INDEX'] = static::limitValue($fields['SEARCH_INDEX']);
		}
		$expectedIndex = (string)$read['SEARCH_INDEX'];
		$expectedStatus = (int)$read['STATUS'];

		try
		{
			$connection = Application::getConnection();
			if ($connection instanceof PgsqlConnection)
			{
				return static::updateByFilterAndGetAffectedRows($fields, [
					'=OBJECT_ID' => $objectId,
					'=STATUS' => $expectedStatus,
					'=SEARCH_INDEX' => $expectedIndex,
				]) > 0;
			}

			// The hash compares the value byte by byte, whatever the collation of the column is.
			$sqlHelper = $connection->getSqlHelper();
			[$update, $binds] = $sqlHelper->prepareUpdate(static::getTableName(), $fields);
			$expectedHash = $sqlHelper->forSql(sha1($expectedIndex));
			$connection->queryExecute(
				'UPDATE ' . static::getTableName() . ' SET ' . $update
				. " WHERE OBJECT_ID = {$objectId} AND STATUS = {$expectedStatus}"
				. " AND {$sqlHelper->getSha1Function('SEARCH_INDEX')} = '{$expectedHash}'",
				$binds,
			);

			return $connection->getAffectedRowsCount() > 0;
		}
		catch (SqlQueryException $exception)
		{
			static::logSkippedWrite($objectId, $exception);

			return null;
		}
	}

	/**
	 * Replaces the search index of a row the caller holds locked in its transaction, keeping its status and
	 * UPDATE_TIME. A failed write is reported as in mergeOrSkip() and thrown, so the caller rolls back its savepoint.
	 *
	 * @throws SqlQueryException
	 */
	public static function replaceLockedSearchIndex(int $objectId, string $searchIndex): void
	{
		$connection = Application::getConnection();
		[$update, $binds] = $connection->getSqlHelper()->prepareUpdate(
			static::getTableName(),
			['SEARCH_INDEX' => static::limitValue($searchIndex)],
		);
		try
		{
			$connection->queryExecute(
				'UPDATE ' . static::getTableName() . ' SET ' . $update . " WHERE OBJECT_ID = {$objectId}",
				$binds,
			);
		}
		catch (SqlQueryException $exception)
		{
			static::logSkippedWrite($objectId, $exception);

			throw $exception;
		}
	}

	public static function markBoardWaiting(int $objectId, string $searchIndex): void
	{
		$status = static::query()
			->setSelect(['STATUS'])
			->where('OBJECT_ID', $objectId)
			->fetch()['STATUS'] ?? null
		;
		if ((int)$status === self::STATUS_BOARD_WAITING)
		{
			return;
		}

		$now = new DateTime();

		$result = static::addInsertIgnore([
			'OBJECT_ID' => $objectId,
			'SEARCH_INDEX' => $searchIndex,
			'UPDATE_TIME' => $now,
			'STATUS' => self::STATUS_BOARD_WAITING,
		]);
		if (!$result->isSuccess())
		{
			throw new SystemException('Could not mark board index as waiting: ' . implode('; ', $result->getErrorMessages()));
		}

		static::updateBatch(
			[
				'STATUS' => self::STATUS_BOARD_WAITING,
				'UPDATE_TIME' => $now,
			],
			[
				'=OBJECT_ID' => $objectId,
				'!=STATUS' => self::STATUS_BOARD_WAITING,
			],
		);
	}

	public static function changeStatus($objectId, $status)
	{
		$objectId = (int)$objectId;

		static::merge([
			'OBJECT_ID' => $objectId,
			'UPDATE_TIME' => new DateTime(),
			'STATUS' => $status,
		]);
	}

	/**
	 * @internal The caller must lock and validate the object and its waiting index in one transaction.
	 */
	public static function publishBoardIndex(int $objectId, string $searchIndex, ?array &$truncation = null): void
	{
		$truncation = null;
		$originalBytes = strlen($searchIndex);
		$limitBytes = (int)static::getMaxIndexSize();
		$searchIndex = mb_strcut($searchIndex, 0, $limitBytes, 'UTF-8');
		$result = static::update($objectId, [
			'SEARCH_INDEX' => $searchIndex,
			'STATUS' => self::STATUS_BOARD_READY,
			'UPDATE_TIME' => new DateTime(),
		]);
		if (!$result->isSuccess())
		{
			throw new SystemException('Could not publish board index.');
		}

		$indexedBytes = strlen($searchIndex);
		if ($indexedBytes < $originalBytes)
		{
			$truncation = [
				'originalBytes' => $originalBytes,
				'indexedBytes' => $indexedBytes,
				'limitBytes' => $limitBytes,
			];
		}
	}

	/**
	 * @internal The caller must lock and validate the object and its waiting index in one transaction.
	 */
	public static function markBoardIndexFailed(int $objectId): void
	{
		$result = static::update($objectId, [
			'STATUS' => self::STATUS_BOARD_FAILED,
			'UPDATE_TIME' => new DateTime(),
		]);
		if (!$result->isSuccess())
		{
			throw new SystemException('Could not mark board index as failed.');
		}
	}
}
