<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\SearchRule;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\ValuePair;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchKeyRepository;

final class GroupRebuilder
{
	private const READ_CHUNK_SIZE = 500;

	public function __construct(
		private readonly SearchKeyRepository $keys = new SearchKeyRepository(),
		private readonly GroupKeyRestorer $restorer = new GroupKeyRestorer(),
		private readonly int $maxPayloadValues = 10000,
		private readonly int $maxPayloadBytes = 4194304,
	)
	{
	}

	/**
	 * Rebuild connected components from the supplied membership only. New components have a null
	 * groupId so the caller can allocate identifiers when it persists them.
	 *
	 * @param array<string, mixed> $run
	 * @param int[] $memberIds
	 * @return array<int, array{groupId: int|null, members: int[], matchValues: array<int, array> }>
	 */
	public function build(array $run, int $oldGroupId, array $memberIds): array
	{
		$runId = (int)($run['ID'] ?? 0);
		if ($runId <= 0 || $oldGroupId <= 0)
		{
			throw new \InvalidArgumentException('Run and group identifiers must be positive');
		}

		$memberIds = array_values(array_unique(array_filter(
			array_map('intval', $memberIds),
			static fn(int $id): bool => $id > 0,
		)));
		sort($memberIds);
		if (count($memberIds) < 2)
		{
			return [];
		}

		$rule = SearchRule::fromJson((string)($run['RULE'] ?? ''));
		$values = $this->loadValues($run, $memberIds, $rule);
		$components = new ComponentSet($memberIds, []);
		$matches = [];
		$candidateIndexes = $this->buildCandidateIndexes($rule, $values, $memberIds);

		foreach ($memberIds as $leftId)
		{
			$candidateIds = [];
			foreach ($candidateIndexes as &$groupIndexes)
			{
				$indexId = $this->selectCandidateIndex($groupIndexes, $leftId);
				if ($indexId === null)
				{
					continue;
				}

				$index = &$groupIndexes[$indexId];
				foreach ($index['keysByMember'][$leftId] ?? [] as $key => $_)
				{
					$postingConnected = true;
					foreach ($index['postings'][$key] ?? [] as $rightId)
					{
						if ($components->areTogether($leftId, $rightId))
						{
							continue;
						}

						$postingConnected = false;
						if (
							$rightId > $leftId
							&& !isset($candidateIds[$rightId])
							&& $this->sharesCandidateKeys($groupIndexes, $indexId, $leftId, $rightId)
						)
						{
							$candidateIds[$rightId] = $rightId;
						}
					}
					if ($postingConnected)
					{
						// This posting can no longer connect different components.
						unset($index['postings'][$key]);
					}
				}
				unset($index);
			}
			unset($groupIndexes);

			if ($candidateIds === [])
			{
				continue;
			}
			ksort($candidateIds, SORT_NUMERIC);
			foreach ($candidateIds as $rightId)
			{
				if ($components->areTogether($leftId, $rightId))
				{
					continue;
				}

				$matched = PairMatcher::findMatchPair(
					$values[$leftId] ?? [],
					$values[$rightId] ?? [],
					$rule,
				);
				if ($matched === null)
				{
					continue;
				}

				$components->union($leftId, $rightId);
				$matches[$leftId] ??= $matched['left'];
				$matches[$rightId] ??= $matched['right'];
			}
		}

		$rebuilt = [];
		foreach ($components->result() as $component)
		{
			$members = $component['members'];
			sort($members);
			$matchValues = [];
			foreach ($members as $memberId)
			{
				$matchValues[$memberId] = $matches[$memberId];
			}
			$rebuilt[] = ['groupId' => null, 'members' => $members, 'matchValues' => $matchValues];
		}

		usort($rebuilt, static fn(array $left, array $right): int => $left['members'][0] <=> $right['members'][0]);
		if ($rebuilt !== [])
		{
			$rebuilt[0]['groupId'] = $oldGroupId;
		}

		return $rebuilt;
	}

	/**
	 * Intersect necessary conditions within each AND-group, then unite the OR-groups.
	 *
	 * @param array<int, array<string, ValuePair[]>> $values
	 * @param int[] $memberIds
	 * @return list<list<array{postings: array<string, int[]>, keysByMember: array<int, array<string, true>>}>>
	 */
	private function buildCandidateIndexes(SearchRule $rule, array $values, array $memberIds): array
	{
		$indexes = [];
		foreach ($rule->getGroups() as $group)
		{
			$conditionIndexes = [];
			$bestIndex = null;
			$bestCost = PHP_INT_MAX;
			foreach ($group as $conditionId => $condition)
			{
				$postings = [];
				$keysByMember = [];
				foreach ($memberIds as $memberId)
				{
					$memberKeys = [];
					foreach ($values[$memberId][$condition->fieldId] ?? [] as $pair)
					{
						$keys = BlockingKeyBuilder::build(
							$condition->strictness->valueToCompare($pair),
							$condition->strictness,
						);
						foreach ($keys as $key)
						{
							$memberKeys[$key] = true;
						}
					}

					foreach (array_keys($memberKeys) as $key)
					{
						$postings[$key][] = $memberId;
					}
					$keysByMember[$memberId] = $memberKeys;
				}

				$cost = 0;
				foreach ($postings as $posting)
				{
					$size = count($posting);
					$cost += intdiv($size * ($size - 1), 2);
				}
				if ($cost < $bestCost)
				{
					$bestCost = $cost;
					$bestIndex = $conditionId;
				}
				$conditionIndexes[$conditionId] = ['postings' => $postings, 'keysByMember' => $keysByMember];
				unset($postings, $keysByMember);
			}

			if ($bestIndex !== null)
			{
				$groupIndexes = [$conditionIndexes[$bestIndex]];
				foreach ($conditionIndexes as $conditionId => $conditionIndex)
				{
					if ($conditionId !== $bestIndex)
					{
						$groupIndexes[] = $conditionIndex;
					}
				}
				$indexes[] = $groupIndexes;
			}
		}

		return $indexes;
	}

	/** @param list<array{postings: array<string, int[]>, keysByMember: array<int, array<string, true>>}> $indexes */
	private function selectCandidateIndex(array $indexes, int $leftId): ?int
	{
		$bestIndex = null;
		$bestCost = PHP_INT_MAX;
		foreach ($indexes as $indexId => $index)
		{
			$cost = 0;
			foreach ($index['keysByMember'][$leftId] ?? [] as $key => $_)
			{
				$cost += count($index['postings'][$key] ?? []);
			}
			if ($cost === 0)
			{
				return null;
			}
			if ($cost < $bestCost)
			{
				$bestCost = $cost;
				$bestIndex = $indexId;
			}
		}

		return $bestIndex;
	}

	/** @param list<array{postings: array<string, int[]>, keysByMember: array<int, array<string, true>>}> $indexes */
	private function sharesCandidateKeys(array $indexes, int $seedIndex, int $leftId, int $rightId): bool
	{
		foreach ($indexes as $indexId => $index)
		{
			if ($indexId === $seedIndex)
			{
				continue;
			}
			$shared = false;
			foreach ($index['keysByMember'][$leftId] ?? [] as $key => $_)
			{
				if (isset($index['keysByMember'][$rightId][$key]))
				{
					$shared = true;
					break;
				}
			}
			if (!$shared)
			{
				return false;
			}
		}

		return true;
	}

	/** @param int[] $memberIds @return array<int, array<string, ValuePair[]>> */
	private function loadValues(array $run, array $memberIds, SearchRule $rule): array
	{
		$values = [];
		$budget = new RefreshPayloadBudget($this->maxPayloadValues, $this->maxPayloadBytes);
		foreach (array_chunk($memberIds, self::READ_CHUNK_SIZE) as $ids)
		{
			$this->keys->reserveRefreshPayload((int)$run['ID'], $ids, $budget);
			$saved = $this->keys->getValuesByEntities((int)$run['ID'], $ids);
			$restored = $this->restorer->valuesFor($run, $ids, $rule, $saved, $budget);
			foreach ($ids as $entityId)
			{
				foreach ([$saved[$entityId] ?? [], $restored[$entityId] ?? []] as $fields)
				{
					foreach ($fields as $fieldId => $pairs)
					{
						foreach ($pairs as $pair)
						{
							$values[$entityId][$fieldId][serialize([
								$pair->original,
								$pair->normalized,
								$pair->keyScope,
							])] = $pair;
						}
					}
				}
			}
		}

		foreach ($values as &$fields)
		{
			foreach ($fields as &$pairs)
			{
				$pairs = array_values($pairs);
			}
			unset($pairs);
		}
		unset($fields);

		return $values;
	}
}
