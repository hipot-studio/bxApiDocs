<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunPhase;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\CleanupState;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunIterationState;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunStatus;
use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchRunTable;
use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchTableFactory;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchBucketRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchKeyRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;

final class SearchBucketStorage
{
	private const CLEANUP_PAGE_SIZE = 200;
	private const CLEANUP_ROW_LIMIT = 500;
	private const MISMATCH_CODE = 747544;
	private const CLEANUP_MODES = ['ttl', 'replacement', 'lostInitiator'];
	private const CLEANUP_LOCK_OWNERS = ['caller', 'operation'];

	public function __construct(
		private readonly SearchKeyRepository $keys = new SearchKeyRepository(),
		private readonly SearchBucketRepository $buckets = new SearchBucketRepository(),
	)
	{
	}

	/** Resets only the current iteration's index under the caller's run lock. */
	public function restartIterationPage(int $runId): array
	{
		return $this->withMaster(function(Connection $connection) use ($runId): array {
			$run = $this->reloadLocked($connection, $runId);
			$state = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
			if ($run['STATUS'] !== RunStatus::Running->value || $state->stage !== RunIterationState::STAGE_RESETTING)
			{
				return $run;
			}
			$typeId = $this->requireStorageType($run);

			return $this->commitPage($connection, $runId, function() use ($connection, $runId, $typeId): void {
				$helper = $connection->getSqlHelper();
				$runTable = $helper->quote(SearchRunTable::getTableName());
				$connection->query("SELECT ID FROM {$runTable} WHERE ID = {$runId} FOR UPDATE")->fetch();
				$runs = new SearchRunRepository();
				$run = $runs->getById($runId);
				$state = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
				if ($run === null || $run['STATUS'] !== RunStatus::Running->value
					|| $state->stage !== RunIterationState::STAGE_RESETTING)
				{
					return;
				}

				$remaining = self::CLEANUP_ROW_LIMIT;
				foreach (['key', 'bucket'] as $family)
				{
					$dataClass = SearchTableFactory::forType($typeId, $family);
					$ids = array_map('intval', array_column($dataClass::query()
						->setSelect(['ID'])->where('RUN_ID', $runId)
						->setLimit($remaining)->fetchAll(), 'ID'));
					if ($ids !== [])
					{
						$table = $helper->quote($dataClass::getTableName());
						$connection->queryExecute(
							"DELETE FROM {$table} WHERE RUN_ID = {$runId} AND ID IN (" . implode(',', $ids) . ')',
						);
						$remaining -= count($ids);
						if ($remaining === 0)
						{
							break;
						}
					}
				}

				foreach (['key', 'bucket'] as $family)
				{
					$dataClass = SearchTableFactory::forType($typeId, $family);
					if ($dataClass::query()->setSelect(['ID'])->where('RUN_ID', $runId)->setLimit(1)->fetch() !== false)
					{
						$runs->advanceProgress($runId, ['AUTO_MERGE_PICK_STATE' => $state->toJson()]);

						return;
					}
				}
				$state->stage = RunIterationState::STAGE_SEARCH;
				$runs->updateFields($runId, [
					'PHASE' => RunPhase::Counting->value,
					'BUCKET_STATE' => 'ready',
					'BUCKET_REBUILD_CURSOR' => '',
					'BUCKET_CHECK_CURSOR' => '',
					'AUTO_MERGE_PICK_STATE' => $state->toJson(),
				]);
			});
		});
	}

	/** Deletes one bounded portion; false means the operation needs another pass. */
	public function cleanupPage(int $runId, string $mode, int $threshold, bool $deleteResults): bool
	{
		if ($runId <= 0 || !in_array($mode, self::CLEANUP_MODES, true))
		{
			return false;
		}

		return $this->withMaster(function(Connection $connection) use ($runId, $mode, $threshold, $deleteResults): bool {
			$lockName = (new RunLock())->buildPassLockName($runId);
			if (!$connection->lock($lockName, 0))
			{
				return false;
			}

			try
			{
				$repository = new SearchRunRepository();
				$run = $repository->getById($runId);
				if ($run === null)
				{
					return true;
				}
				if (!$this->canCleanup($run, $mode, $threshold))
				{
					return false;
				}
				if (!$deleteResults && $run['CLEANUP_STATE'] === CleanupState::All->value)
				{
					return false;
				}
				if ($this->transactionLevel($connection) !== 0)
				{
					throw new \LogicException('Duplicate cleanup requires its own transaction');
				}

				$tables = $this->existingTablesForType((int)$run['ENTITY_TYPE_ID']);
				$connection->startTransaction();
				try
				{
					$runTable = $connection->getSqlHelper()->quote(SearchRunTable::getTableName());
					$connection->query("SELECT ID FROM {$runTable} WHERE ID = {$runId} FOR UPDATE")->fetch();
					$run = $repository->getById($runId);
					if ($run === null)
					{
						$connection->commitTransaction();

						return true;
					}
					if (!$this->canCleanup($run, $mode, $threshold)
						|| (!$deleteResults && $run['CLEANUP_STATE'] === CleanupState::All->value)
					)
					{
						$connection->rollbackTransaction();

						return false;
					}
					$state = $deleteResults ? CleanupState::All : CleanupState::Keys;
					$repository->updateFields($runId, ['CLEANUP_STATE' => $state->value]);
					$families = $deleteResults ? ['key', 'bucket', 'group_member', 'group'] : ['key', 'bucket'];
					$remaining = self::CLEANUP_ROW_LIMIT;
					foreach ($families as $family)
					{
						if (!isset($tables[$family]))
						{
							continue;
						}
						$table = $connection->getSqlHelper()->quote($tables[$family]);
						$rows = $connection->query(
							"SELECT ID FROM {$table} WHERE RUN_ID = {$runId} LIMIT {$remaining}"
						);
						$ids = [];
						while ($row = $rows->fetch())
						{
							$ids[] = (int)$row['ID'];
						}
						if ($ids !== [])
						{
							$connection->queryExecute(
								"DELETE FROM {$table} WHERE RUN_ID = {$runId} AND ID IN (" . implode(',', $ids) . ')'
							);
							$remaining -= count($ids);
							if ($remaining === 0)
							{
								$this->assertLockOwned($connection, $runId);
								$connection->commitTransaction();

								return false;
							}
						}
					}

					if ($deleteResults)
					{
						SearchRunTable::delete($runId);
					}
					else
					{
						$repository->updateFields($runId, ['CLEANUP_STATE' => CleanupState::KeysDone->value]);
					}
					$this->assertLockOwned($connection, $runId);
					$connection->commitTransaction();

					return true;
				}
				catch (\Throwable $fault)
				{
					$this->closeTransaction($connection);
					throw $fault;
				}
			}
			finally
			{
				$connection->unlock($lockName);
			}
		});
	}

	public function scheduleFullCleanup(int $runId, string $mode): bool
	{
		if ($runId <= 0 || !in_array($mode, ['replacement', 'lostInitiator'], true))
		{
			return false;
		}

		return $this->withMaster(function(Connection $connection) use ($runId, $mode): bool {
			$lockName = (new RunLock())->buildPassLockName($runId);
			if (!$connection->lock($lockName, 0))
			{
				return false;
			}
			try
			{
				$runs = new SearchRunRepository();
				$run = $runs->getById($runId);
				if ($run === null)
				{
					return true;
				}
				if (!$this->canCleanup($run, $mode, 0))
				{
					return false;
				}
				$fields = ['CLEANUP_STATE' => CleanupState::All->value];
				if (RunStatus::from((string)$run['STATUS'])->isActive())
				{
					$fields['STATUS'] = RunStatus::Cancelled->value;
				}
				$runs->updateFields($runId, $fields);

				return true;
			}
			finally
			{
				$connection->unlock($lockName);
			}
		});
	}

	/** Removes a run's keys and counters, and optionally its result groups and run row. */
	public function cleanup(
		int $runId,
		string $mode,
		int $threshold,
		bool $deleteResults,
		string $lockOwner,
	): bool
	{
		if ($runId <= 0 || !in_array($mode, self::CLEANUP_MODES, true)
			|| !in_array($lockOwner, self::CLEANUP_LOCK_OWNERS, true)
		)
		{
			return false;
		}

		return $this->withMaster(function(Connection $connection) use (
			$runId,
			$mode,
			$threshold,
			$deleteResults,
			$lockOwner,
		): bool {
			$lockName = (new RunLock())->buildPassLockName($runId);
			$ownsLock = $lockOwner === 'operation';
			if ($ownsLock && !$connection->lock($lockName, 5))
			{
				return false;
			}

			try
			{
				if ($lockOwner === 'caller')
				{
					$this->assertLockOwned($connection, $runId);
				}

				$run = (new SearchRunRepository())->getById($runId);
				if ($run === null)
				{
					return true;
				}
				$tables = $this->existingTablesForType((int)$run['ENTITY_TYPE_ID']);
				$this->assertLockOwned($connection, $runId);
				if (!$this->canCleanup($run, $mode, $threshold))
				{
					return false;
				}
				if (!$deleteResults && $run['CLEANUP_STATE'] === CleanupState::All->value)
				{
					return false;
				}
				if ($this->transactionLevel($connection) !== 0)
				{
					throw new \LogicException('Duplicate cleanup requires its own transaction');
				}

				$state = $deleteResults ? CleanupState::All : CleanupState::Keys;
				(new SearchRunRepository())->updateFields($runId, ['CLEANUP_STATE' => $state->value]);
				$families = $deleteResults ? ['key', 'bucket', 'group_member', 'group'] : ['key', 'bucket'];
				foreach ($families as $family)
				{
					$this->deleteRunRowsInBatches($connection, $runId, $tables[$family] ?? null);
				}

				$connection->startTransaction();
				try
				{
					$run = (new SearchRunRepository())->getById($runId);
					$this->assertLockOwned($connection, $runId);
					if ($run === null)
					{
						$connection->commitTransaction();
						return true;
					}
					if (!$this->canCleanup($run, $mode, $threshold))
					{
						$connection->rollbackTransaction();
						return false;
					}

					(new SearchRunRepository())->updateFields($runId, [
						'BUCKET_STATE' => 'ready',
						'BUCKET_REBUILD_CURSOR' => '',
						'BUCKET_CHECK_CURSOR' => '',
						'CLEANUP_STATE' => $deleteResults ? CleanupState::All->value : CleanupState::KeysDone->value,
					]);
					if ($deleteResults)
					{
						SearchRunTable::delete($runId);
					}

					$this->assertLockOwned($connection, $runId);
					$connection->commitTransaction();
				}
				catch (\Throwable $fault)
				{
					$this->closeTransaction($connection);
					throw $fault;
				}

				return true;
			}
			finally
			{
				if ($ownsLock)
				{
					$connection->unlock($lockName);
				}
			}
		});
	}

	/** @param int[]|null $runIds restricts the selection to these runs
	 * @return int[]
	 */
	public function getExpiredRunIds(int $threshold, ?array $runIds = null): array
	{
		if ($runIds === [])
		{
			return [];
		}

		$query = SearchRunTable::query()
			->setSelect(['ID'])
			->where('UPDATED_AT', '<=', DateTime::createFromTimestamp($threshold))
			->whereNotIn('STATUS', RunStatus::activeValues())
			->whereIn('CLEANUP_STATE', [CleanupState::None->value, CleanupState::Keys->value])
			->addOrder('UPDATED_AT')
			->addOrder('ID')
			->setLimit(self::CLEANUP_PAGE_SIZE)
		;
		if ($runIds !== null)
		{
			$query->whereIn('ID', array_map('intval', $runIds));
		}

		return array_map(static fn(array $row): int => (int)$row['ID'], $query->fetchAll());
	}

	private function canCleanup(array $run, string $mode, int $threshold): bool
	{
		$status = RunStatus::from((string)$run['STATUS']);
		if ($mode === 'ttl')
		{
			return !$status->isActive()
				&& ($run['CLEANUP_STATE'] === CleanupState::All->value || $run['UPDATED_AT']->getTimestamp() <= $threshold);
		}
		if ($mode === 'replacement')
		{
			return !$status->isActive();
		}

		$user = (int)$run['USER_ID'] > 0
			? UserTable::getRowById((int)$run['USER_ID'], ['select' => ['ID', 'ACTIVE']])
			: null;

		return $user !== null && $user['ACTIVE'] !== 'Y';
	}

	private function deleteRunRowsInBatches(Connection $connection, int $runId, ?string $tableName): void
	{
		if ($tableName === null)
		{
			return;
		}

		$table = $connection->getSqlHelper()->quote($tableName);
		while (true)
		{
			$this->assertLockOwned($connection, $runId);
			$rows = $connection->query(
				"SELECT ID FROM {$table} WHERE RUN_ID = {$runId} LIMIT " . self::CLEANUP_ROW_LIMIT
			);
			$ids = [];
			while ($row = $rows->fetch())
			{
				$ids[] = (int)$row['ID'];
			}
			if ($ids === [])
			{
				return;
			}
			$connection->startTransaction();
			try
			{
				$connection->queryExecute(
					"DELETE FROM {$table} WHERE RUN_ID = {$runId} AND ID IN (" . implode(',', $ids) . ')'
				);
				$this->assertLockOwned($connection, $runId);
				$connection->commitTransaction();
			}
			catch (\Throwable $fault)
			{
				$this->closeTransaction($connection);
				throw $fault;
			}
		}
	}

	private function existingTablesForType(int $typeId): array
	{
		$connection = Application::getConnection();
		$tables = [];
		foreach (['key', 'bucket', 'group', 'group_member'] as $family)
		{
			$tableName = SearchTableFactory::tableNameForType($typeId, $family);
			if ($connection->isTableExists($tableName))
			{
				$tables[$family] = $tableName;
			}
		}

		return $tables;
	}

	/** Saves keys, exact counters and public progress under the caller's run lock. */
	public function savePortion(int $runId, array $rows, int $cursorId, int $processed, string $cursorKey = ''): array
	{
		return $this->withMaster(function(Connection $connection) use ($runId, $rows, $cursorId, $processed, $cursorKey): array {
			$run = $this->reloadLocked($connection, $runId);
			if (!$this->canAdvance($run))
			{
				return $run;
			}
			$typeId = $this->requireStorageType($run);
			if ($run['BUCKET_STATE'] !== 'ready' || $run['PHASE'] !== RunPhase::Keys->value)
			{
				throw new \LogicException('Duplicate keys require ready storage in the keys phase');
			}
			foreach ($rows as $row)
			{
				if (!is_int($row['ENTITY_ID'] ?? null) || $row['ENTITY_ID'] <= 0)
				{
					throw new \InvalidArgumentException('Duplicate key requires a positive integer entity ID');
				}
			}

			return $this->commitPage(
				$connection,
				$runId,
				function() use ($runId, $rows, $cursorId, $processed, $typeId, $cursorKey): void {
					$increments = $this->keys->addBatch($runId, $rows, $typeId);
					$this->buckets->incrementTouched($runId, $increments, $typeId);
					(new SearchRunRepository())->advanceProgress($runId, [
						'CURSOR_ID' => $cursorId,
						'CURSOR_KEY' => $cursorKey,
						'PROCESSED_ITEMS' => $processed,
					]);
				},
			);
		});
	}

	/** @return array{run: array, readyForGroups: bool} */
	public function ensureVerifiedPage(array $run): array
	{
		return $this->withMaster(function(Connection $connection) use ($run): array {
			$runId = (int)$run['ID'];
			$run = $this->reloadLocked($connection, $runId);
			if (!$this->canAdvance($run))
			{
				return $this->verificationResult($run);
			}
			$iteration = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
			if ($iteration->stage === RunIterationState::STAGE_RESETTING)
			{
				return $this->verificationResult($run);
			}
			$typeId = $this->requireStorageType($run);

			$run = match ($run['BUCKET_STATE'])
			{
				'pending' => $this->resetLocked($connection, $runId, $typeId),
				'rebuilding' => $this->restoreLocked($connection, $run, $typeId),
				'ready' => $this->commitFields($connection, $runId, [
					'BUCKET_STATE' => 'verifying',
					'BUCKET_CHECK_CURSOR' => '',
				]),
				'verified' => $run['PHASE'] === RunPhase::Groups->value
					? $run
					: $this->commitFields($connection, $runId, [
						'BUCKET_STATE' => 'ready',
						'BUCKET_CHECK_CURSOR' => '',
					]),
				'verifying' => $this->verifyLocked($connection, $run, $typeId),
				default => $this->rejectInvariant($connection, $runId),
			};

			return $this->verificationResult($run);
		});
	}

	/** Reconciles an uncertain write using only the committed master checkpoint. */
	public function recoverLocked(int $runId, \Throwable $fault): array
	{
		return $this->withMaster(function(Connection $connection) use ($runId, $fault): array {
			$this->closeTransaction($connection);
			$run = $this->reloadLocked($connection, $runId);
			if (!$this->canAdvance($run))
			{
				return $run;
			}
			$iteration = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
			if ($iteration->stage === RunIterationState::STAGE_RESETTING)
			{
				return $run;
			}
			$this->requireStorageType($run);
			if (
				$fault instanceof \UnexpectedValueException
				&& $fault->getCode() === self::MISMATCH_CODE
				&& $fault->getMessage() === 'DUPLICATE_BUCKET_MISMATCH'
			)
			{
				if ($run['BUCKET_STATE'] !== 'pending')
				{
					$run = $this->commitFields($connection, $runId, ['BUCKET_STATE' => 'pending']);
				}
			}
			elseif ($run['BUCKET_STATE'] === 'verified')
			{
				$run = $this->commitFields($connection, $runId, [
					'BUCKET_STATE' => 'verifying',
					'BUCKET_CHECK_CURSOR' => '',
				]);
			}

			return $run;
		});
	}

	private function resetLocked(Connection $connection, int $runId, int $typeId): array
	{
		return $this->commitPage(
			$connection,
			$runId,
			function() use ($connection, $runId, $typeId): void {
				$bucketTable = SearchTableFactory::tableNameForType($typeId, 'bucket');
				$connection->queryExecute('DELETE FROM ' . $bucketTable . ' WHERE RUN_ID = ' . $runId);
				(new SearchRunRepository())->updateFields($runId, [
					'BUCKET_STATE' => 'rebuilding',
					'BUCKET_REBUILD_CURSOR' => '',
					'BUCKET_CHECK_CURSOR' => '',
					'UPDATED_AT' => new DateTime(),
				]);
			},
		);
	}

	private function restoreLocked(Connection $connection, array $run, int $typeId): array
	{
		$runId = (int)$run['ID'];

		return $this->commitPage(
			$connection,
			$runId,
			function() use ($run, $runId, $typeId): void {
				$page = $this->buckets->scanPage(
					$runId,
					(string)$run['BUCKET_REBUILD_CURSOR'],
					false,
					$typeId,
				);
				$fields = ['UPDATED_AT' => new DateTime()];
				if ($page['done'])
				{
					$fields['BUCKET_STATE'] = 'ready';
				}
				$this->buckets->replaceCounts($runId, $page['counts'], $typeId);
				$fields['BUCKET_REBUILD_CURSOR'] = $page['cursor'];
				(new SearchRunRepository())->updateFields($runId, $fields);
			},
		);
	}

	private function verifyLocked(Connection $connection, array $run, int $typeId): array
	{
		$runId = (int)$run['ID'];
		$mismatch = false;
		$run = $this->commitPage(
			$connection,
			$runId,
			function() use ($run, $runId, $typeId, &$mismatch): void {
				$page = $this->buckets->scanPage(
					$runId,
					(string)$run['BUCKET_CHECK_CURSOR'],
					true,
					$typeId,
				);
				foreach ($page['counts'] as $bucket)
				{
					if ($bucket['CNT'] <= 0 || $bucket['ITEM_COUNT'] === null || $bucket['CNT'] !== $bucket['ITEM_COUNT'])
					{
						$mismatch = true;
						break;
					}
				}
				$fields = ['UPDATED_AT' => new DateTime()];
				if ($mismatch)
				{
					$fields['BUCKET_STATE'] = 'pending';
				}
				elseif ($page['done'])
				{
					$fields['BUCKET_STATE'] = $run['PHASE'] === RunPhase::Keys->value ? 'ready' : 'verified';
					$fields['BUCKET_CHECK_CURSOR'] = '';
				}
				else
				{
					$fields['BUCKET_CHECK_CURSOR'] = $page['cursor'];
				}
				(new SearchRunRepository())->updateFields($runId, $fields);
			},
		);
		if ($mismatch)
		{
			throw new \UnexpectedValueException('DUPLICATE_BUCKET_MISMATCH', self::MISMATCH_CODE);
		}

		return $run;
	}

	private function rejectInvariant(Connection $connection, int $runId): never
	{
		$this->commitFields($connection, $runId, ['BUCKET_STATE' => 'pending']);

		throw new \UnexpectedValueException('DUPLICATE_BUCKET_MISMATCH', self::MISMATCH_CODE);
	}

	private function commitFields(Connection $connection, int $runId, array $fields): array
	{
		$fields['UPDATED_AT'] = new DateTime();

		return $this->commitPage(
			$connection,
			$runId,
			static function() use ($runId, $fields): void {
				(new SearchRunRepository())->updateFields($runId, $fields);
			},
		);
	}

	private function commitPage(Connection $connection, int $runId, callable $write): array
	{
		$this->assertLockOwned($connection, $runId);
		if ($this->transactionLevel($connection) !== 0)
		{
			throw new \LogicException('Duplicate bucket storage requires its own transaction');
		}
		(new SearchRunRepository())->updateFields($runId, ['UPDATED_AT' => new DateTime()]);
		try
		{
			$connection->startTransaction();
			$write();
			$this->assertLockOwned($connection, $runId);
			$connection->commitTransaction();
		}
		catch (\Throwable $fault)
		{
			try
			{
				$this->closeTransaction($connection);
			}
			catch (\Throwable)
			{
				throw new \RuntimeException('DUPLICATE_STORAGE_TRANSACTION_UNRESOLVED', 0, $fault);
			}

			throw $fault;
		}

		return $this->reloadLocked($connection, $runId);
	}

	private function closeTransaction(Connection $connection): void
	{
		$level = $this->transactionLevel($connection);
		if ($level > 1 || $level < 0)
		{
			throw new \LogicException('Duplicate bucket transaction ownership is unknown');
		}
		if ($level === 1)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (\Throwable $fault)
			{
				if ($this->transactionLevel($connection) !== 0)
				{
					throw $fault;
				}

				$connection->queryExecute('ROLLBACK');
			}
		}
		else
		{
			// START/COMMIT may fail after SQL while the driver's nesting counter is already zero.
			$connection->queryExecute('ROLLBACK');
		}
	}

	private function transactionLevel(Connection $connection): int
	{
		// The drivers change this counter around SQL, but expose no getter for uncertain commits.
		return (int)(new \ReflectionProperty($connection, 'transactionLevel'))->getValue($connection);
	}

	private function reloadLocked(Connection $connection, int $runId): array
	{
		$this->assertLockOwned($connection, $runId);
		$run = (new SearchRunRepository())->getById($runId);
		$this->assertLockOwned($connection, $runId);
		if ($run === null)
		{
			throw new \RuntimeException('Duplicate search run no longer exists');
		}

		return $run;
	}

	private function assertLockOwned(Connection $connection, int $runId): void
	{
		$name = (new RunLock())->buildPassLockName($runId);
		$unique = \CMain::GetServerUniqID();
		if ($connection->getType() === 'mysql')
		{
			$name = md5($unique) . md5($name);
			$sql = "SELECT CASE WHEN IS_USED_LOCK('{$name}') = CONNECTION_ID() THEN 1 ELSE 0 END";
		}
		elseif ($connection->getType() === 'pgsql')
		{
			$name = crc32($unique . '|' . $name);
			$sql = "SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()"
				. ' AND granted AND classid = 0 AND objid = ' . $name . ' AND objsubid = 1'
				. ' AND database = (SELECT oid FROM pg_database WHERE datname = current_database())';
		}
		else
		{
			throw new \RuntimeException('Unsupported duplicate bucket database');
		}
		if ((int)$connection->queryScalar($sql) !== 1)
		{
			throw new \RuntimeException('DUPLICATE_RUN_LOCK_REQUIRED');
		}
	}

	private function canAdvance(array $run): bool
	{
		return RunStatus::from((string)$run['STATUS'])->isActive()
			&& $run['STATUS'] !== RunStatus::Stopping->value;
	}

	private function requireStorageType(array $run): int
	{
		$typeId = (int)$run['ENTITY_TYPE_ID'];
		if (!(new SearchStorageSchema())->exists($typeId))
		{
			throw new \UnexpectedValueException('Duplicate search storage is incomplete');
		}

		return $typeId;
	}

	private function verificationResult(array $run): array
	{
		return [
			'run' => $run,
			'readyForGroups' => $this->canAdvance($run)
				&& $run['BUCKET_STATE'] === 'verified'
				&& $run['PHASE'] === RunPhase::Groups->value,
		];
	}

	private function withMaster(callable $operation): mixed
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $operation(Application::getConnection());
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}
}
