<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Tasks\Kanban\StageMutationLock;
use Bitrix\Tasks\Kanban\StagesTable;
use Bitrix\Tasks\Kanban\TaskStageTable;
use RuntimeException;
use Throwable;

class TaskStageRepository implements TaskStageRepositoryInterface
{
	private const MAX_SNAPSHOT_RETRIES = 5;
	private const NESTED_ROLLBACK_MESSAGE = 'Nested rollbacks are unsupported.';

	public function __construct(
		private readonly StageMutationLock $stageMutationLock = new StageMutationLock(),
	)
	{
	}

	public function getById(int $id): ?array
	{
		$row = TaskStageTable::query()
			->setSelect(['TASK_ID', 'STAGE_ID'])
			->where('ID', $id)
			->fetch()
		;

		if (!is_array($row))
		{
			return null;
		}

		return $row;
	}

	public function add(int $taskId, int $stageId): int
	{
		return $this->runWithRelationLocks(
			static fn (): array => [],
			[$stageId],
			function () use ($taskId, $stageId): int {
				$this->assertStageExists($stageId);
				$data = [
					'TASK_ID' => $taskId,
					'STAGE_ID' => $stageId,
				];

				$result = TaskStageTable::add($data);
				if (!$result->isSuccess())
				{
					throw new SqlQueryException($result->getError()?->getMessage());
				}
				$this->stageMutationLock->rememberTargetsForCommit([$stageId]);

				return (int)$result->getId();
			},
		);
	}

	public function update(int $id, int $stageId): void
	{
		$this->runWithRelationLocks(
			fn (): array => $this->getStageIdsByIds([$id]),
			[$stageId],
			function () use ($id, $stageId): void {
				$this->assertStageExists($stageId);
				$result = TaskStageTable::update($id, ['STAGE_ID' => $stageId]);
				if (!$result->isSuccess())
				{
					throw new SqlQueryException($result->getError()?->getMessage());
				}
				$this->stageMutationLock->rememberTargetsForCommit([$stageId]);
			},
		);
	}

	public function updateBatch(array $ids, int $stageId, ?callable $afterUpdate = null): void
	{
		$ids = $this->normalizeIds($ids);
		if ($ids === [])
		{
			return;
		}

		$this->runWithRelationLocks(
			fn (): array => $this->getStageIdsByIds($ids),
			[$stageId],
			function () use ($ids, $stageId, $afterUpdate): void {
				$this->assertStageExists($stageId);
				$this->updateBatchAtomically($ids, $stageId, $afterUpdate);
				$this->stageMutationLock->rememberTargetsForCommit([$stageId]);
			},
		);
	}

	public function upsert(int $taskId, int $stageId): int
	{
		return $this->runWithRelationLocks(
			static fn (): array => [],
			[$stageId],
			function () use ($taskId, $stageId): int {
				$this->assertStageExists($stageId);
				$result = TaskStageTable::addMerge(['TASK_ID' => $taskId, 'STAGE_ID' => $stageId]);

				if (!$result->isSuccess())
				{
					throw new SqlQueryException($result->getError()?->getMessage());
				}
				$this->stageMutationLock->rememberTargetsForCommit([$stageId]);

				return (int)$result->getId();
			},
		);
	}

	public function deleteById(int ...$ids): void
	{
		if ($ids === [])
		{
			return;
		}

		$this->runWithRelationLocks(
			fn (): array => $this->getStageIdsByIds($ids),
			[],
			static function () use ($ids): void {
				TaskStageTable::deleteByFilter(['@ID' => $ids]);
			},
		);
	}

	public function deleteByTaskId(int $taskId): void
	{
		$this->runWithRelationLocks(
			fn (): array => $this->getStageIdsByTaskId($taskId),
			[],
			static function () use ($taskId): void {
				TaskStageTable::deleteByFilter(['TASK_ID' => $taskId]);
			},
		);
	}

	public function deleteByStageId(int $stageId): void
	{
		$this->runWithRelationLocks(
			static fn (): array => [$stageId],
			[$stageId],
			static function () use ($stageId): void {
				TaskStageTable::deleteByFilter(['STAGE_ID' => $stageId]);
			},
		);
	}

	private function runWithRelationLocks(
		callable $currentStageIds,
		array $additionalStageIds,
		callable $operation,
	): mixed
	{
		for ($attempt = 0; $attempt < self::MAX_SNAPSHOT_RETRIES; $attempt++)
		{
			$stageIds = $this->normalizeStageIds(array_merge($currentStageIds(), $additionalStageIds));

			try
			{
				return $this->stageMutationLock->run(
					$stageIds,
					function () use ($currentStageIds, $additionalStageIds, $stageIds, $operation): mixed {
						$lockedStageIds = $this->normalizeStageIds(
							array_merge($currentStageIds(), $additionalStageIds),
						);
						if ($lockedStageIds !== $stageIds)
						{
							throw new StageRelationSnapshotChanged();
						}

						return $operation();
					},
				);
			}
			catch (StageRelationSnapshotChanged)
			{
				continue;
			}
		}

		throw new SqlQueryException('Stage relation changed during mutation.');
	}

	private function assertStageExists(int $stageId): void
	{
		$stage = StagesTable::query()
			->setSelect(['ID'])
			->where('ID', $stageId)
			->setLimit(1)
			->fetch()
		;
		if (!is_array($stage))
		{
			throw new SqlQueryException('Target stage is unavailable.');
		}
	}

	private function updateBatchAtomically(array $ids, int $stageId, ?callable $afterUpdate): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$this->updateRelations($ids, $stageId);
		}
		catch (DuplicateEntryException)
		{
			$this->rollback($connection);
			$this->updateBatchWithDuplicateCleanup($ids, $stageId, $afterUpdate);

			return;
		}
		catch (Throwable $exception)
		{
			$this->rollback($connection);

			throw $exception;
		}

		try
		{
			if ($afterUpdate !== null)
			{
				$afterUpdate([]);
			}

			$connection->commitTransaction();
		}
		catch (Throwable $exception)
		{
			$this->rollback($connection);

			throw $exception;
		}
	}

	private function updateBatchWithDuplicateCleanup(
		array $ids,
		int $stageId,
		?callable $afterUpdate,
	): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			[$updateIds, $deferredDeleteIds] = $this->buildBatchUpdatePlan($ids, $stageId);
			$this->updateRelations($updateIds, $stageId);
			$deleteIds = $afterUpdate === null
				? $deferredDeleteIds
				: $afterUpdate($deferredDeleteIds);
			if (!is_array($deleteIds))
			{
				$deleteIds = $deferredDeleteIds;
			}
			$this->deleteRelations(array_values(array_intersect($deferredDeleteIds, $deleteIds)));
			$connection->commitTransaction();
		}
		catch (Throwable $exception)
		{
			$this->rollback($connection);

			throw $exception;
		}
	}

	private function rollback(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException $exception)
		{
			// MySQL rolls back to the savepoint before reporting a nested rollback as unsupported.
			if ($exception->getMessage() !== self::NESTED_ROLLBACK_MESSAGE)
			{
				throw $exception;
			}
		}
	}

	private function buildBatchUpdatePlan(array $ids, int $stageId): array
	{
		$relations = TaskStageTable::query()
			->setSelect(['ID', 'TASK_ID'])
			->whereIn('ID', $ids)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;
		if ($relations === [])
		{
			return [[], []];
		}

		$relationsByTask = [];
		foreach ($relations as $relation)
		{
			$relationsByTask[(int)$relation['TASK_ID']][] = (int)$relation['ID'];
		}

		$targetRelationIds = [];
		$targetRelations = TaskStageTable::query()
			->setSelect(['ID', 'TASK_ID'])
			->whereIn('TASK_ID', array_keys($relationsByTask))
			->where('STAGE_ID', $stageId)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;
		foreach ($targetRelations as $targetRelation)
		{
			$targetRelationIds[(int)$targetRelation['TASK_ID']] = (int)$targetRelation['ID'];
		}

		$updateIds = [];
		$deleteIds = [];
		foreach ($relationsByTask as $taskId => $relationIds)
		{
			$targetRelationId = $targetRelationIds[$taskId] ?? 0;
			if ($targetRelationId > 0)
			{
				foreach ($relationIds as $relationId)
				{
					if ($relationId !== $targetRelationId)
					{
						$deleteIds[] = $relationId;
					}
				}

				continue;
			}

			$updateIds[] = array_shift($relationIds);
			array_push($deleteIds, ...$relationIds);
		}

		return [$updateIds, $deleteIds];
	}

	protected function updateRelations(array $ids, int $stageId): void
	{
		if ($ids === [])
		{
			return;
		}

		$result = TaskStageTable::updateMulti($ids, ['STAGE_ID' => $stageId]);
		if (!$result->isSuccess())
		{
			throw new SqlQueryException($result->getError()?->getMessage());
		}
	}

	protected function deleteRelations(array $ids): void
	{
		if ($ids !== [])
		{
			TaskStageTable::deleteByFilter(['@ID' => $ids]);
		}
	}

	private function getStageIdsByIds(array $ids): array
	{
		return array_column(
			TaskStageTable::query()
				->setSelect(['STAGE_ID'])
				->whereIn('ID', $ids)
				->fetchAll(),
			'STAGE_ID',
		);
	}

	private function getStageIdsByTaskId(int $taskId): array
	{
		return array_column(
			TaskStageTable::query()
				->setSelect(['STAGE_ID'])
				->where('TASK_ID', $taskId)
				->fetchAll(),
			'STAGE_ID',
		);
	}

	private function normalizeStageIds(array $stageIds): array
	{
		$stageIds = array_values(array_filter(
			array_unique(array_map('intval', $stageIds)),
			static fn (int $stageId): bool => $stageId > 0,
		));
		sort($stageIds, SORT_NUMERIC);

		return $stageIds;
	}

	private function normalizeIds(array $ids): array
	{
		$ids = array_values(array_filter(
			array_unique(array_map('intval', $ids)),
			static fn (int $id): bool => $id > 0,
		));
		sort($ids, SORT_NUMERIC);

		return $ids;
	}
}

final class StageRelationSnapshotChanged extends RuntimeException
{
}
