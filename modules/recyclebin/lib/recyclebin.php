<?php

namespace Bitrix\Recyclebin;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\Application;
use Bitrix\Main\DB;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Recyclebin\Internals\Contracts\AfterRemoveListener;
use Bitrix\Recyclebin\Internals\DataStorage;
use Bitrix\Recyclebin\Internals\Entity;
use Bitrix\Recyclebin\Internals\Models\RecyclebinDataTable;
use Bitrix\Recyclebin\Internals\Models\RecyclebinFileTable;
use Bitrix\Recyclebin\Internals\Models\RecyclebinTable;
use Bitrix\Recyclebin\Internals\User;
use Bitrix\Recyclebin\Internals\Models\RecyclebinUfTable;

class Recyclebin
{
	private const IDS_CHUNK_SIZE = 500;

	public static function restore($recyclebinId, array $params = [])
	{
		$entity = self::getEntityData($recyclebinId);
		if (!$entity)
		{
			return false;
		}

		if($entity->getOwnerId() != User::getCurrentUserId() && !User::isSuper())
		{
			throw new AccessDeniedException('Access Denied');
		}

		$handler = static::getHandler($entity);

		if (!class_exists($handler))
		{
			return new Result();
		}

		$prepared = $entity->onMoveFromRecyclebin();
		if (!$prepared->isSuccess())
		{
			$entity->rollbackUserFieldsRestore();

			return $prepared;
		}

		$transactionalDiskRestore = $entity->hasOnlyDiskUserFieldsRestorePlans();
		if ($transactionalDiskRestore)
		{
			try
			{
				Application::getConnection()->startTransaction();
			}
			catch (\Throwable $exception)
			{
				$entity->rollbackUserFieldsRestore();

				throw $exception;
			}
		}

		try
		{
			$result = call_user_func([$handler, 'moveFromRecyclebin'], $entity);
		}
		catch (\Throwable $exception)
		{
			if ($transactionalDiskRestore)
			{
				self::rollbackRestoreTransaction();
			}
			$entity->rollbackUserFieldsRestore();

			throw $exception;
		}

		$canRemoveRecyclebinInternal = true;
		if (!($result instanceof Result))
		{
			$canRemoveRecyclebinInternal = (bool)$result;
		}

		if ($result instanceof Result && !$result->isSuccess())
		{
			$canRemoveRecyclebinInternal = false;
		}

		if (!$canRemoveRecyclebinInternal)
		{
			if ($transactionalDiskRestore)
			{
				self::rollbackRestoreTransaction();
			}
			$entity->rollbackUserFieldsRestore();

			return $result;
		}

		$committed = $entity->commitUserFieldsRestore();
		if (!$committed->isSuccess())
		{
			if ($transactionalDiskRestore)
			{
				self::rollbackRestoreTransaction();
				$entity->rollbackUserFieldsRestore();
			}
			return $committed;
		}

		$removed = self::removeRecyclebinInternal($recyclebinId);
		if ($transactionalDiskRestore)
		{
			if (!$removed)
			{
				self::rollbackRestoreTransaction();
				$entity->rollbackUserFieldsRestore();

				return (new Result())->addError(new Error(
					'Could not finalize CRM Disk rich text restore.',
					'RECYCLEBIN_RTF_RESTORE_FINALIZE_FAILED',
				));
			}
			Application::getConnection()->commitTransaction();
		}

		return $result;
	}

	private static function rollbackRestoreTransaction(): void
	{
		try
		{
			Application::getConnection()->rollbackTransaction();
		}
		catch (DB\TransactionException $exception)
		{
			if ($exception->getMessage() !== 'Nested rollbacks are unsupported.')
			{
				throw $exception;
			}
		}
	}

	public static function getEntityData($recyclebinId)
	{
		try
		{
			$recyclebin = RecyclebinTable::getById($recyclebinId)->fetch();

			$data = [];
			$files = [];
			$userFields = [];

			if ($recyclebin)
			{
				$recyclebinData = DataStorage::getRows([(int)$recyclebinId]);
				if ($recyclebinData)
				{
					foreach ($recyclebinData as $action => $value)
					{
						$data[$action] = $value;
					}
				}

				$recyclebinFiles = RecyclebinFileTable::getList(['filter' => ['=RECYCLEBIN_ID' => $recyclebinId]])->fetchAll();
				if ($recyclebinFiles)
				{
					foreach ($recyclebinFiles as $storage)
					{
						unset($storage['ID'], $storage['RECYCLEBIN_ID']);

						$files[$storage['FILE_ID']] = $storage;
					}
				}

				$userFields = RecyclebinUfTable::getList([
					'filter' => [
						'=RECYCLEBIN_ID' => $recyclebinId,
					],
					'select' => [
						'UF_ENTITY_ID',
						'DATA',
					],
				])->fetch() ?: [];
			}

			$entity = new Entity($recyclebin['ENTITY_ID'], $recyclebin['ENTITY_TYPE'], $recyclebin['MODULE_ID']);
			$entity->setId($recyclebinId);
			if(isset($recyclebin['NAME']))
			{
				$entity->setTitle($recyclebin['NAME']);
			}
			$entity->setData($data);
			$entity->setFiles($files);
			$entity->setOwnerId($recyclebin['USER_ID']);
			$entity->setDateTime($recyclebin['TIMESTAMP']);

			if ($userFields['UF_ENTITY_ID'] ?? null)
			{
				$entity->setUserFieldEntityId($userFields['UF_ENTITY_ID']);
				$entity->setUserFieldsValues($userFields['DATA']);
			}

			return $entity;
		}
		catch (\Exception $e)
		{
		}

		return false;
	}

	public static function isRecordPresent(int $recyclebinId): bool
	{
		return $recyclebinId > 0 && RecyclebinTable::getById($recyclebinId)->fetch() !== false;
	}

	/**
	 * Yields the payload of the action of each record whatever the format it is stored in.
	 * The payload is the serialized string the owner module saved; the owner handles deserialization.
	 * Access rights are not checked, as in getEntityData().
	 *
	 * The legacy filter only strips tilde keys in arrays and does not inspect object properties.
	 *
	 * The payloads are unpacked one by one and read from the database in portions limited by the stored
	 * bytes, so the caller holds as much of them as it keeps; iterator_to_array() is for a record or a few.
	 *
	 * @param int[] $recyclebinIds
	 *
	 * @return \Generator<int, string> Payloads by record id, each record once; a record without the action
	 *     is left out.
	 */
	public static function getPayloads(array $recyclebinIds, string $action): \Generator
	{
		$yieldedIds = [];
		foreach (DataStorage::iterateRows($recyclebinIds, $action) as $row)
		{
			// the first row of the action is the one setPayload() replaces
			$recyclebinId = (int)$row['RECYCLEBIN_ID'];
			if (isset($yieldedIds[$recyclebinId]))
			{
				continue;
			}

			$yieldedIds[$recyclebinId] = true;

			yield $recyclebinId => $row['DATA'];
		}
	}

	/**
	 * Replaces the payload of the action of the record or adds it when the record has none.
	 * The payload is a serialized string. Access rights are not checked, as in getEntityData().
	 */
	public static function setPayload(int $recyclebinId, string $action, string $payload): Result
	{
		return DataStorage::set($recyclebinId, $action, $payload);
	}

	protected static function getHandler(Entity $entity)
	{
		$modules = self::getAvailableModules();
		$module = $modules[$entity->getModuleId()];
		$entityData = $module['LIST'][$entity->getEntityType()];

		return $entityData['HANDLER'];
	}

	/**
	 * @return array
	 */
	public static function getAdditionalData(): array
	{
		$additionalData = [];

		$event = new Event("recyclebin", "onAdditionalDataRequest");
		$event->send();

		if ($event->getResults())
		{
			foreach ($event->getResults() as $eventResult)
			{
				if ($eventResult->getType() === EventResult::SUCCESS)
				{
					$params = $eventResult->getParameters();
					if (empty($params) || !isset($params['ADDITIONAL_DATA']) || empty($params['ADDITIONAL_DATA']))
					{
						continue;
					}

					$moduleId = $eventResult->getModuleId();
					$additionalData[$moduleId] = $params;
				}
			}
		}

		return $additionalData;
	}

	public static function getAvailableModules()
	{
		static $list = null;

		if (!$list)
		{
			$event = new Event("recyclebin", "OnModuleSurvey");
			$event->send();
			if ($event->getResults())
			{
				foreach ($event->getResults() as $eventResult)
				{
					if ($eventResult->getType() == EventResult::SUCCESS)
					{
						$params = $eventResult->getParameters();
						if (empty($params) || !isset($params['LIST']) || empty($params['LIST']))
						{
							continue;
						}

						$moduleId = $eventResult->getModuleId();

						$list[$moduleId] = $params;
					}
				}
			}
		}

		return $list;
	}

	/**
	 * @return bool Whether the record has been deleted.
	 */
	private static function removeRecyclebinInternal($recyclebinId): bool
	{
		try
		{
			if (!RecyclebinTable::delete($recyclebinId)->isSuccess())
			{
				return false;
			}

			RecyclebinDataTable::deleteByRecyclebinId($recyclebinId);
			RecyclebinFileTable::deleteByRecyclebinId($recyclebinId);
			RecyclebinUfTable::deleteByRecyclebinId($recyclebinId);

			return true;
		}
		catch (\Exception $e)
		{
			return false;
		}
	}

	/**
	 * The record is gone, so whatever the listener does, the removal stands.
	 */
	private static function notifyAfterRemove(string $handler, Entity $entity): void
	{
		if (!is_subclass_of($handler, AfterRemoveListener::class))
		{
			return;
		}

		try
		{
			$handler::onAfterRemoveFromRecyclebin($entity);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	public static function remove($recyclebinId, array $params = [])
	{
		$entity = self::getEntityData($recyclebinId);
		if (!$entity)
		{
			return false;
		}
		if (
			!User::isSuper()
			&& !User::isAdmin()
			&& empty($params['skipAdminRightsCheck'])
		)
		{
			throw new AccessDeniedException('Access Denied');
		}

		$handler = static::getHandler($entity);

		if (!class_exists($handler))
		{
			return new Result();
		}

		$cleanup = $entity->onRemoveFromRecyclebin();
		if (!$cleanup->isSuccess())
		{
			return $cleanup;
		}

		$result = call_user_func([$handler, 'removeFromRecyclebin'], $entity, $params);

		$canRemoveRecyclebinInternal = true;
		if (!($result instanceof Result))
		{
			$canRemoveRecyclebinInternal = (bool)$result;
		}

		if ($result instanceof Result && !$result->isSuccess())
		{
			$canRemoveRecyclebinInternal = false;
		}

		if ($canRemoveRecyclebinInternal)
		{
			$diskCleanup = $entity->commitDiskUserFieldsErase();
			if (!$diskCleanup->isSuccess())
			{
				return $diskCleanup;
			}
			if (self::removeRecyclebinInternal($recyclebinId))
			{
				self::notifyAfterRemove($handler, $entity);
			}
		}

		return $result;
	}

	public static function preview($recyclebinId, array $params = [])
	{
		return false;
	}

	public static function findId($moduleId, $entityType, $entityId)
	{
		$fields = RecyclebinTable::getRow(
			[
				'filter' => [ '=MODULE_ID' => $moduleId, '=ENTITY_TYPE' => $entityType, '=ENTITY_ID' => $entityId ],
				'select' => [ 'ID' ]
			]
		);
		return is_array($fields) ? (int)$fields['ID'] : 0;
	}

	/**
	 * Records of the module and type that hold the entities. Access rights are not checked:
	 * the caller checks them.
	 *
	 * @param array<int|string> $entityIds
	 *
	 * @return array<int, string> Entity ids by record id, in the order of the records; an entity may have
	 *     several records.
	 */
	public static function findIds(string $moduleId, string $entityType, array $entityIds): array
	{
		$entityIds = array_filter(
			array_map(static fn (mixed $id): string => is_scalar($id) ? (string)$id : '', $entityIds),
			static fn (string $id): bool => $id !== '',
		);

		$result = [];
		foreach (array_chunk(array_unique($entityIds), self::IDS_CHUNK_SIZE) as $chunk)
		{
			$result += self::fetchEntityIds(
				self::queryRecords($moduleId, $entityType)->whereIn('ENTITY_ID', $chunk),
			);
		}
		ksort($result);

		return $result;
	}

	/**
	 * The records among the given ones that exist and belong to the module and type. Access rights are not
	 * checked: the caller checks them.
	 *
	 * @param int[] $recyclebinIds
	 *
	 * @return array<int, string> Entity ids by record id, in the order of the records.
	 */
	public static function getEntityIds(string $moduleId, string $entityType, array $recyclebinIds): array
	{
		$recyclebinIds = array_filter(
			array_map(static fn (mixed $id): int => is_scalar($id) ? (int)$id : 0, $recyclebinIds),
			static fn (int $id): bool => $id > 0,
		);

		$result = [];
		foreach (array_chunk(array_unique($recyclebinIds), self::IDS_CHUNK_SIZE) as $chunk)
		{
			$result += self::fetchEntityIds(
				self::queryRecords($moduleId, $entityType)->whereIn('ID', $chunk),
			);
		}
		ksort($result);

		return $result;
	}

	/**
	 * A portion of the records of the module and type with ids greater than the given one, for a walk
	 * over the records by their ids. Access rights are not checked: the caller checks them.
	 *
	 * The records are queried by type alone, which the index of the type and id serves, and the module is
	 * told apart here: a portion that holds records of another module is filled up from the next ones, so
	 * the answer is shorter than the limit only at the end of the records.
	 *
	 * @return array<int, string> Entity ids by record id, in the order of the records.
	 */
	public static function getEntityIdsAfter(string $moduleId, string $entityType, int $afterId, int $limit): array
	{
		if ($limit <= 0)
		{
			return [];
		}

		$result = [];
		do
		{
			$rows = self::selectRecordsOfType($entityType, true, $afterId, $limit);

			$count = 0;
			while ($row = $rows->fetch())
			{
				$count++;
				$afterId = (int)$row['ID'];
				if ($row['MODULE_ID'] !== $moduleId)
				{
					continue;
				}

				$result[$afterId] = (string)$row['ENTITY_ID'];
				if (count($result) === $limit)
				{
					return $result;
				}
			}
		}
		while ($count === $limit);

		return $result;
	}

	/**
	 * The id of the last record of the module and type, 0 when there is none. Counting the records may take
	 * long, so a walk over them tells its progress by ids.
	 *
	 * The records are queried by type alone, as in getEntityIdsAfter(), from the last one back: a type
	 * belongs to one module in practice, so the first record answers.
	 */
	public static function getMaxId(string $moduleId, string $entityType): int
	{
		$beforeId = null;
		$limit = 1;
		do
		{
			$rows = self::selectRecordsOfType($entityType, false, $beforeId, $limit);
			$count = 0;
			while ($row = $rows->fetch())
			{
				$count++;
				$beforeId = (int)$row['ID'];
				if ($row['MODULE_ID'] === $moduleId)
				{
					return $beforeId;
				}
			}

			$isPortionFull = $count === $limit;
			$limit = min($limit * 10, self::IDS_CHUNK_SIZE);
		}
		while ($isPortionFull);

		return 0;
	}

	/**
	 * The records of the type past the given id: by ascending ids after it, or by descending ids before it.
	 *
	 * @param int|null $boundaryId Null for no bound.
	 */
	private static function selectRecordsOfType(
		string $entityType,
		bool $isAscending,
		?int $boundaryId,
		int $limit,
	): DB\Result
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		// Raw SQL: the ORM adds NULLS FIRST/LAST to ORDER BY on PostgreSQL, so the index order is not used.
		// Return to the ORM query after task 759089.
		$sql = 'SELECT ID, MODULE_ID, ENTITY_ID FROM ' . $sqlHelper->quote(RecyclebinTable::getTableName())
			. " WHERE ENTITY_TYPE = '" . $sqlHelper->forSql($entityType) . "'"
		;
		if ($boundaryId !== null)
		{
			$sql .= ' AND ID ' . ($isAscending ? '>' : '<') . ' ' . $boundaryId;
		}
		$sql .= ' ORDER BY ID ' . ($isAscending ? 'ASC' : 'DESC');

		return $connection->query($sqlHelper->getTopSql($sql, $limit));
	}

	private static function queryRecords(string $moduleId, string $entityType): Query
	{
		return RecyclebinTable::query()
			->setSelect(['ID', 'ENTITY_ID'])
			->where('MODULE_ID', $moduleId)
			->where('ENTITY_TYPE', $entityType)
			->setOrder(['ID' => 'ASC'])
		;
	}

	/**
	 * @return array<int, string>
	 */
	private static function fetchEntityIds(Query $query): array
	{
		$result = [];
		$rows = $query->exec();
		while ($row = $rows->fetch())
		{
			$result[(int)$row['ID']] = (string)$row['ENTITY_ID'];
		}

		return $result;
	}
}
