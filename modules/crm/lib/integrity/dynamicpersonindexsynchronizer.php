<?php

namespace Bitrix\Crm\Integrity;

use Bitrix\Crm\Feature\SmartProcessPerson;
use Bitrix\Crm\Integrity\CriterionRegistrar\Data;
use Bitrix\Crm\Item;
use Bitrix\Crm\Model\Dynamic\MultifieldsSchema;
use Bitrix\Crm\Model\Dynamic\Type;
use Bitrix\Crm\Model\Dynamic\TypeTable;
use Bitrix\Crm\Service\Factory\Dynamic;
use Bitrix\Main\Application;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\InvalidOperationException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;

Loc::loadMessages(__FILE__);

final class DynamicPersonIndexSynchronizer extends CriterionRegistrar
{
	public const LOCK_TIMEOUT = 5;
	public const ERROR_LOCK = 'CRM_DYNAMIC_PERSON_INDEX_LOCK';
	public const ERROR_SYNC = 'CRM_DYNAMIC_PERSON_INDEX_SYNC';
	private const MAX_BATCH_SIZE = 100;

	private static ?int $lockedEntityTypeId = null;
	private static ?Connection $lockConnection = null;
	private static bool $indexReadConnectionReady = false;

	/**
	 * The callback may validate a rebuild generation and synchronize items without reacquiring the lock.
	 * It must return a failed Result when its work must be retried.
	 */
	public static function withTypeLock(int $entityTypeId, callable $callback): Result
	{
		if (!\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
		{
			return (new Result())->addError(self::createError(self::ERROR_SYNC));
		}

		if (self::$lockedEntityTypeId === $entityTypeId)
		{
			return $callback();
		}

		// MySQL 5.6 releases the previous named lock when another one is acquired on the same connection.
		if (self::$lockedEntityTypeId !== null)
		{
			return (new Result())->addError(self::createError(self::ERROR_LOCK));
		}

		$connection = null;
		$lockName = 'crm_dynamic_person_index_' . $entityTypeId;
		try
		{
			$connection = self::getLockConnection();
			if ($connection === self::$lockConnection)
			{
				// Connect before the native MySQL lock temporarily changes the application's master-only mode.
				$connection->getResource();
			}
			$locked = $connection->lock($lockName, self::LOCK_TIMEOUT);
		}
		catch (SystemException)
		{
			self::discardLockConnection($connection);

			return (new Result())->addError(self::createError(self::ERROR_LOCK));
		}
		if (!$locked)
		{
			return (new Result())->addError(self::createError(self::ERROR_LOCK));
		}

		$result = new Result();
		self::$lockedEntityTypeId = $entityTypeId;
		try
		{
			$result = self::runLockedCallback($connection, $callback);
		}
		finally
		{
			$released = false;
			try
			{
				$released = $connection->unlock($lockName);
				if (!$released)
				{
					$result->addError(self::createError(self::ERROR_LOCK));
				}
			}
			catch (SystemException)
			{
				$result->addError(self::createError(self::ERROR_LOCK));
			}
			finally
			{
				if (!$released)
				{
					self::discardLockConnection($connection);
				}
				self::$lockedEntityTypeId = null;
			}
		}

		return $result;
	}

	private static function runLockedCallback(Connection $connection, callable $callback): Result
	{
		if ($connection->getType() !== 'pgsql')
		{
			return $callback();
		}

		// A PostgreSQL SQL failure must be rolled back before releasing the session advisory lock.
		$connection->startTransaction();
		try
		{
			$result = $callback();
		}
		catch (\Throwable $throwable)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (\Throwable)
			{
				// Cleanup must preserve the original callback failure.
			}

			throw $throwable;
		}
		$connection->commitTransaction();

		return $result;
	}

	private static function getLockConnection(): Connection
	{
		$default = Application::getConnection();
		if ($default->getType() !== 'mysql')
		{
			// PostgreSQL advisory locks retain other locks on the session; pg_connect clones can share it.
			return $default;
		}

		if (self::$lockConnection === null)
		{
			self::$lockConnection = (new ConnectionPool())->cloneConnection(
				ConnectionPool::DEFAULT_CONNECTION_NAME,
				'crm_dynamic_person_index',
				['options' => Connection::DEFERRED],
			);
		}

		return self::$lockConnection;
	}

	private static function discardLockConnection(?Connection $connection): void
	{
		if ($connection === null || $connection !== self::$lockConnection)
		{
			return;
		}

		self::$lockConnection = null;
		self::$indexReadConnectionReady = false;
		try
		{
			$connection->disconnect();
		}
		catch (\Throwable)
		{
			// The lock failure is already reported; an unusable owned connection must never be reused.
		}
	}

	/**
	 * Current shared type reads let independent saves proceed and keep mode changes behind their commit.
	 * A normal failed Result preserves completed writes; an outer transaction decides whether to roll back.
	 */
	public static function withTypeReadLock(int $entityTypeId, callable $callback): Result
	{
		if (!\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
		{
			return (new Result())->addError(self::createError(self::ERROR_SYNC));
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$query = TypeTable::query()->setSelect(['*'])->where('ENTITY_TYPE_ID', $entityTypeId);
			$lock = $connection->getType() === 'mysql' ? 'LOCK IN SHARE MODE' : 'FOR SHARE';
			$type = self::readCurrent($query, $lock)->fetchObject();
			$result = $callback($type);
		}
		catch (\Throwable $throwable)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (\Throwable)
			{
				// A deadlock may already have rolled back the transaction and removed its savepoints.
			}

			throw $throwable;
		}
		$connection->commitTransaction();

		return $result;
	}

	private static function readCurrent(ORM\Query\Query $query, string $lock = 'FOR UPDATE'): ORM\Query\Result
	{
		$connection = Application::getConnection();
		$connection->getResource();
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$rows = $connection->query($query->getQuery(true) . ' ' . $lock);
			$rows->setReplacedAliases($query->getReplacedAliases());

			return new ORM\Query\Result($query, $rows);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public static function synchronizeItem(int $entityTypeId, int $entityId): Result
	{
		if ($entityId <= 0)
		{
			return (new Result())->addError(self::createError(self::ERROR_SYNC));
		}

		return self::withTypeReadLock($entityTypeId, static function (?Type $type) use ($entityTypeId, $entityId): Result {
			$fields = null;
			if (self::canReadItems($type))
			{
				$dataClass = (new Dynamic($type))->getDataClass();
				$fields = self::readCurrent($dataClass::query()
					->setSelect(self::itemFields())
					->where('ID', $entityId))
					->fetch()
				;
			}
			$index = self::readIndex($entityTypeId, [$entityId]);

			return self::synchronizeFields(
				$entityTypeId,
				$entityId,
				$type?->getIsPersonEnabled() ? ($fields ?: null) : null,
				$index[$entityId],
			);
		});
	}

	/**
	 * Synchronizes one current, locked keyset portion. The caller owns the type and generation boundaries.
	 */
	public static function synchronizeItems(Type $type, int $cursor, int $limit): Result
	{
		$entityTypeId = $type->getEntityTypeId();
		if (!self::canReadItems($type) || $limit <= 0)
		{
			return (new Result())->addError(self::createError(self::ERROR_SYNC));
		}

		$dataClass = (new Dynamic($type))->getDataClass();
		$rows = self::readCurrent($dataClass::query()
			->setSelect(self::itemFields())
			->where('ID', '>', $cursor)
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit))
			->fetchAll()
		;
		$result = new Result();
		if (!$rows)
		{
			return $result->setData(['cursor' => $cursor, 'count' => 0]);
		}

		$fieldsById = array_column($rows, null, 'ID');
		$ids = array_map('intval', array_keys($fieldsById));
		$index = self::readIndex($entityTypeId, $ids);
		foreach ($fieldsById as $entityId => $fields)
		{
			$synchronized = self::synchronizeFields(
				$entityTypeId,
				(int)$entityId,
				$type->getIsPersonEnabled() ? $fields : null,
				$index[$entityId],
			);
			if (!$synchronized->isSuccess())
			{
				$result->addErrors($synchronized->getErrors());

				break;
			}
			$cursor = (int)$entityId;
		}

		// ORM callbacks on this same connection can change a later locked item in the portion.
		$currentRows = self::readCurrent($dataClass::query()
			->setSelect(self::itemFields())
			->whereIn('ID', $ids))
			->fetchAll()
		;
		$currentFields = array_column($currentRows, null, 'ID');
		$changed = [];
		foreach ($fieldsById as $entityId => $fields)
		{
			if (!isset($currentFields[$entityId]) || $currentFields[$entityId] !== $fields)
			{
				$changed[] = (int)$entityId;
			}
		}
		if ($changed)
		{
			$currentIndex = self::readIndex($entityTypeId, $changed);
			foreach ($changed as $entityId)
			{
				$synchronized = self::synchronizeFields(
					$entityTypeId,
					$entityId,
					$type->getIsPersonEnabled() ? ($currentFields[$entityId] ?? null) : null,
					$currentIndex[$entityId],
				);
				$result->addErrors($synchronized->getErrors());
			}
		}

		return $result->setData(['cursor' => $cursor, 'count' => count($rows)]);
	}

	private static function canReadItems(?Type $type): bool
	{
		return $type !== null
			&& $type->get('IS_INITIALIZED')
			&& MultifieldsSchema::getInstance()->isPersonReady($type->getEntityTypeId());
	}

	private static function itemFields(): array
	{
		return ['ID', Item::FIELD_NAME_LAST_NAME, Item::FIELD_NAME_NAME, Item::FIELD_NAME_SECOND_NAME];
	}

	private static function readIndexQuery(ORM\Query\Query $query, bool $current = true): ORM\Query\Result
	{
		if (Application::getConnection()->getType() !== 'mysql')
		{
			return self::readCurrent($query, $current ? 'FOR UPDATE' : '');
		}

		$connection = self::getLockConnection();
		try
		{
			$connection->getResource();
			$pool = Application::getInstance()->getConnectionPool();
			$pool->useMasterOnly(true);
			try
			{
				if (!self::$indexReadConnectionReady)
				{
					// The item row on DEFAULT protects these reads, including that session's uncommitted writes.
					$connection->queryExecute('SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');
					self::$indexReadConnectionReady = true;
				}
				$rows = $connection->query($query->getQuery(true));
				$rows->setReplacedAliases($query->getReplacedAliases());

				return new ORM\Query\Result($query, $rows);
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
		}
		catch (\Throwable $throwable)
		{
			self::discardLockConnection($connection);

			throw $throwable;
		}
	}

	private static function readIndex(int $entityTypeId, array $entityIds): array
	{
		$index = array_fill_keys($entityIds, ['codes' => [], 'hashes' => []]);
		$codes = self::readIndexQuery(DuplicatePersonMatchCodeTable::query()
			->setSelect(['ID', 'ENTITY_ID', 'LAST_NAME', 'NAME', 'SECOND_NAME'])
			->where('ENTITY_TYPE_ID', $entityTypeId)
			->whereIn('ENTITY_ID', $entityIds))
		;
		while ($code = $codes->fetch())
		{
			$index[(int)$code['ENTITY_ID']]['codes'][] = $code;
		}
		$hashes = self::readIndexQuery(Entity\DuplicateEntityMatchHashTable::query()
			->setSelect(['ENTITY_ID', 'MATCH_HASH', 'SCOPE', 'IS_PRIMARY'])
			->where('ENTITY_TYPE_ID', $entityTypeId)
			->where('TYPE_ID', DuplicateIndexType::PERSON)
			->whereIn('ENTITY_ID', $entityIds))
		;
		while ($hash = $hashes->fetch())
		{
			$index[(int)$hash['ENTITY_ID']]['hashes'][] = $hash;
		}

		return $index;
	}

	/**
	 * Selects a bounded cleanup page before locking its items, then deletes only keys still present.
	 * The caller owns the current type and generation boundaries.
	 */
	public static function clearIndexBatch(Type $type, string $phase, int $cursor, int $limit): Result
	{
		if ($limit <= 0 || !in_array($phase, ['codes', 'hashes'], true))
		{
			return (new Result())->addError(self::createError(self::ERROR_SYNC));
		}
		$entityTypeId = $type->getEntityTypeId();
		$limit = min($limit, self::MAX_BATCH_SIZE);
		if ($phase === 'codes')
		{
			$query = DuplicatePersonMatchCodeTable::query()
				->setSelect(['ID', 'ENTITY_ID'])
				->where('ENTITY_TYPE_ID', $entityTypeId)
				->where('ID', '>', $cursor)
				->setOrder(['ID' => 'ASC'])
				->setLimit($limit)
			;
			$cursorField = 'ID';
		}
		else
		{
			$query = Entity\DuplicateEntityMatchHashTable::query()
				->setSelect(['ENTITY_ID', 'MATCH_HASH', 'SCOPE'])
				->where('ENTITY_TYPE_ID', $entityTypeId)
				->where('TYPE_ID', DuplicateIndexType::PERSON)
				->where('ENTITY_ID', '>', $cursor)
				->setOrder(['ENTITY_ID' => 'ASC'])
				->setLimit($limit)
			;
			$cursorField = 'ENTITY_ID';
		}
		$page = self::readIndexQuery($query, false)->fetchAll();
		$result = new Result();
		if (!$page)
		{
			return $result->setData(['cursor' => $cursor, 'count' => 0]);
		}
		$cursor = (int)max(array_column($page, $cursorField));
		$entityIds = array_values(array_unique(array_map('intval', array_column($page, 'ENTITY_ID'))));
		sort($entityIds, SORT_NUMERIC);
		$dataClass = (new Dynamic($type))->getDataClass();
		self::readCurrent($dataClass::query()
			->setSelect(['ID'])
			->whereIn('ID', $entityIds)
			->setOrder(['ID' => 'ASC']))
			->fetchAll()
		;
		$index = self::readIndex($entityTypeId, $entityIds);
		$clearedEntities = [];
		foreach ($page as $candidate)
		{
			$entityId = (int)$candidate['ENTITY_ID'];
			if ($phase === 'codes')
			{
				foreach ($index[$entityId]['codes'] as $code)
				{
					if ((int)$code['ID'] === (int)$candidate['ID'])
					{
						$deleted = DuplicatePersonMatchCodeTable::delete($code['ID']);
						if (!$deleted->isSuccess())
						{
							return $deleted;
						}

						break;
					}
				}
			}
			elseif (!isset($clearedEntities[$entityId]))
			{
				// The physical page may end within one entity's hashes; finish that entity before advancing it.
				foreach ($index[$entityId]['hashes'] as $hash)
				{
					self::deleteHash($entityTypeId, $entityId, $hash);
				}
				$clearedEntities[$entityId] = true;
			}
		}

		return $result->setData(['cursor' => $cursor, 'count' => count($page)]);
	}

	public static function removeType(int $entityTypeId): Result
	{
		return self::withTypeLock($entityTypeId, static function () use ($entityTypeId): Result {
			$connection = Application::getConnection();
			$connection->queryExecute(
				'DELETE FROM ' . DuplicatePersonMatchCodeTable::getTableName()
				. ' WHERE ENTITY_TYPE_ID = ' . $entityTypeId,
			);
			Entity\DuplicateEntityMatchHashTable::deleteByFilter([
				'ENTITY_TYPE_ID' => $entityTypeId,
				'TYPE_ID' => DuplicateIndexType::PERSON,
			]);

			return new Result();
		});
	}

	public static function removeItem(int $entityTypeId, int $entityId): Result
	{
		if ($entityId <= 0)
		{
			return (new Result())->addError(self::createError(self::ERROR_SYNC));
		}

		return self::withTypeReadLock($entityTypeId, static function (?Type $type) use ($entityTypeId, $entityId): Result {
			if (self::canReadItems($type))
			{
				$dataClass = (new Dynamic($type))->getDataClass();
				self::readCurrent($dataClass::query()->setSelect(['ID'])->where('ID', $entityId))->fetch();
			}
			$index = self::readIndex($entityTypeId, [$entityId]);

			return self::synchronizeFields($entityTypeId, $entityId, null, $index[$entityId]);
		});
	}

	private static function synchronizeFields(
		int $entityTypeId,
		int $entityId,
		?array $fields,
		array $index,
	): Result
	{
		$matches = [];
		if ($fields !== null)
		{
			foreach ([Item::FIELD_NAME_LAST_NAME, Item::FIELD_NAME_NAME, Item::FIELD_NAME_SECOND_NAME] as $fieldName)
			{
				$matches[$fieldName] = DuplicatePersonCriterion::prepareCode((string)$fields[$fieldName]);
			}
			if ($matches[Item::FIELD_NAME_LAST_NAME] === '')
			{
				$matches = [];
			}
		}
		$hashes = DuplicatePersonCriterion::prepareMatchHashes($matches);
		if (self::isCurrentIndex($matches, $hashes, $index))
		{
			return new Result();
		}

		foreach ($index['codes'] as $code)
		{
			$result = DuplicatePersonMatchCodeTable::delete($code['ID']);
			if (!$result->isSuccess())
			{
				return $result;
			}
		}
		foreach ($index['hashes'] as $hash)
		{
			self::deleteHash($entityTypeId, $entityId, $hash);
		}
		if (!$matches)
		{
			return new Result();
		}

		$result = DuplicatePersonMatchCodeTable::add($matches + [
			'ENTITY_TYPE_ID' => $entityTypeId,
			'ENTITY_ID' => $entityId,
		]);
		if (!$result->isSuccess())
		{
			return $result;
		}
		foreach ($hashes as $hash => $primary)
		{
			DuplicateEntityMatchHash::register($entityTypeId, $entityId, DuplicateIndexType::PERSON, $hash, $primary);
		}

		return $result;
	}

	private static function deleteHash(int $entityTypeId, int $entityId, array $hash): void
	{
		$table = Entity\DuplicateEntityMatchHashTable::getTableName();
		$where = ORM\Query\Query::buildFilterSql(Entity\DuplicateEntityMatchHashTable::getEntity(), [
			'=ENTITY_ID' => $entityId,
			'=ENTITY_TYPE_ID' => $entityTypeId,
			'=TYPE_ID' => DuplicateIndexType::PERSON,
			'=MATCH_HASH' => $hash['MATCH_HASH'],
			'=SCOPE' => $hash['SCOPE'],
		]);
		Application::getConnection()->queryExecute('DELETE FROM ' . $table . ' WHERE ' . $where);
	}

	private static function isCurrentIndex(array $matches, array $hashes, array $index): bool
	{
		if (!$matches)
		{
			return !$index['codes'] && !$index['hashes'];
		}
		if (count($index['codes']) !== 1 || count($index['hashes']) !== count($hashes))
		{
			return false;
		}
		$code = $index['codes'][0];
		foreach ($matches as $fieldName => $value)
		{
			if ((string)$code[$fieldName] !== $value)
			{
				return false;
			}
		}
		foreach ($index['hashes'] as $hash)
		{
			$primary = $hash['IS_PRIMARY'] === true || $hash['IS_PRIMARY'] === 'Y';
			if (
				(string)$hash['SCOPE'] !== ''
				|| !array_key_exists($hash['MATCH_HASH'], $hashes)
				|| $primary !== $hashes[$hash['MATCH_HASH']]
			)
			{
				return false;
			}
		}

		return true;
	}

	public function register(Data $data): Result
	{
		if (!SmartProcessPerson::isEnabled())
		{
			return new Result();
		}

		return $this->requireSuccess(self::synchronizeItem((int)$data->getEntityTypeId(), (int)$data->getEntityId()));
	}

	public function update(Data $data): Result
	{
		return $this->register($data);
	}

	public function unregister(Data $data): Result
	{
		return $this->requireSuccess(self::removeItem((int)$data->getEntityTypeId(), (int)$data->getEntityId()));
	}

	private function requireSuccess(Result $result): Result
	{
		// Legacy operation registrars have void callers, so returning an error alone would lose it.
		if (!$result->isSuccess())
		{
			throw new InvalidOperationException(implode('; ', $result->getErrorMessages()));
		}

		return $result;
	}

	private static function createError(string $code): Error
	{
		return new Error(Loc::getMessage('CRM_DYNAMIC_PERSON_INDEX_ERROR'), $code);
	}
}
