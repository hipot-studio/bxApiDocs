<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\MatchStrictness;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\SearchRule;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\ValuePair;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchKeyRepository;

/** Bounded stored-value blocks; the caller persists row cursors before yielding. */
final class StoredPairMatcher
{
	public function __construct(private readonly SearchKeyRepository $keys = new SearchKeyRepository())
	{
	}

	/** @return array{complete: bool, match: ?array, state: array} */
	public function match(
		int $runId,
		int $leftId,
		int $rightId,
		SearchRule $rule,
		array $state = [],
		?float $deadline = null,
	): array
	{
		$groups = $rule->getGroups();
		$groupIndex = (int)($state['group'] ?? 0);
		$conditionIndex = (int)($state['condition'] ?? 0);
		$matchedIds = $state['matched'] ?? [];
		if (count($matchedIds) > SearchRule::MAX_CONDITIONS)
		{
			throw new \UnexpectedValueException('Invalid stored matching checkpoint');
		}
		$leftAfter = (int)($state['leftAfter'] ?? 0);
		$rightAfter = (int)($state['rightAfter'] ?? 0);
		for (; $groupIndex < count($groups); ++$groupIndex)
		{
			$group = $groups[$groupIndex];
			for (; $conditionIndex < count($group); ++$conditionIndex)
			{
				$condition = $group[$conditionIndex];
				$pair = null;
				while (true)
				{
					$left = $this->keys->getEntityValueRowsPage($runId, $leftId, $leftAfter);
					if ($left === [])
					{
						break;
					}
					$hashes = null;
					$valueColumn = $condition->strictness === MatchStrictness::EXACT
						? 'ORIGINAL_VALUE' : 'NORMALIZED_VALUE';
					if ($condition->strictness !== MatchStrictness::PARTIAL && !str_contains($condition->fieldId, '.'))
					{
						$hashes = [];
						foreach ($left as $row)
						{
							if ($row['FIELD_ID'] === $condition->fieldId && $row[$valueColumn] !== '')
							{
								$hashes[] = BlockingKeyBuilder::fingerprint($row[$valueColumn]);
							}
						}
					}
					$right = $this->keys->getEntityValueRowsPage(
						$runId, $rightId, $rightAfter, 64, $condition->fieldId, $hashes,
					);
					foreach ($left as $leftRow)
					{
						if ($leftRow['FIELD_ID'] !== $condition->fieldId)
						{
							continue;
						}
						foreach ($right as $rightRow)
						{
							if ($rightRow['FIELD_ID'] !== $condition->fieldId)
							{
								continue;
							}
							$lv = (string)$leftRow[$valueColumn];
							$rv = (string)$rightRow[$valueColumn];
							if ($lv !== '' && $rv !== '' && PairMatcher::matchesValue($lv, $rv, $condition->strictness))
							{
								$pair = [$condition->fieldId, (int)$leftRow['ID'], (int)$rightRow['ID']];
								break 3;
							}
						}
					}
					if (count($right) < 64)
					{
						$leftAfter = (int)$left[array_key_last($left)]['ID'];
						$rightAfter = 0;
					}
					else
					{
						$rightAfter = (int)$right[array_key_last($right)]['ID'];
					}
					if ($deadline !== null && microtime(true) >= $deadline)
					{
						return ['complete' => false, 'match' => null, 'state' => [
							'group' => $groupIndex, 'condition' => $conditionIndex, 'matched' => $matchedIds,
							'leftAfter' => $leftAfter, 'rightAfter' => $rightAfter,
						]];
					}
				}
				$leftAfter = $rightAfter = 0;
				if ($pair === null)
				{
					$matchedIds = [];
					$conditionIndex = 0;
					continue 2;
				}
				$matchedIds[] = $pair;
				if ($deadline !== null && microtime(true) >= $deadline && $conditionIndex + 1 < count($group))
				{
					return ['complete' => false, 'match' => null, 'state' => [
						'group' => $groupIndex, 'condition' => $conditionIndex + 1, 'matched' => $matchedIds,
					]];
				}
			}
			$ids = [];
			foreach ($matchedIds as [, $leftRowId, $rightRowId])
			{
				$ids[] = $leftRowId;
				$ids[] = $rightRowId;
			}
			$rows = $this->keys->getValueRowsByIds($runId, $ids);
			$matches = ['left' => [], 'right' => []];
			foreach ($matchedIds as $index => [$fieldId, $leftRowId, $rightRowId])
			{
				$values = [];
				foreach (['left' => $leftRowId, 'right' => $rightRowId] as $side => $rowId)
				{
					if (!isset($rows[$rowId]))
					{
						throw new \UnexpectedValueException('Stored matching checkpoint key is missing');
					}
					$row = $rows[$rowId];
					if ($row['FIELD_ID'] !== $fieldId
						|| (int)$row['ENTITY_ID'] !== ($side === 'left' ? $leftId : $rightId))
					{
						throw new \UnexpectedValueException('Stored matching checkpoint refers to another record');
					}
					$values[$side] = new ValuePair($row['ORIGINAL_VALUE'], $row['NORMALIZED_VALUE']);
				}
				$description = PairMatcher::describeMatchPair(
					$fieldId, $values['left'], $values['right'], $group[$index]->strictness,
				);
				$matches['left'][] = $description['left'];
				$matches['right'][] = $description['right'];
			}
			return ['complete' => true, 'match' => $matches, 'state' => []];
		}
		return ['complete' => true, 'match' => null, 'state' => []];
	}
}
