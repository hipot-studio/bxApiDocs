<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\MatchStrictness;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunIterationState;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\SearchRule;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\ValuePair;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\ExclusionRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchGroupRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchKeyRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;
use Bitrix\Main\Application;

/**
 * Parses one bucket in memory and persists its result. Candidate values, group membership and
 * exclusions are loaded once for a bounded batch of buckets; oversized payloads and expensive partial
 * comparisons are matched in storage. Membership changes and pair checkpoints are committed together
 * before yielding.
 */
final class GroupBuilder
{
	public function __construct(
		private readonly SearchRunRepository $runs = new SearchRunRepository(),
		private readonly SearchGroupRepository $groups = new SearchGroupRepository(),
		private readonly SearchKeyRepository $keys = new SearchKeyRepository(),
		private readonly ExclusionRepository $exclusions = new ExclusionRepository(),
		private readonly int $maxBatchValues = 10000,
		private readonly int $maxBatchBytes = 4194304,
		private readonly int $maxPartialComparisons = 2000000,
	)
	{
	}

	/** @param int[] $entityIds */
	public function prepareBatch(
		int $runId,
		int $userId,
		int $entityTypeId,
		array $entityIds,
	): GroupBatchContext
	{
		$diagnostics = SearchRunDiagnostics::current();
		$diagnostics?->observeValueRequest($entityIds);
		$startedAt = $diagnostics ? hrtime(true) : 0;
		$databaseMatching = false;
		try
		{
			$this->keys->reserveRefreshPayload(
				$runId, $entityIds, new RefreshPayloadBudget($this->maxBatchValues, $this->maxBatchBytes),
			);
			$values = $this->keys->getValuesByEntities($runId, $entityIds);
		}
		catch (ResultRefreshLimitExceededException)
		{
			$values = [];
			$databaseMatching = true;
		}
		$diagnostics?->record('getValuesByEntities', $startedAt, count($entityIds));
		$startedAt = $diagnostics ? hrtime(true) : 0;
		$existing = $this->groups->findGroupIds($runId, $entityIds);
		$diagnostics?->record('findGroupIds', $startedAt, count($entityIds));
		$startedAt = $diagnostics ? hrtime(true) : 0;
		$excluded = $this->exclusions->findExcluded($entityTypeId, $entityIds);
		$diagnostics?->record('findExcluded', $startedAt, count($entityIds));

		return new GroupBatchContext(
			$values,
			$existing,
			$excluded,
			$databaseMatching,
		);
	}

	/** @param array<int, array{ENTITY_ID: int|string}> $bucketRows */
	public function absorbBucket(
		int $runId,
		int $userId,
		int $entityTypeId,
		SearchRule $rule,
		array $bucketRows,
		?GroupBatchContext $batch = null,
		?float $deadline = null,
		int $pairCursor = 0,
		string $bucketCursor = '',
		?array $pairState = null,
	): bool
	{
		$entityIds = array_values(array_unique(array_map(
			static fn(array $row): int => (int)$row['ENTITY_ID'],
			$bucketRows,
		)));
		if (count($entityIds) < 2)
		{
			return true;
		}

		$diagnostics = SearchRunDiagnostics::current();
		$batch ??= $this->prepareBatch($runId, $userId, $entityTypeId, $entityIds);
		$excluded = $batch->excluded();
		$entityIds = array_values(array_filter(
			$entityIds,
			static fn(int $entityId): bool => !isset($excluded[$entityId]),
		));
		if (count($entityIds) < 2)
		{
			return true;
		}

		sort($entityIds);
		$values = $batch->values();
		$existing = $batch->groupIds();

		$components = new ComponentSet($entityIds, $existing);
		$matches = [];

		$count = count($entityIds);
		$alreadyGrouped = 0;
		$compared = 0;
		$matchedPairs = 0;
		$startedAt = $diagnostics ? hrtime(true) : 0;
		if ($pairState === null)
		{
			$run = $this->runs->getById($runId);
			$pairState = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null)->getGrouping() ?? [];
		}
		$isCheckpoint = ($pairState['kind'] ?? '') === 'grouping'
			&& ($pairState['version'] ?? 0) === 1 && ($pairState['bucket'] ?? '') === $bucketCursor;
		$databaseMatching = $batch->usesDatabaseMatching() || $pairCursor > 0 || $isCheckpoint
			|| $this->exceedsPartialComparisonBudget($entityIds, $values, $rule);
		$pairOrdinal = 0;
		for ($i = 0; $i < $count - 1; ++$i)
		{
			$left = $entityIds[$i];
			for ($j = $i + 1; $j < $count; ++$j)
			{
				++$pairOrdinal;
				if ($databaseMatching && $pairOrdinal <= $pairCursor)
				{
					continue;
				}
				$right = $entityIds[$j];

				if ($components->areTogether($left, $right))
				{
					if ($diagnostics)
					{
						++$alreadyGrouped;
					}

					continue;
				}

				if ($diagnostics)
				{
					++$compared;
					$diagnostics->observeComparedPair($left, $right);
				}
				if ($databaseMatching)
				{
					$state = $isCheckpoint && ($pairState['pair'] ?? 0) === $pairOrdinal
						&& ($pairState['left'] ?? 0) === $left && ($pairState['right'] ?? 0) === $right
						? ($pairState['state'] ?? []) : [];
					$result = (new StoredPairMatcher($this->keys))->match($runId, $left, $right, $rule, $state, $deadline);
					if (!$result['complete'])
					{
						$progress = ['CURSOR_ID' => $pairOrdinal - 1] + $this->groupingProgress($runId, [
							'kind' => 'grouping', 'version' => 1, 'bucket' => $bucketCursor,
							'pair' => $pairOrdinal, 'left' => $left, 'right' => $right, 'state' => $result['state'],
						]);
						$this->persist($runId, $components->result(), $matches, $batch, $progress);

						return false;
					}
					$matched = $result['match'];
				}
				else
				{
					$matched = PairMatcher::findMatchPair(
						$values[$left] ?? [],
						$values[$right] ?? [],
						$rule,
					);
				}
				if ($matched !== null)
				{
					if ($diagnostics)
					{
						++$matchedPairs;
					}
					$components->union($left, $right);
					$matches[$left] ??= $matched['left'];
					$matches[$right] ??= $matched['right'];
				}
				if ($databaseMatching && $deadline !== null && microtime(true) >= $deadline)
				{
					$this->persist($runId, $components->result(), $matches, $batch,
						['CURSOR_ID' => $pairOrdinal] + $this->groupingProgress($runId, null));

					return false;
				}
			}
		}

		$diagnostics?->record('comparePairs', $startedAt, $compared);
		$diagnostics?->addPairs(
			intdiv($count * ($count - 1), 2),
			$alreadyGrouped,
			0,
			$compared,
			$matchedPairs,
		);
		$startedAt = $diagnostics ? hrtime(true) : 0;
		$this->persist(
			$runId, $components->result(), $matches, $batch,
			$databaseMatching ? ['CURSOR_ID' => 0] + $this->groupingProgress($runId, null) : [],
		);
		$diagnostics?->record('persistGroups', $startedAt);

		return true;
	}

	private function groupingProgress(int $runId, ?array $checkpoint): array
	{
		$run = $this->runs->getById($runId);
		$state = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
		$state->setGrouping($checkpoint);

		return ['AUTO_MERGE_PICK_STATE' => $state->toJson()];
	}

	/**
	 * @param int[] $entityIds
	 * @param array<int, array<string, ValuePair[]>> $values
	 */
	private function exceedsPartialComparisonBudget(array $entityIds, array $values, SearchRule $rule): bool
	{
		$remaining = max(0, $this->maxPartialComparisons);
		foreach ($rule->getConditions() as $condition)
		{
			if ($condition->strictness !== MatchStrictness::PARTIAL)
			{
				continue;
			}

			$previousValues = 0;
			foreach ($entityIds as $entityId)
			{
				$count = count($values[$entityId][$condition->fieldId] ?? []);
				if ($count === 0)
				{
					continue;
				}

				// Sum all cross-entity value pairs without visiting the pairs or exceeding the budget.
				if ($previousValues > intdiv($remaining, $count))
				{
					return true;
				}
				$remaining -= $previousValues * $count;
				$previousValues += $count;
			}
		}

		return false;
	}

	/**
	 * @param array<int, array{members: int[], groupIds: int[]}> $components
	 * @param array<int, list<array{fieldId: string, value: string, normalizedValue: string, matchStrictness: string, matchedValue?: string}>> $matches
	 */
	private function persist(
		int $runId, array $components, array $matches, GroupBatchContext $batch, array $progress = [],
	): void
	{
		if ($components === [])
		{
			if ($progress !== [])
			{
				$this->runs->advanceProgress($runId, $progress);
			}

			return;
		}

		$groupCountDelta = 0;
		foreach ($components as $component)
		{
			$groupCountDelta += 1 - count($component['groupIds']);
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$newComponentIndexes = [];
			foreach ($components as $index => $component)
			{
				if ($component['groupIds'] === [])
				{
					$newComponentIndexes[] = $index;
				}
			}
			$newGroupIds = $this->groups->createGroupRecordsBatch($runId, count($newComponentIndexes));
			$groupIdByComponent = array_combine($newComponentIndexes, $newGroupIds) ?: [];

			$rows = [];

			foreach ($components as $index => $component)
			{
				$groupIds = $component['groupIds'];
				if ($groupIds === [])
				{
					$groupId = $groupIdByComponent[$index];
				}
				else
				{
					$metadata = $this->groups->getGroupMergeMetadata($runId, $groupIds);
					$groupId = $this->selectMergeTarget($groupIds, $metadata);
					$orderGroupId = min(array_map(
						static fn(int $id): int => ($metadata[$id]['ORDER_GROUP_ID'] ?? 0) > 0
							? $metadata[$id]['ORDER_GROUP_ID']
							: $id,
						$groupIds,
					));
					$this->groups->setOrderGroupId($runId, $groupId, $orderGroupId);
					$sourceGroupIds = array_values(array_diff($groupIds, [$groupId]));
					foreach ($sourceGroupIds as $sourceGroupId)
					{
						$this->groups->mergeGroups($runId, $groupId, (int)$sourceGroupId);
						$batch->mergeGroups($groupId, (int)$sourceGroupId);
					}
				}

				foreach ($component['members'] as $entityId)
				{
					if (!isset($matches[$entityId]))
					{
						// Carried along by an existing membership: its row is already stored.
						continue;
					}

					$rows[] = [
						'ENTITY_ID' => $entityId,
						'GROUP_ID' => $groupId,
						'MATCH_VALUES' => (string)json_encode($matches[$entityId], JSON_UNESCAPED_UNICODE),
					];
				}
			}

			$this->groups->attachBatch($runId, $rows);
			$batch->attach($rows);
			$this->runs->adjustFoundGroups($runId, $groupCountDelta);
			if ($progress !== [])
			{
				$this->runs->advanceProgress($runId, $progress);
			}
			$connection->commitTransaction();
		}
		catch (\Throwable $error)
		{
			$connection->rollbackTransaction();
			throw $error;
		}
	}

	/**
	 * @param int[] $groupIds
	 * @param array<int, array{ORDER_GROUP_ID: int, ITEM_COUNT: int}> $metadata
	 */
	private function selectMergeTarget(array $groupIds, array $metadata): int
	{
		usort($groupIds, static function(int $left, int $right) use ($metadata): int {
			$countComparison = ($metadata[$right]['ITEM_COUNT'] ?? 0) <=> ($metadata[$left]['ITEM_COUNT'] ?? 0);

			return $countComparison !== 0 ? $countComparison : $left <=> $right;
		});

		return $groupIds[0];
	}
}
