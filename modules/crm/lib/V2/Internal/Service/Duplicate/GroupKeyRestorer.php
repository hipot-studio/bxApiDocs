<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\SearchRule;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\ValuePair;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchKeyRepository;
use Bitrix\Crm\V2\Internal\Service\Duplicate\Selection\ItemSelectorFactory;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\UserTable;

final class GroupKeyRestorer
{
	private const READ_CHUNK_SIZE = 500;
	private const MAX_VALUE_LENGTH = 1000;

	public function __construct(
		private readonly SearchKeyRepository $keys = new SearchKeyRepository(),
		private readonly ItemSelectorFactory $selectors = new ItemSelectorFactory(),
		private readonly FieldCatalog $fields = new FieldCatalog(),
		private readonly RefreshCurrentValues $currentValues = new RefreshCurrentValues(),
	)
	{
	}

	/**
	 * Restore values needed to compare the current members of a group. Saved key rows remain the
	 * source for conditions they already cover; this reads only the explicitly supplied IDs.
	 *
	 * @param array<string, mixed> $run
	 * @param int[] $memberIds
	 * @param array<int, array<string, ValuePair[]>>|null $savedValues
	 * @return array<int, array<string, ValuePair[]>>
	 */
	public function valuesFor(
		array $run,
		array $memberIds,
		SearchRule $rule,
		?array $savedValues = null,
		?RefreshPayloadBudget $budget = null,
	): array
	{
		$runId = (int)($run['ID'] ?? 0);
		$entityTypeId = (int)($run['ENTITY_TYPE_ID'] ?? 0);
		$userId = (int)($run['USER_ID'] ?? 0);
		if ($runId <= 0 || $entityTypeId <= 0)
		{
			throw new ArgumentException('Run context is incomplete for restoring group keys');
		}
		if ($userId <= 0)
		{
			throw new ArgumentException('Initiator is missing for restoring group keys', 'USER_ID');
		}
		if (!UserTable::getById($userId)->fetch())
		{
			throw new ArgumentException('Initiator does not exist for restoring group keys', 'USER_ID');
		}

		$memberIds = array_values(array_unique(array_filter(
			array_map('intval', $memberIds),
			static fn(int $id): bool => $id > 0,
		)));
		if ($memberIds === [])
		{
			return [];
		}

		$availableFields = array_fill_keys($this->fields->getFieldIds($entityTypeId), true);
		$inaccessibleFields = array_fill_keys(
			VisibilityManager::getNotAccessibleFields($entityTypeId, null, $userId),
			true,
		);
		$conditionsByField = [];
		foreach ($rule->getConditions() as $condition)
		{
			if (isset($availableFields[$condition->fieldId]) && !isset($inaccessibleFields[$condition->fieldId]))
			{
				$conditionsByField[$condition->fieldId][] = $condition;
			}
		}
		if ($conditionsByField === [])
		{
			return [];
		}

		$readRule = SearchRule::fromArray(array_values(array_filter(
			$rule->toArray(),
			static fn(array $condition): bool => isset($conditionsByField[$condition['fieldId']]),
		)));
		$selector = $this->selectors->create(
			$entityTypeId,
			$budget === null ? $this->fields->selectFor($entityTypeId, $readRule) : ['ID'],
		);
		$restored = [];
		foreach (array_chunk($memberIds, self::READ_CHUNK_SIZE) as $ids)
		{
			$savedHashes = $this->keys->getRowsByEntities($runId, $ids);
			$valuesByEntity = $savedValues ?? $this->keys->getValuesByEntities($runId, $ids);
			$savedPairs = [];
			foreach ($ids as $entityId)
			{
				foreach ($valuesByEntity[$entityId] ?? [] as $fieldId => $pairs)
				{
					foreach ($pairs as $pair)
					{
						$savedPairs[$entityId][$fieldId][serialize([$pair->original, $pair->normalized])] = true;
					}
				}
			}
			$items = $selector->getItemsByIds($userId, $ids);
			if ($budget !== null)
			{
				$readIds = array_map(static fn($item): int => $item->getId(), $items);
				$currentValues = $readIds === [] ? [] : $this->currentValues->read(
					Container::getInstance()->getFactory($entityTypeId),
					$readIds,
					array_keys($conditionsByField),
					$budget,
				);
				foreach ($items as $item)
				{
					foreach ($conditionsByField as $fieldId => $_)
					{
						$item->set($fieldId, $currentValues[$item->getId()][$fieldId] ?? null);
					}
				}
			}
			$this->fields->prefetchRequisites($readRule, $items);

			foreach ($items as $item)
			{
				$entityId = $item->getId();
				foreach ($conditionsByField as $fieldId => $conditions)
				{
					foreach ($this->fields->valuesOf($item, $fieldId, self::MAX_VALUE_LENGTH) as $pair)
					{
						if (
							mb_strlen($pair->original, 'UTF-8') > self::MAX_VALUE_LENGTH
							|| mb_strlen($pair->normalized, 'UTF-8') > self::MAX_VALUE_LENGTH
						)
						{
							continue;
						}
						$budget?->consume(0, strlen($pair->normalized));

						if ($this->hasMissingKeyOrValue(
							$pair,
							$conditions,
							$savedHashes[$entityId][$fieldId] ?? [],
							$savedPairs[$entityId][$fieldId] ?? [],
						))
						{
							$restored[$entityId][$fieldId][] = $pair;
						}
					}
				}
			}
		}

		foreach ($restored as &$fields)
		{
			foreach ($fields as &$pairs)
			{
				$pairs = $this->uniquePairs($pairs);
			}
			unset($pairs);
		}
		unset($fields);

		return $restored;
	}

	private function hasMissingKeyOrValue(ValuePair $pair, array $conditions, array $savedHashes, array $savedPairs): bool
	{
		$hasSavedPair = isset($savedPairs[serialize([$pair->original, $pair->normalized])]);
		foreach ($conditions as $condition)
		{
			foreach (BlockingKeyBuilder::build($condition->strictness->valueToCompare($pair), $condition->strictness) as $key)
			{
				if (!$hasSavedPair || !isset($savedHashes[BlockingKeyBuilder::fingerprint($key)]))
				{
					return true;
				}
			}
		}

		return false;
	}

	/** @param ValuePair[] $pairs @return ValuePair[] */
	private function uniquePairs(array $pairs): array
	{
		$unique = [];
		foreach ($pairs as $pair)
		{
			$unique[serialize([$pair->original, $pair->normalized, $pair->keyScope])] = $pair;
		}

		return array_values($unique);
	}
}
