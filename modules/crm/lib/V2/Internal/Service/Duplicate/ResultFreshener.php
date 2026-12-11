<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchRunTable;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\ExclusionRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchGroupRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;

class ResultFreshener
{
	private const LOCK_TIMEOUT = 5;
	private const WRITE_CHUNK_SIZE = 500;
	private const MAX_SYNCHRONOUS_REFRESH_ITEMS = 1000;

	public function __construct(
		private readonly SearchRunRepository $runs = new SearchRunRepository(),
		private readonly SearchGroupRepository $groups = new SearchGroupRepository(),
		private readonly ExclusionRepository $exclusions = new ExclusionRepository(),
		private readonly GroupRebuilder $rebuilder = new GroupRebuilder(),
		private readonly RunLock $lock = new RunLock(),
	)
	{
	}

	public function dismiss(int $userId, int $entityTypeId, int $runId, int $groupId, int $entityId): int
	{
		$this->withTypeStorageLock($entityTypeId, function() use ($userId, $entityTypeId, $runId, $groupId, $entityId): void {
			if ($this->withMasterOnly(fn(): bool => $this->runs->hasActiveByType($entityTypeId)))
			{
				throw new DuplicateSearchRunAlreadyActiveException();
			}

			$run = $this->runs->getById($runId);
			if (
				$userId <= 0
				|| $run === null
				|| (int)$run['USER_ID'] !== $userId
				|| (int)$run['ENTITY_TYPE_ID'] !== $entityTypeId
				|| !$this->groups->hasGroupEntity($runId, $groupId, $entityId)
			)
			{
				throw new ArgumentException('The entity is not a member of the requested result group');
			}

			$this->transaction(function() use ($userId, $entityTypeId, $entityId): void {
				$this->exclusions->addIfAbsent($userId, $entityTypeId, $entityId);
				$this->groups->staleAndDetachEntity($entityTypeId, $entityId);
			});
		});

		try
		{
			return $this->refreshGroup($runId, $groupId);
		}
		catch (ResultRefreshLimitExceededException)
		{
			return $this->runs->getFoundGroups($runId);
		}
	}

	public function refreshGroup(int $runId, int $groupId): int
	{
		$initialRun = $this->withMasterOnly(fn(): ?array => $this->runs->getById($runId));
		if ($initialRun === null)
		{
			throw new ArgumentException('The requested result group does not exist');
		}

		[$run, $familyGroupIds, $memberIds, $orderGroupId, $components] = $this->withRunLock(
			$runId,
			function() use ($runId, $groupId): array {
			$run = $this->withMasterOnly(fn(): ?array => $this->runs->getById($runId));
			if (
				$run === null
				|| $this->withMasterOnly(fn(): ?bool => $this->groups->isGroupStale($runId, $groupId)) === null
			)
			{
				throw new ArgumentException('The requested result group does not exist');
			}

			$orderGroupId = $this->withMasterOnly(fn(): int => $this->groups->getOrderGroupId($runId, $groupId));
			$orderGroupId = $orderGroupId > 0 ? $orderGroupId : $groupId;
			[$familyGroupIds, $memberIds] = $this->readFamily($runId, $orderGroupId);
			$components = $this->rebuilder->build($run, $familyGroupIds[0], $memberIds);

			return [$run, $familyGroupIds, $memberIds, $orderGroupId, $components];
		});

		return $this->withTypeStorageLock((int)$initialRun['ENTITY_TYPE_ID'], function() use (
			$runId,
			$run,
			$familyGroupIds,
			$memberIds,
			$orderGroupId,
			$components,
		): int {
			if ($this->withMasterOnly(fn(): ?array => $this->runs->getById($runId)) === null)
			{
				throw new ArgumentException('The requested result group does not exist');
			}

			[$currentFamilyGroupIds, $currentMemberIds] = $this->readFamily($runId, $orderGroupId);
			$storedMemberIds = $currentMemberIds;
			$excludedEntityIds = $this->withMasterOnly(fn(): array => $this->exclusions->findExcluded(
				(int)$run['ENTITY_TYPE_ID'], $currentMemberIds,
			));
			$currentMemberIds = array_values(array_filter(
				$currentMemberIds,
				static fn(int $entityId): bool => !isset($excludedEntityIds[$entityId]),
			));
			if ($currentMemberIds !== $memberIds || $currentFamilyGroupIds !== $familyGroupIds)
			{
				$memberIds = $currentMemberIds;
				$familyGroupIds = $currentFamilyGroupIds;
				$components = $this->rebuilder->build($run, $familyGroupIds[0], $memberIds);
			}

			$pending = [];
			$writeBatch = function() use ($runId, $orderGroupId, &$components, &$pending): void {
				$this->transaction(function() use ($runId, $orderGroupId, &$components, &$pending): void {
					$created = 0;
					$rows = [];
					foreach ($pending as [$index, $memberId])
					{
						if ($components[$index]['groupId'] === null)
						{
							$components[$index]['groupId'] = $this->groups->createGroupRecord(
								$runId,
								true,
								$orderGroupId,
							);
							++$created;
						}
						$rows[] = [
							'ENTITY_ID' => $memberId,
							'GROUP_ID' => $components[$index]['groupId'],
							'MATCH_VALUES' => (string)json_encode(
								$components[$index]['matchValues'][$memberId],
								JSON_UNESCAPED_UNICODE,
							),
						];
					}
					$this->groups->attachBatch($runId, $rows, true);
					if ($created > 0)
					{
						$this->runs->adjustFoundGroups($runId, $created);
					}
				}, $runId);
				$pending = [];
			};
			foreach ($components as $index => $component)
			{
				foreach ($component['members'] as $memberId)
				{
					$pending[] = [$index, $memberId];
					if (count($pending) === self::WRITE_CHUNK_SIZE)
					{
						$writeBatch();
					}
				}
			}
			if ($pending !== [])
			{
				$writeBatch();
			}

			$rebuiltMemberIds = [];
			foreach ($components as $component)
			{
				array_push($rebuiltMemberIds, ...$component['members']);
			}
			$detachedIds = array_values(array_diff($storedMemberIds, $rebuiltMemberIds));
			foreach (array_chunk($detachedIds, self::WRITE_CHUNK_SIZE) as $chunk)
			{
				$this->transaction(function() use ($runId, $chunk): void {
					$this->groups->detach($runId, $chunk);
				}, $runId);
			}

			$retainedGroupIds = array_column($components, 'groupId');
			$obsoleteGroupIds = array_values(array_diff($familyGroupIds, $retainedGroupIds));
			foreach (array_chunk($obsoleteGroupIds, self::WRITE_CHUNK_SIZE) as $chunk)
			{
				$this->transaction(function() use ($runId, $chunk): void {
					$removed = 0;
					foreach ($chunk as $obsoleteGroupId)
					{
						$removed += (int)$this->groups->deleteGroup($runId, $obsoleteGroupId);
					}
					if ($removed > 0)
					{
						$this->runs->adjustFoundGroups($runId, -$removed);
					}
				}, $runId);
			}

			$this->transaction(fn() => $this->groups->setGroupsStale(
				$runId,
				$retainedGroupIds,
				false,
			), $runId);

			return $this->withMasterOnly(fn(): int => $this->runs->getFoundGroups($runId));
		});
	}

	/** @return array{0: list<int>, 1: list<int>} */
	private function readFamily(int $runId, int $orderGroupId): array
	{
		$family = $this->withMasterOnly(fn(): array => $this->groups->getFamilyGroups(
			$runId, $orderGroupId, self::MAX_SYNCHRONOUS_REFRESH_ITEMS + 1,
		));
		if ($family === [])
		{
			throw new ArgumentException('The requested result group does not exist');
		}
		if (count($family) > self::MAX_SYNCHRONOUS_REFRESH_ITEMS)
		{
			throw new ResultRefreshLimitExceededException();
		}
		$groupIds = array_column($family, 'ID');
		foreach (array_chunk($groupIds, self::WRITE_CHUNK_SIZE) as $chunk)
		{
			$this->transaction(fn() => $this->groups->setGroupsStale($runId, $chunk, true), $runId);
		}
		if (array_sum(array_column($family, 'ITEM_COUNT')) > self::MAX_SYNCHRONOUS_REFRESH_ITEMS)
		{
			throw new ResultRefreshLimitExceededException();
		}

		$memberIds = $this->withMasterOnly(function() use ($runId, $groupIds): array {
			$ids = [];
			foreach ($groupIds as $id)
			{
				array_push($ids, ...$this->groups->getGroupEntityIds($runId, $id));
				if (count($ids) > self::MAX_SYNCHRONOUS_REFRESH_ITEMS)
				{
					throw new ResultRefreshLimitExceededException();
				}
			}
			sort($ids, SORT_NUMERIC);

			return $ids;
		});

		return [$groupIds, $memberIds];
	}

	private function withMasterOnly(callable $callback): mixed
	{
		$connectionPool = Application::getInstance()->getConnectionPool();
		$connectionPool->useMasterOnly(true);

		try
		{
			return $callback();
		}
		finally
		{
			$connectionPool->useMasterOnly(false);
		}
	}

	private function withTypeStorageLock(int $entityTypeId, callable $callback): mixed
	{
		$connection = Application::getConnection();
		$lockName = $this->lock->buildTypeStorageLockName($entityTypeId);
		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			throw new \RuntimeException('Could not acquire duplicate type storage lock');
		}

		try
		{
			return $callback();
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	private function withRunLock(int $runId, callable $callback): mixed
	{
		$connection = Application::getConnection();
		$lockName = $this->lock->buildPassLockName($runId);
		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			throw new \RuntimeException('Could not acquire result refresh lock');
		}

		try
		{
			return $callback();
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	private function transaction(callable $callback, ?int $runId = null): mixed
	{
		return $this->withMasterOnly(function() use ($callback, $runId): mixed {
			$connection = Application::getConnection();
			$connection->startTransaction();
			try
			{
				if ($runId !== null)
				{
					$helper = $connection->getSqlHelper();
					$runTable = $helper->quote(SearchRunTable::getTableName());
					$id = $helper->quote('ID');
					$row = $connection->query("SELECT {$id} FROM {$runTable} WHERE {$id} = {$runId} FOR UPDATE")->fetch();
					$run = is_array($row) ? $this->runs->getById($runId) : null;
					if ($run === null || !$this->runs->isResultReadable($run))
					{
						throw new ArgumentException('The requested result group does not exist');
					}
				}

				$result = $callback();
				$connection->commitTransaction();

				return $result;
			}
			catch (\Throwable $error)
			{
				$connection->rollbackTransaction();
				throw $error;
			}
		});
	}
}
