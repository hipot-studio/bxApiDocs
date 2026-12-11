<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Item\Binding;

use Bitrix\Crm\Feature\ClientBlockFields;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\InvalidOperationException;
use Closure;
use CCrmOwnerType;
use Throwable;

final class PrimaryContactRestorer
{
	private const CHUNK_SIZE = 100;

	public static function createRemovalRollbackCallback(int $contactId, Feature\Context $context): ?Closure
	{
		if (!Feature::isEnabled(ClientBlockFields::class, $context))
		{
			return null;
		}
		$types = array_merge(
			[CCrmOwnerType::Lead, CCrmOwnerType::Deal, CCrmOwnerType::Quote, CCrmOwnerType::Contact],
			array_keys(self::primaryOwners($contactId)),
		);

		return static fn() => self::resetCaches($types);
	}

	public static function forRemovedContact(
		int $contactId,
		Feature\Context $flagContext,
		Closure $unbind,
		?Closure $afterRestore = null,
	): void
	{
		if (!Feature::isEnabled(ClientBlockFields::class, $flagContext))
		{
			$unbind();

			return;
		}

		$cacheTypes = [CCrmOwnerType::Lead, CCrmOwnerType::Deal, CCrmOwnerType::Quote, CCrmOwnerType::Contact];
		self::inTransactionWithCacheReset(
			static function() use ($contactId, $unbind, $afterRestore, &$cacheTypes): void {
				$ownersByType = self::primaryOwners($contactId);
				foreach ($ownersByType as $typeId => $ownerIds)
				{
					if (Container::getInstance()->getFactory($typeId) === null)
					{
						unset($ownersByType[$typeId]);

						continue;
					}
					$cacheTypes[] = $typeId;
					foreach (array_chunk($ownerIds, self::CHUNK_SIZE) as $chunk)
					{
						self::lockOwners($typeId, $chunk);
					}
				}
				$unbind();
				foreach ($ownersByType as $typeId => $ownerIds)
				{
					foreach (array_chunk($ownerIds, self::CHUNK_SIZE) as $chunk)
					{
						self::restoreLockedChunk($typeId, $chunk);
					}
				}
				$afterRestore?->__invoke();
			},
			$cacheTypes,
		);
	}

	/** @param list<int> $ownerIds */
	public static function forOwners(
		int $ownerEntityTypeId,
		array $ownerIds,
		Feature\Context $flagContext,
	): void
	{
		if (!Feature::isEnabled(ClientBlockFields::class, $flagContext))
		{
			return;
		}

		$ownerIds = array_values(array_unique(array_filter(array_map('intval', $ownerIds))));
		foreach (array_chunk($ownerIds, self::CHUNK_SIZE) as $ownerIdsChunk)
		{
			self::restoreChunk($ownerEntityTypeId, $ownerIdsChunk);
		}
	}

	/** @return array<int, list<int>> */
	private static function primaryOwners(int $contactId): array
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$contactColumn = $sqlHelper->quote('CONTACT_ID');
		$entityTypeColumn = $sqlHelper->quote('ENTITY_TYPE_ID');
		$ownerIdAlias = $sqlHelper->quote('OWNER_ID');
		$entityTypeIdAlias = $sqlHelper->quote('OWNER_ENTITY_TYPE_ID');

		$queries = [];
		foreach (
			[
				CCrmOwnerType::Deal,
				CCrmOwnerType::Lead,
				CCrmOwnerType::Quote,
			] as $ownerEntityTypeId
		)
		{
			$table = PrimaryContactFlag::bindingTable($ownerEntityTypeId);
			$queries[]
				= 'SELECT ' . $ownerEntityTypeId . ' AS ' . $entityTypeIdAlias
				. ', ' . $sqlHelper->quote($table['ownerColumn']) . ' AS ' . $ownerIdAlias
				. ' FROM ' . $sqlHelper->quote($table['table'])
				. ' WHERE ' . $contactColumn . ' = ' . $contactId;
		}

		$dynamicTable = PrimaryContactFlag::bindingTable(CCrmOwnerType::DynamicTypeStart);
		$queries[]
			= 'SELECT ' . $entityTypeColumn . ' AS ' . $entityTypeIdAlias
			. ', ' . $sqlHelper->quote($dynamicTable['ownerColumn']) . ' AS ' . $ownerIdAlias
			. ' FROM ' . $sqlHelper->quote($dynamicTable['table'])
			. ' WHERE ' . $contactColumn . ' = ' . $contactId;

		$ownersByType = [];
		$result = $connection->query(implode(' UNION ALL ', $queries));
		while ($row = $result->fetch())
		{
			$ownerEntityTypeId = (int)$row['OWNER_ENTITY_TYPE_ID'];
			$ownersByType[$ownerEntityTypeId][] = (int)$row['OWNER_ID'];
		}

		ksort($ownersByType, SORT_NUMERIC);
		foreach ($ownersByType as &$ownerIds)
		{
			$ownerIds = array_values(array_unique($ownerIds));
			sort($ownerIds, SORT_NUMERIC);
		}

		return $ownersByType;
	}

	/** @param list<int> $ownerIds */
	private static function restoreChunk(int $ownerEntityTypeId, array $ownerIds): void
	{
		$factory = Container::getInstance()->getFactory($ownerEntityTypeId);
		if ($factory === null)
		{
			throw new InvalidOperationException('Primary contact owner factory is not available');
		}

		$cacheTypes = [$ownerEntityTypeId];
		self::inTransactionWithCacheReset(
			static function() use ($ownerEntityTypeId, $ownerIds): void {
				self::lockOwners($ownerEntityTypeId, $ownerIds);
				self::restoreLockedChunk($ownerEntityTypeId, $ownerIds);
			},
			$cacheTypes,
		);
	}

	private static function restoreLockedChunk(int $ownerEntityTypeId, array $ownerIds): void
	{
		$contactsByOwner = self::lockBindingsAndChooseContacts($ownerEntityTypeId, $ownerIds);
		self::restorePrimaryFlags($ownerEntityTypeId, $contactsByOwner);
		self::updateOwnerFields($ownerEntityTypeId, $contactsByOwner);
	}

	private static function inTransaction(Closure $body): void
	{
		$connection = Application::getConnection();
		try
		{
			$connection->startTransaction();
		}
		catch (Throwable $exception)
		{
			throw new PrimaryContactTransactionException($exception);
		}
		try
		{
			$body();
		}
		catch (Throwable $exception)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (TransactionException)
			{
				// MySQL throws after a successful rollback to savepoint.
			}
			catch (Throwable $rollbackException)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);
				Application::getInstance()->getExceptionHandler()->writeToLog($rollbackException);
				throw new PrimaryContactTransactionException($exception);
			}
			throw $exception;
		}
		try
		{
			$connection->commitTransaction();
		}
		catch (Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			try
			{
				$connection->queryExecute('ROLLBACK');
			}
			catch (Throwable $rollbackException)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($rollbackException);
			}
			throw new PrimaryContactTransactionException($exception);
		}
	}

	private static function inTransactionWithCacheReset(Closure $body, array &$cacheTypes): void
	{
		$failure = null;
		try
		{
			self::inTransaction($body);
		}
		catch (Throwable $exception)
		{
			$failure = $exception;
			throw $exception;
		}
		finally
		{
			try
			{
				self::resetCaches($cacheTypes);
			}
			catch (Throwable $cacheException)
			{
				if ($failure !== null)
				{
					Application::getInstance()->getExceptionHandler()->writeToLog($failure);
				}
				Application::getInstance()->getExceptionHandler()->writeToLog($cacheException);
				throw new PrimaryContactTransactionException($failure ?? $cacheException);
			}
		}
	}

	private static function resetCaches(array $types): void
	{
		$failure = null;
		foreach (array_unique($types) as $typeId)
		{
			foreach (
				[
					static function() use ($typeId): void {
						$factory = Container::getInstance()->getFactory($typeId);
						if ($factory !== null)
						{
							$factory->getDataClass()::cleanCache();
						}
					},
					static fn() => Container::getInstance()->getEntityBroker($typeId)?->resetAllCache(),
				] as $reset
			)
			{
				try
				{
					$reset();
				}
				catch (Throwable $exception)
				{
					$failure ??= $exception;
					Application::getInstance()->getExceptionHandler()->writeToLog($exception);
				}
			}
		}
		if ($failure !== null)
		{
			throw $failure;
		}
	}

	/** @param list<int> $ownerIds */
	private static function lockOwners(int $ownerEntityTypeId, array $ownerIds): void
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$factory = Container::getInstance()->getFactory($ownerEntityTypeId);
		if ($factory === null)
		{
			throw new InvalidOperationException('Primary contact owner factory is not available');
		}

		$ownerTable = $factory->getDataClass()::getTableName();
		$idColumn = $sqlHelper->quote('ID');
		$connection->query(
			'SELECT ' . $idColumn
			. ' FROM ' . $sqlHelper->quote($ownerTable)
			. ' WHERE ' . $idColumn . ' IN (' . implode(', ', $ownerIds) . ')'
			. ' ORDER BY ' . $idColumn
			. ' FOR UPDATE',
		)->fetchAll();
	}

	/**
	 * @param list<int> $ownerIds
	 * @return array<int, int>
	 */
	private static function lockBindingsAndChooseContacts(int $ownerEntityTypeId, array $ownerIds): array
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$table = PrimaryContactFlag::bindingTable($ownerEntityTypeId);
		$ownerColumn = $sqlHelper->quote($table['ownerColumn']);
		$contactColumn = $sqlHelper->quote('CONTACT_ID');
		$sortColumn = $sqlHelper->quote('SORT');
		$primaryColumn = $sqlHelper->quote('IS_PRIMARY');

		$bindings = $connection->query(
			'SELECT ' . implode(', ', [$ownerColumn, $contactColumn, $sortColumn, $primaryColumn])
			. ' FROM ' . $sqlHelper->quote($table['table'])
			. ' WHERE ' . self::bindingTypeCondition($table, $ownerEntityTypeId)
			. $ownerColumn . ' IN (' . implode(', ', $ownerIds) . ')'
			. ' ORDER BY ' . $ownerColumn . ', ' . $sortColumn . ', ' . $contactColumn
			. ' FOR UPDATE',
		);
		$contactsByOwner = array_fill_keys($ownerIds, 0);
		$ownersWithPrimary = [];

		while ($binding = $bindings->fetch())
		{
			$ownerId = self::bindingOwnerId($binding);
			if ($binding['IS_PRIMARY'] === 'Y')
			{
				$ownersWithPrimary[$ownerId] = true;
			}
			elseif ($contactsByOwner[$ownerId] === 0)
			{
				$contactsByOwner[$ownerId] = (int)$binding['CONTACT_ID'];
			}
		}

		foreach (array_keys($ownersWithPrimary) as $ownerId)
		{
			unset($contactsByOwner[$ownerId]);
		}

		return $contactsByOwner;
	}

	/** @param array<string, mixed> $binding */
	private static function bindingOwnerId(array $binding): int
	{
		return (int)($binding['DEAL_ID'] ?? $binding['LEAD_ID'] ?? $binding['QUOTE_ID'] ?? $binding['ENTITY_ID']);
	}

	/** @param array<int, int> $contactsByOwner */
	private static function restorePrimaryFlags(int $ownerEntityTypeId, array $contactsByOwner): void
	{
		$contactsByOwner = array_filter($contactsByOwner);
		if ($contactsByOwner === [])
		{
			return;
		}

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$table = PrimaryContactFlag::bindingTable($ownerEntityTypeId);
		$tableName = $sqlHelper->quote($table['table']);
		$ownerColumn = $sqlHelper->quote($table['ownerColumn']);
		$contactColumn = $sqlHelper->quote('CONTACT_ID');
		$primaryColumn = $sqlHelper->quote('IS_PRIMARY');
		$target = $sqlHelper->quote('TARGET');
		$existing = $sqlHelper->quote('EXISTING_PRIMARY');
		$ownerIds = array_keys($contactsByOwner);
		$when = [];
		foreach ($contactsByOwner as $ownerId => $contactId)
		{
			$when[] = "WHEN {$target}.{$ownerColumn} = {$ownerId}"
				. " AND {$target}.{$contactColumn} = {$contactId} THEN 'Y'";
		}

		$notExists = self::primaryNotExistsCondition(
			$ownerEntityTypeId,
			$table,
			$ownerIds,
			$target,
			$existing,
		);
		$connection->queryExecute(
			'UPDATE ' . $tableName . ' ' . $target
			. ' SET ' . $primaryColumn . ' = CASE ' . implode(' ', $when) . " ELSE 'N' END"
			. ' WHERE ' . self::bindingTypeCondition($table, $ownerEntityTypeId, $target)
			. $target . '.' . $ownerColumn . ' IN (' . implode(', ', $ownerIds) . ')'
			. ' AND ' . $notExists,
		);
	}

	/**
	 * @param array{table: string, ownerColumn: string, typeColumn: ?string} $table
	 * @param list<int> $ownerIds
	 */
	private static function primaryNotExistsCondition(
		int $ownerEntityTypeId,
		array $table,
		array $ownerIds,
		string $target,
		string $existing,
	): string
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$tableName = $sqlHelper->quote($table['table']);
		$ownerColumn = $sqlHelper->quote($table['ownerColumn']);
		$primaryColumn = $sqlHelper->quote('IS_PRIMARY');

		if ($connection->getType() === 'mysql')
		{
			$source = $sqlHelper->quote('PRIMARY_SOURCE');

			return 'NOT EXISTS (SELECT 1 FROM (SELECT ' . $ownerColumn
				. ' FROM ' . $tableName
				. ' WHERE ' . self::bindingTypeCondition($table, $ownerEntityTypeId)
				. $ownerColumn . ' IN (' . implode(', ', $ownerIds) . ')'
				. " AND {$primaryColumn} = 'Y') {$source}"
				. ' WHERE ' . $source . '.' . $ownerColumn . ' = ' . $target . '.' . $ownerColumn . ')';
		}

		return 'NOT EXISTS (SELECT 1 FROM ' . $tableName . ' ' . $existing
			. ' WHERE ' . self::bindingTypeCondition($table, $ownerEntityTypeId, $existing)
			. $existing . '.' . $ownerColumn . ' = ' . $target . '.' . $ownerColumn
			. " AND {$existing}.{$primaryColumn} = 'Y')";
	}

	/** @param array<int, int> $contactsByOwner */
	private static function updateOwnerFields(int $ownerEntityTypeId, array $contactsByOwner): void
	{
		if ($contactsByOwner === [])
		{
			return;
		}

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$factory = Container::getInstance()->getFactory($ownerEntityTypeId);
		if ($factory === null)
		{
			throw new InvalidOperationException('Primary contact owner factory is not available');
		}

		$ownerTable = $sqlHelper->quote($factory->getDataClass()::getTableName());
		$idColumn = $sqlHelper->quote('ID');
		$contactColumn = $sqlHelper->quote('CONTACT_ID');
		$when = [];
		foreach ($contactsByOwner as $ownerId => $contactId)
		{
			$when[] = "WHEN {$ownerId} THEN {$contactId}";
		}

		$connection->queryExecute(
			'UPDATE ' . $ownerTable
			. ' SET ' . $contactColumn . ' = CASE ' . $idColumn . ' ' . implode(' ', $when)
			. ' ELSE ' . $contactColumn . ' END'
			. ' WHERE ' . $idColumn . ' IN (' . implode(', ', array_keys($contactsByOwner)) . ')',
		);
	}

	/**
	 * @param array{table: string, ownerColumn: string, typeColumn: ?string} $table
	 */
	private static function bindingTypeCondition(
		array $table,
		int $ownerEntityTypeId,
		?string $alias = null,
	): string
	{
		if ($table['typeColumn'] === null)
		{
			return '';
		}

		$sqlHelper = Application::getConnection()->getSqlHelper();
		$prefix = $alias === null ? '' : $alias . '.';

		return $prefix . $sqlHelper->quote($table['typeColumn']) . ' = ' . $ownerEntityTypeId . ' AND ';
	}
}

final class PrimaryContactTransactionException extends \RuntimeException
{
	public function __construct(Throwable $previous)
	{
		parent::__construct($previous->getMessage(), 0, $previous);
	}
}
