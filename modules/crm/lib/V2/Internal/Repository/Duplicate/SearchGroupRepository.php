<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Duplicate;

use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchRunTable;
use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchTableFactory;
use Bitrix\Crm\V2\Internal\Service\Duplicate\SearchStorageSchema;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;

class SearchGroupRepository
{
	/** Identifiers per `IN (…)`: a run can hold hundreds of thousands of membership rows. */
	private const READ_CHUNK_SIZE = 500;

	/** @var array<int, array{0: class-string, 1: class-string}> */
	private array $tablesByRun = [];

	/**
	 * One query for the whole list: which of these records already belong to a group of this run.
	 *
	 * @param int[] $entityIds
	 * @return array<int, int> entityId => groupId
	 */
	public function findGroupIds(int $runId, array $entityIds): array
	{
		if ($entityIds === [])
		{
			return [];
		}
	[, $memberTable] = $this->tablesForRun($runId);

		$rows = $memberTable::query()
			->addSelect('ENTITY_ID')
			->addSelect('GROUP_ID')
			->where('RUN_ID', $runId)
			->whereIn('ENTITY_ID', $entityIds)
			->fetchAll()
		;

		$map = [];
		foreach ($rows as $row)
		{
			$map[(int)$row['ENTITY_ID']] = (int)$row['GROUP_ID'];
		}

		return $map;
	}

	/** @param array<int, array{ENTITY_ID: int, GROUP_ID: int, MATCH_VALUES: string}> $rows */
	public function attachBatch(int $runId, array $rows, bool $isStale = false): void
	{
		if ($rows === [])
		{
			return;
		}
		$this->lockRunRow($runId);
		[$groupTable, $memberTable] = $this->tablesForRun($runId);

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$previousGroups = $this->findGroupIds($runId, array_column($rows, 'ENTITY_ID'));
		$changes = [];
		$seen = [];

		$groupRows = [];
		$memberRows = [];
		foreach ($rows as $row)
		{
			$groupId = (int)$row['GROUP_ID'];
			$entityId = (int)$row['ENTITY_ID'];
			$previousGroupId = $seen[$entityId] ?? $previousGroups[$entityId] ?? null;
			if ($previousGroupId !== $groupId)
			{
				if ($previousGroupId !== null)
				{
					$changes[$previousGroupId] = ($changes[$previousGroupId] ?? 0) - 1;
				}
				$changes[$groupId] = ($changes[$groupId] ?? 0) + 1;
			}
			$seen[$entityId] = $groupId;
			$groupRows[$groupId] = [
				'RUN_ID' => $runId,
				'ID' => $groupId,
				'IS_STALE' => $isStale,
			];
			$memberRows[] = [
				'RUN_ID' => $runId,
				'ENTITY_ID' => $row['ENTITY_ID'],
				'GROUP_ID' => $groupId,
				'MATCH_VALUES' => $row['MATCH_VALUES'],
			];
		}

		if ($groupRows !== [])
		{
			$existingIds = array_column($groupTable::query()
				->setSelect(['ID'])
				->where('RUN_ID', $runId)
				->whereIn('ID', array_keys($groupRows))
				->fetchAll(), 'ID');
			$existingIds = array_fill_keys(array_map('intval', $existingIds), true);
			$missingRows = array_values(array_filter(
				$groupRows,
				static fn(array $row): bool => !isset($existingIds[(int)$row['ID']]),
			));
			$result = $missingRows === [] ? null : $groupTable::addMulti($missingRows, true);
			if ($result !== null && !$result->isSuccess())
			{
				throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
			}
		}

		foreach ($helper->prepareMergeMultiple(
			$memberTable::getTableName(),
			['RUN_ID', 'ENTITY_ID'],
			$memberRows,
		) as $query)
		{
			$connection->queryExecute($query);
		}
		$this->adjustGroupCounts($runId, $changes);
	}

	/**
	 * One update reassigns every member of the source group to the target group. A row-by-row
	 * rebind would turn a merge of a large component into a quadratic pass.
	 */
	public function mergeGroups(int $runId, int $targetGroupId, int $sourceGroupId): void
	{
		if ($targetGroupId === $sourceGroupId)
		{
			return;
		}
		$this->lockRunRow($runId);
		[$groupTable, $memberTable] = $this->tablesForRun($runId);
		$sourceCount = $this->countGroupItems($runId, $sourceGroupId);

		$table = $memberTable::getTableName();
		Application::getConnection()->queryExecute(
			"UPDATE {$table} SET GROUP_ID = {$targetGroupId} WHERE RUN_ID = {$runId} AND GROUP_ID = {$sourceGroupId}"
		);
		$this->adjustGroupCounts($runId, [$targetGroupId => $sourceCount]);
		$table = $groupTable::getTableName();
		Application::getConnection()->queryExecute(
			"DELETE FROM {$table} WHERE RUN_ID = {$runId} AND ID = {$sourceGroupId}"
		);
	}

	public function countGroupItems(int $runId, int $groupId): int
	{
		[$groupTable] = $this->tablesForRun($runId);
		$row = $groupTable::query()->setSelect(['ITEM_COUNT'])->where('RUN_ID', $runId)->where('ID', $groupId)->fetch();

		return (int)($row['ITEM_COUNT'] ?? 0);
	}

	/**
	 * @param int[] $groupIds
	 * @return array<int, array{ORDER_GROUP_ID: int, ITEM_COUNT: int}> groupId => metadata
	 */
	public function getGroupMergeMetadata(int $runId, array $groupIds): array
	{
		[$groupTable] = $this->tablesForRun($runId);
		$metadata = [];
		foreach (array_chunk(array_values(array_unique($groupIds)), self::READ_CHUNK_SIZE) as $chunk)
		{
			$rows = $groupTable::query()
				->setSelect(['ID', 'ORDER_GROUP_ID', 'ITEM_COUNT'])
				->where('RUN_ID', $runId)
				->whereIn('ID', $chunk)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$groupId = (int)$row['ID'];
				$metadata[$groupId] = [
					'ORDER_GROUP_ID' => (int)$row['ORDER_GROUP_ID'],
					'ITEM_COUNT' => (int)$row['ITEM_COUNT'],
				];
			}
		}

		return $metadata;
	}

	public function setOrderGroupId(int $runId, int $groupId, int $orderGroupId): void
	{
		[$groupTable] = $this->tablesForRun($runId);
		$table = $groupTable::getTableName();
		Application::getConnection()->queryExecute(
			"UPDATE {$table} SET ORDER_GROUP_ID = {$orderGroupId} WHERE RUN_ID = {$runId} AND ID = {$groupId}",
		);
	}

	/**
	 * A page of group records (not member rows), including stale anchors with no members.
	 * Cursored by the effective order group and ID so the continuation stays stable when membership changes.
	 *
	 * @return array<int, array{GROUP_ID: int, ORDER_GROUP_ID: int, ITEM_COUNT: int, IS_STALE: bool}>
	 */
	public function getGroupsPage(
		int $runId,
		int $limit,
		int $afterGroupId = 0,
		int $afterOrderGroupId = 0,
	): array
	{
		[$groupTable] = $this->tablesForRun($runId);
		$limit = max($limit, 1);
		$groupRows = $groupTable::query()
			->addSelect('ID', 'GROUP_ID')
			->addSelect('ORDER_GROUP_ID')
			->addSelect('IS_STALE')
			->addSelect('ITEM_COUNT')
			->where('RUN_ID', $runId)
			->addOrder('ORDER_GROUP_ID')
			->addOrder('ID')
			->setLimit($limit)
		;
		if ($afterOrderGroupId > 0 || $afterGroupId > 0)
		{
			$groupRows->where(Query::filter()
				->logic('or')
				->where('ORDER_GROUP_ID', '>', $afterOrderGroupId)
				->where(Query::filter()
					->where('ORDER_GROUP_ID', $afterOrderGroupId)
					->where('ID', '>', $afterGroupId)
				)
			);
		}

		$rows = $groupRows->fetchAll();

		$groups = [];
		foreach ($rows as $row)
		{
			$groupId = (int)$row['GROUP_ID'];
			$groups[$groupId] = [
				'GROUP_ID' => $groupId,
				'ORDER_GROUP_ID' => (int)$row['ORDER_GROUP_ID'],
				'ITEM_COUNT' => (int)$row['ITEM_COUNT'],
				'IS_STALE' => self::isStaleFlag($row['IS_STALE']),
			];
		}

		return array_values($groups);
	}

	/** A page ordered by the group identity, used by auto-merge checkpoints. */
	public function getGroupsPageById(int $runId, int $limit, int $afterGroupId = 0): array
	{
		[$groupTable] = $this->tablesForRun($runId);
		$groupRows = $groupTable::query()
			->addSelect('ID', 'GROUP_ID')
			->addSelect('IS_STALE')
			->addSelect('ITEM_COUNT')
			->where('RUN_ID', $runId)
			->addOrder('ID')
			->setLimit($limit)
		;

		if ($afterGroupId > 0)
		{
			$groupRows->where('ID', '>', $afterGroupId);
		}

		$groups = [];
		foreach ($groupRows->fetchAll() as $row)
		{
			$groupId = (int)$row['GROUP_ID'];
			$groups[$groupId] = [
				'GROUP_ID' => $groupId,
				'ITEM_COUNT' => (int)$row['ITEM_COUNT'],
				'IS_STALE' => self::isStaleFlag($row['IS_STALE']),
			];
		}

		return array_values($groups);
	}

	/**
	 * A page of a single group's members, cursored by ENTITY_ID: a group can hold tens of
	 * thousands of records, so it can never be handed back in one response.
	 *
	 * @return array<int, array{ENTITY_ID: int, MATCH_VALUES: string}>
	 */
	public function getGroupItems(int $runId, int $groupId, int $afterEntityId, int $limit): array
	{
		[, $memberTable] = $this->tablesForRun($runId);
		$query = $memberTable::query()
			->addSelect('ENTITY_ID')
			->addSelect('MATCH_VALUES')
			->where('RUN_ID', $runId)
			->where('GROUP_ID', $groupId)
			->addOrder('ENTITY_ID')
			->setLimit($limit)
		;

		if ($afterEntityId > 0)
		{
			$query->where('ENTITY_ID', '>', $afterEntityId);
		}

		return $query->fetchAll();
	}

	/**
	 * Members of the requested result groups, ordered exactly as a result page needs them. The
	 * result list is paged by group id, so reading memberships only for that page must not fall
	 * back to the whole-run scan used by the legacy offset reader.
	 *
	 * @param int[] $groupIds
	 * @return array<int, int[]> groupId => entityIds, both ascending
	 */
	public function getGroupEntityIdsByGroupIds(int $runId, array $groupIds): array
	{
		[, $memberTable] = $this->tablesForRun($runId);
		$byGroup = [];
		foreach (array_chunk(array_values(array_unique($groupIds)), self::READ_CHUNK_SIZE) as $chunk)
		{
			$rows = $memberTable::query()
				->addSelect('GROUP_ID')
				->addSelect('ENTITY_ID')
				->where('RUN_ID', $runId)
				->whereIn('GROUP_ID', $chunk)
				->addOrder('GROUP_ID')
				->addOrder('ENTITY_ID')
				->exec()
			;

			while ($row = $rows->fetch())
			{
				$byGroup[(int)$row['GROUP_ID']][] = (int)$row['ENTITY_ID'];
			}
		}

		return $byGroup;
	}

	/**
	 * A bounded page of members across several result groups, ordered by (group, entity).
	 *
	 * @param int[] $groupIds
	 * @return array<int, array{GROUP_ID: int, ENTITY_ID: int}>
	 */
	public function getGroupMembersPageForGroups(
		int $runId,
		array $groupIds,
		int $afterGroupId,
		int $afterEntityId,
		int $limit,
	): array
	{
		if ($groupIds === [])
		{
			return [];
		}

		[, $memberTable] = $this->tablesForRun($runId);
		$query = $memberTable::query()
			->addSelect('GROUP_ID')
			->addSelect('ENTITY_ID')
			->where('RUN_ID', $runId)
			->whereIn('GROUP_ID', array_values(array_unique($groupIds)))
			->addOrder('GROUP_ID')
			->addOrder('ENTITY_ID')
			->setLimit(max($limit, 1))
		;
		if ($afterGroupId > 0)
		{
			$query->where(Query::filter()
				->logic('or')
				->where('GROUP_ID', '>', $afterGroupId)
				->where(Query::filter()
					->where('GROUP_ID', $afterGroupId)
					->where('ENTITY_ID', '>', $afterEntityId)
				)
			);
		}

		$rows = [];
		foreach ($query->fetchAll() as $row)
		{
			$rows[] = ['GROUP_ID' => (int)$row['GROUP_ID'], 'ENTITY_ID' => (int)$row['ENTITY_ID']];
		}

		return $rows;
	}

	/**
	 * Every member of one group, as bare identifiers, ascending. A group has no size cap, so its
	 * matched values are read for the page a response shows, never for the group as a whole.
	 *
	 * @return int[]
	 */
	public function getGroupEntityIds(int $runId, int $groupId): array
	{
		[, $memberTable] = $this->tablesForRun($runId);
		$rows = $memberTable::query()
			->addSelect('ENTITY_ID')
			->where('RUN_ID', $runId)
			->where('GROUP_ID', $groupId)
			->addOrder('ENTITY_ID')
			->exec()
		;

		$entityIds = [];
		while ($row = $rows->fetch())
		{
			$entityIds[] = (int)$row['ENTITY_ID'];
		}

		return $entityIds;
	}

	/**
	 * The values that put the given records into their group. One row per record per run
	 * (RUN_ID + ENTITY_ID is the primary key), so the result is keyed by record.
	 *
	 * @param int[] $entityIds
	 * @return array<int, string> entityId => MATCH_VALUES
	 */
	public function getMatchValues(int $runId, array $entityIds): array
	{
		[, $memberTable] = $this->tablesForRun($runId);
		$values = [];
		foreach (array_chunk(array_unique($entityIds), self::READ_CHUNK_SIZE) as $chunk)
		{
			$rows = $memberTable::query()
				->addSelect('ENTITY_ID')
				->addSelect('MATCH_VALUES')
				->where('RUN_ID', $runId)
				->whereIn('ENTITY_ID', $chunk)
				->exec()
			;

			while ($row = $rows->fetch())
			{
				$values[(int)$row['ENTITY_ID']] = (string)$row['MATCH_VALUES'];
			}
		}

		return $values;
	}

	public function countGroups(int $runId): int
	{
		[$groupTable] = $this->tablesForRun($runId);
		$row = $groupTable::query()
			->registerRuntimeField(new ExpressionField('GROUP_COUNT', 'COUNT(1)'))
			->addSelect('GROUP_COUNT')
			->where('RUN_ID', $runId)
			->fetch()
		;

		return (int)($row['GROUP_COUNT'] ?? 0);
	}

	/** Assigns the initial display order once grouping is complete. */
	public function initializeGroupOrderIds(int $runId): void
	{
		[$groupTable] = $this->tablesForRun($runId);
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote($groupTable::getTableName());
		$connection->queryExecute(
			"UPDATE {$table} SET ORDER_GROUP_ID = ID WHERE RUN_ID = {$runId} AND ORDER_GROUP_ID = 0"
		);
	}

	/** Removes the supplied entity IDs from one run's stored result. */
	public function detach(int $runId, array $entityIds): void
	{
		if ($entityIds === [])
		{
			return;
		}
		$this->lockRunRow($runId);
		[, $memberTable] = $this->tablesForRun($runId);
		$table = Application::getConnection()->getSqlHelper()->quote($memberTable::getTableName());
		foreach (array_chunk(array_values(array_unique(array_map('intval', $entityIds))), self::READ_CHUNK_SIZE) as $chunk)
		{
			$changes = [];
			foreach ($this->findGroupIds($runId, $chunk) as $groupId)
			{
				$changes[$groupId] = ($changes[$groupId] ?? 0) - 1;
			}
			$ids = implode(',', $chunk);
			Application::getConnection()->queryExecute(
				"DELETE FROM {$table} WHERE RUN_ID = {$runId} AND ENTITY_ID IN ({$ids})"
			);
			$this->adjustGroupCounts($runId, $changes);
		}
	}

	/** Membership writes and their counter updates must share the caller's transaction. */
	private function lockRunRow(int $runId): void
	{
		$connection = Application::getConnection();
		$table = $connection->getSqlHelper()->quote(SearchRunTable::getTableName());
		$connection->query("SELECT ID FROM {$table} WHERE ID = {$runId} FOR UPDATE")->fetch();
	}

	/** @param array<int, int> $changes */
	private function adjustGroupCounts(int $runId, array $changes): void
	{
		$changes = array_filter($changes, static fn(int $delta): bool => $delta !== 0);
		if ($changes === [])
		{
			return;
		}

		[$groupTable] = $this->tablesForRun($runId);
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote($groupTable::getTableName());
		$idField = $helper->quote('ID');
		$itemCountField = $helper->quote('ITEM_COUNT');
		$runIdField = $helper->quote('RUN_ID');
		$cases = [];
		$groupIds = [];
		foreach ($changes as $groupId => $delta)
		{
			$groupId = (int)$groupId;
			$cases[] = "WHEN {$groupId} THEN ({$delta})";
			$groupIds[] = $groupId;
		}

		$connection->queryExecute(
			"UPDATE {$table} SET {$itemCountField} = {$itemCountField} + CASE {$idField} "
			. implode(' ', $cases) . " ELSE 0 END WHERE {$runIdField} = {$runId} "
			. "AND {$idField} IN (" . implode(',', $groupIds) . ')',
		);
	}

	public function deleteGroup(int $runId, int $groupId): bool
	{
		$this->lockRunRow($runId);
		[$groupTable, $memberTable] = $this->tablesForRun($runId);
		$connection = Application::getConnection();
		$memberTableName = $connection->getSqlHelper()->quote($memberTable::getTableName());
		$connection->queryExecute(
			"DELETE FROM {$memberTableName} WHERE RUN_ID = {$runId} AND GROUP_ID = {$groupId}"
		);
		$table = $groupTable::getTableName();
		$connection->queryExecute("DELETE FROM {$table} WHERE RUN_ID = {$runId} AND ID = {$groupId}");

		return $connection->getAffectedRowsCount() > 0;
	}

	/** @return int[] */
	public function getGroupEntityIdsPage(int $runId, int $groupId, int $afterEntityId, int $limit): array
	{
		[, $memberTable] = $this->tablesForRun($runId);
		$query = $memberTable::query()
			->addSelect('ENTITY_ID')
			->where('RUN_ID', $runId)
			->where('GROUP_ID', $groupId)
			->addOrder('ENTITY_ID')
			->setLimit($limit)
		;
		if ($afterEntityId > 0)
		{
			$query->where('ENTITY_ID', '>', $afterEntityId);
		}

		return array_map(static fn(array $row): int => (int)$row['ENTITY_ID'], $query->fetchAll());
	}

	public function hasGroupEntity(int $runId, int $groupId, int $entityId): bool
	{
		[, $memberTable] = $this->tablesForRun($runId);
		return $memberTable::query()
			->setSelect(['ENTITY_ID'])
			->where('RUN_ID', $runId)
			->where('GROUP_ID', $groupId)
			->where('ENTITY_ID', $entityId)
			->setLimit(1)
			->fetch() !== false;
	}

	/** Marks stale and detaches one entity from every saved group of its CRM type. */
	public function staleAndDetachEntity(int $entityTypeId, int $entityId): void
	{
		if (!(new SearchStorageSchema())->exists($entityTypeId))
		{
			return;
		}
		$memberTable = SearchTableFactory::forType($entityTypeId, 'group_member');
		$membershipRows = $memberTable::query()
			->setSelect(['RUN_ID', 'GROUP_ID'])
			->where('ENTITY_ID', $entityId)
			->fetchAll()
		;
		if ($membershipRows === [])
		{
			return;
		}

		$runIds = array_values(array_unique(array_map(static fn(array $row): int => (int)$row['RUN_ID'], $membershipRows)));
		$runsById = [];
		foreach (array_chunk($runIds, self::READ_CHUNK_SIZE) as $chunk)
		{
			foreach (SearchRunTable::query()
				->setSelect(['ID', 'ENTITY_TYPE_ID'])
				->whereIn('ID', $chunk)
				->where('ENTITY_TYPE_ID', $entityTypeId)
				->fetchAll() as $run
			)
			{
				$runsById[(int)$run['ID']] = true;
			}
		}

		$groupIdsByRun = [];
		foreach ($membershipRows as $row)
		{
			$runId = (int)$row['RUN_ID'];
			if (isset($runsById[$runId]))
			{
				$groupIdsByRun[$runId][(int)$row['GROUP_ID']] = true;
			}
		}

		foreach ($groupIdsByRun as $runId => $groupIds)
		{
			foreach (array_keys($groupIds) as $groupId)
			{
				$this->setGroupStale((int)$runId, (int)$groupId, true);
			}
			$this->detach((int)$runId, [$entityId]);
		}
	}

	public function setGroupStale(int $runId, int $groupId, bool $isStale): void
	{
		$this->setGroupsStale($runId, [$groupId], $isStale);
	}

	/** @param int[] $groupIds */
	public function setGroupsStale(int $runId, array $groupIds, bool $isStale): void
	{
		[$groupTable] = $this->tablesForRun($runId);
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote($groupTable::getTableName());
		$column = $helper->quote('IS_STALE');
		$stale = $helper->forSql($isStale ? 'Y' : 'N');
		foreach (array_chunk(array_values(array_unique(array_map('intval', $groupIds))), self::READ_CHUNK_SIZE) as $chunk)
		{
			$ids = implode(',', $chunk);
			$connection->queryExecute(
				"UPDATE {$table} SET {$column} = '{$stale}' WHERE RUN_ID = {$runId} AND ID IN ({$ids})"
			);
		}
	}

	public function isGroupStale(int $runId, int $groupId): ?bool
	{
		[$groupTable] = $this->tablesForRun($runId);
		$row = $groupTable::query()
			->setSelect(['IS_STALE'])
			->where('RUN_ID', $runId)
			->where('ID', $groupId)
			->fetch()
		;

		return is_array($row) ? self::isStaleFlag($row['IS_STALE']) : null;
	}

	private static function isStaleFlag(mixed $value): bool
	{
		return $value === true || $value === 1 || $value === '1' || $value === 'Y';
	}

	public function createGroupRecord(int $runId, bool $isStale = false, int $orderGroupId = 0): int
	{
		[$groupTable] = $this->tablesForRun($runId);
		$result = $groupTable::add([
			'RUN_ID' => $runId,
			'IS_STALE' => $isStale,
			'ORDER_GROUP_ID' => $orderGroupId,
		]);
		if (!$result->isSuccess())
		{
			throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
		}

		return (int)$result->getId();
	}

	/** @return list<int> Group IDs in the same order as the requested records. */
	public function createGroupRecordsBatch(int $runId, int $count): array
	{
		if ($count < 1)
		{
			return [];
		}

		[$groupTable] = $this->tablesForRun($runId);
		$markers = range(-$count, -1);
		$rows = [];
		foreach ($markers as $marker)
		{
			$rows[] = [
				'RUN_ID' => $runId,
				'IS_STALE' => false,
				'ORDER_GROUP_ID' => $marker,
			];
		}

		// Temporary anchors map rows back to auto-generated IDs without relying on ID sequences.
		$result = $groupTable::addMulti($rows, true);
		if (!$result->isSuccess())
		{
			throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
		}

		$records = $groupTable::query()
			->setSelect(['ID', 'ORDER_GROUP_ID'])
			->where('RUN_ID', $runId)
			->whereIn('ORDER_GROUP_ID', $markers)
			->fetchAll()
		;
		$idsByMarker = [];
		foreach ($records as $record)
		{
			$idsByMarker[(int)$record['ORDER_GROUP_ID']] = (int)$record['ID'];
		}
		if (count($idsByMarker) !== $count)
		{
			throw new \RuntimeException('Could not map all newly created duplicate search groups');
		}

		$table = $groupTable::getTableName();
		$markerList = implode(', ', $markers);
		Application::getConnection()->queryExecute(
			"UPDATE {$table} SET ORDER_GROUP_ID = 0 WHERE RUN_ID = {$runId} AND ORDER_GROUP_ID IN ({$markerList})",
		);

		return array_map(static fn(int $marker): int => $idsByMarker[$marker], $markers);
	}

	public function getOrderGroupId(int $runId, int $groupId): int
	{
		[$groupTable] = $this->tablesForRun($runId);
		$row = $groupTable::query()
			->setSelect(['ORDER_GROUP_ID'])
			->where('RUN_ID', $runId)
			->where('ID', $groupId)
			->fetch()
		;

		return (int)($row['ORDER_GROUP_ID'] ?? 0);
	}

	/** @return list<array{ID: int, ITEM_COUNT: int}> */
	public function getFamilyGroups(int $runId, int $orderGroupId, int $limit): array
	{
		[$groupTable] = $this->tablesForRun($runId);
		$rows = $groupTable::query()
			->setSelect(['ID', 'ITEM_COUNT'])
			->where('RUN_ID', $runId)
			->where(Query::filter()
				->logic('or')
				->where('ORDER_GROUP_ID', $orderGroupId)
				->where(Query::filter()->where('ID', $orderGroupId)->where('ORDER_GROUP_ID', 0))
			)
			->addOrder('ID')
			->setLimit($limit)
			->fetchAll()
		;

		return array_map(static fn(array $row): array => [
			'ID' => (int)$row['ID'],
			'ITEM_COUNT' => (int)$row['ITEM_COUNT'],
		], $rows);
	}

	/** @return array{0: class-string, 1: class-string} */
	private function tablesForRun(int $runId): array
	{
		if (isset($this->tablesByRun[$runId]))
		{
			return $this->tablesByRun[$runId];
		}

		$run = SearchRunTable::getRowById($runId, ['select' => ['ENTITY_TYPE_ID']]);
		if (!is_array($run))
		{
			throw new \UnexpectedValueException('Duplicate search run does not exist');
		}

		$typeId = (int)$run['ENTITY_TYPE_ID'];
		if (!(new SearchStorageSchema())->exists($typeId))
		{
			throw new \UnexpectedValueException('Duplicate search storage is incomplete');
		}

		return $this->tablesByRun[$runId] = [
			SearchTableFactory::forType($typeId, 'group'),
			SearchTableFactory::forType($typeId, 'group_member'),
		];
	}
}
