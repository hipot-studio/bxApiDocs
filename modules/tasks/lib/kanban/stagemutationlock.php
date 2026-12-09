<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Kanban;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlQueryException;
use RuntimeException;

class StageMutationLock
{
	public const ERROR_LOCK_TIMEOUT = 'TASKS_KANBAN_STAGE_MUTATION_LOCK_TIMEOUT';
	public const ERROR_LOCK_ORDER = 'TASKS_KANBAN_STAGE_MUTATION_LOCK_ORDER';

	private const LOCK_PREFIX = 'tasks_kanban_stage_';
	private const DEFAULT_TIMEOUT = 5;

	/** @var array<int, array<string, int>> */
	private static array $lockDepth = [];
	/** @var array<int, int> */
	private static array $transactionDepth = [];
	/** @var array<int, array<int, true>> */
	private static array $transactionTargetStageIds = [];

	public function __construct(
		private readonly ?Connection $connection = null,
		private readonly int $timeout = self::DEFAULT_TIMEOUT,
	)
	{
	}

	public function run(array $stageIds, callable $operation): mixed
	{
		$connection = $this->getConnection();
		$connectionId = spl_object_id($connection);
		$stageIds = $this->normalizeStageIds($stageIds);
		$this->assertNestedLockOrder($connectionId, $stageIds);
		$lockNames = array_map([$this, 'getLockName'], $stageIds);
		$heldLockNames = [];

		try
		{
			foreach ($lockNames as $lockName)
			{
				$depth = self::$lockDepth[$connectionId][$lockName] ?? 0;
				if ($depth === 0 && !$this->acquire($connection, $lockName))
				{
					throw new StageMutationLockException();
				}

				self::$lockDepth[$connectionId][$lockName] = $depth + 1;
				$heldLockNames[] = $lockName;
			}

			return $operation();
		}
		finally
		{
			foreach (array_reverse($heldLockNames) as $lockName)
			{
				$depth = (self::$lockDepth[$connectionId][$lockName] ?? 1) - 1;
				if ($depth > 0)
				{
					self::$lockDepth[$connectionId][$lockName] = $depth;

					continue;
				}

				unset(self::$lockDepth[$connectionId][$lockName]);
				$this->release($connection, $lockName);
			}

			if ((self::$lockDepth[$connectionId] ?? []) === [])
			{
				unset(self::$lockDepth[$connectionId]);
			}
		}
	}

	public static function runInTransaction(Connection $connection, callable $operation): mixed
	{
		$connectionId = spl_object_id($connection);
		self::$transactionDepth[$connectionId] = (self::$transactionDepth[$connectionId] ?? 0) + 1;

		try
		{
			return $operation();
		}
		finally
		{
			self::finishTransaction($connectionId);
		}
	}

	public function rememberTargetsForCommit(array $stageIds): void
	{
		$connectionId = spl_object_id($this->getConnection());
		if ((self::$transactionDepth[$connectionId] ?? 0) === 0)
		{
			return;
		}

		foreach ($this->normalizeStageIds($stageIds) as $stageId)
		{
			self::$transactionTargetStageIds[$connectionId][$stageId] = true;
		}
	}

	public static function commitTransaction(Connection $connection): void
	{
		$connectionId = spl_object_id($connection);
		if ((self::$transactionDepth[$connectionId] ?? 0) !== 1)
		{
			$connection->commitTransaction();

			return;
		}

		$stageIds = array_keys(self::$transactionTargetStageIds[$connectionId] ?? []);
		if ($stageIds === [])
		{
			$connection->commitTransaction();

			return;
		}

		(new self($connection))->run(
			$stageIds,
			static function () use ($connection, $connectionId, $stageIds): void {
				self::assertTargetStagesExist($connection, $stageIds);
				$connection->commitTransaction();
				unset(self::$transactionTargetStageIds[$connectionId]);
			},
		);
	}

	protected function acquire(Connection $connection, string $lockName): bool
	{
		return $connection->lock($lockName, $this->timeout);
	}

	protected function release(Connection $connection, string $lockName): void
	{
		$connection->unlock($lockName);
	}

	protected function getConnection(): Connection
	{
		return $this->connection ?? Application::getConnection();
	}

	/** @return array<int, int> */
	private function normalizeStageIds(array $stageIds): array
	{
		$stageIds = array_values(array_filter(
			array_unique(array_map('intval', $stageIds)),
			static fn (int $stageId): bool => $stageId > 0,
		));
		sort($stageIds, SORT_NUMERIC);

		return $stageIds;
	}

	private function getLockName(int $stageId): string
	{
		return self::LOCK_PREFIX . $stageId;
	}

	private function assertNestedLockOrder(int $connectionId, array $stageIds): void
	{
		$heldLocks = self::$lockDepth[$connectionId] ?? [];
		if ($heldLocks === [])
		{
			return;
		}

		$heldStageIds = [];
		foreach ($heldLocks as $lockName => $depth)
		{
			if ($depth > 0 && str_starts_with($lockName, self::LOCK_PREFIX))
			{
				$heldStageIds[(int)substr($lockName, strlen(self::LOCK_PREFIX))] = true;
			}
		}
		if ($heldStageIds === [])
		{
			return;
		}

		$maxHeldStageId = max(array_keys($heldStageIds));
		foreach ($stageIds as $stageId)
		{
			if (!isset($heldStageIds[$stageId]) && $stageId < $maxHeldStageId)
			{
				throw new StageMutationLockException(
					self::ERROR_LOCK_ORDER,
					'Stage mutation locks must be acquired in ascending order.',
				);
			}
		}
	}

	private static function assertTargetStagesExist(Connection $connection, array $stageIds): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$sql = sprintf(
				'SELECT ID FROM %s WHERE ID IN (%s) ORDER BY ID ASC FOR UPDATE',
				StagesTable::getTableName(),
				implode(',', $stageIds),
			);
			$rows = $connection->query($sql)->fetchAll();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		if (count($rows) !== count($stageIds))
		{
			throw new SqlQueryException('Target stage is unavailable.');
		}
	}

	private static function finishTransaction(int $connectionId): void
	{
		$depth = (self::$transactionDepth[$connectionId] ?? 1) - 1;
		if ($depth > 0)
		{
			self::$transactionDepth[$connectionId] = $depth;

			return;
		}

		unset(self::$transactionDepth[$connectionId]);
		unset(self::$transactionTargetStageIds[$connectionId]);
	}
}

class StageMutationLockException extends RuntimeException
{
	public function __construct(
		private readonly string $errorCode = StageMutationLock::ERROR_LOCK_TIMEOUT,
		string $message = 'Stage mutation lock could not be acquired.',
	)
	{
		parent::__construct($message);
	}

	public function getErrorCode(): string
	{
		return $this->errorCode;
	}
}
