<?php

namespace Bitrix\Crm\Search\Result;

use Bitrix\Crm\Category\Entity\Category;
use Bitrix\Crm\Search\Result;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment;
use Bitrix\Crm\V2\Internal\Service\SystemField\Multifield\MultifieldAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\Collection;
use Bitrix\Main\Search\ResultItem;
use Bitrix\Main\Web\Uri;

abstract class Adapter
{
	/** @var Category|null */
	protected ?Category $category = null;
	protected array $categoryLabels = [];

	/**
	 * Convert \Bitrix\Crm\Search\Result to array of \Bitrix\Main\Search\ResultItem
	 *
	 * @param Result $result
	 * @return ResultItem[]
	 */
	public function adapt(Result $result): array
	{
		$adaptedResult = [];

		$entityIds = $result->getIds();
		if (empty($entityIds))
		{
			return $adaptedResult;
		}
		$items = $this->withoutClosedValues($this->loadItemsByIds($entityIds));

		$entityTypeId = $this->getEntityTypeId();
		$entityTypeName = \CCrmOwnerType::ResolveName($entityTypeId);
		$categoryIds = [];
		foreach ($items as $item)
		{
			$entityId = $this->prepareEntityId($item);
			$categoryIds[$entityId] = isset($item['CATEGORY_ID']) ? (int)$item['CATEGORY_ID'] : null;
			$resultItem = new ResultItem(
				$this->prepareTitle($item),
				new Uri(
					\CCrmOwnerType::GetEntityShowPath(
						$entityTypeId,
						$entityId,
						false
					)
				)
			);
			$resultItem->setModule('crm');
			$resultItem->setType($entityTypeName);
			$resultItem->setId($entityId);
			$resultItem->setSubTitle($this->prepareSubTitle($item));
			$resultItem->setAttributes($this->prepareAttributes($item));

			$adaptedResult[$entityId] = $resultItem;
		}

		if ($this->areMultifieldsSupported())
		{
			$this->addMultifieldsAttributes($adaptedResult, $categoryIds);
		}
		$adaptedResult = array_values($adaptedResult);

		return $this->sortResultByPriorityAndTitle($adaptedResult, $result->getPrioritizedIds());
	}

	/**
	 * The loaded rows without the values of the system fields closed to the current user, every row by its
	 * own pipeline. The title, the caption and the attributes of a result are assembled after the cut only.
	 *
	 * @param array<int|string, array<string, mixed>> $items
	 * @return array<int|string, array<string, mixed>>
	 */
	protected function withoutClosedValues(array $items): array
	{
		return (new LegacyRowConcealment())->withoutClosedValuesOfRows(
			$items,
			$this->getEntityTypeId(),
			(int)Container::getInstance()->getContext()->getUserId(),
		);
	}

	/**
	 * @param array<int, int|null> $categoryIds entityId => the pipeline of the loaded record
	 */
	protected function addMultifieldsAttributes(array $adaptedResult, array $categoryIds = []): void
	{
		$entityIds = [];
		/** @var ResultItem $resultItem */
		foreach ($adaptedResult as $resultItem)
		{
			$entityIds[] = $resultItem->getId();
		}
		if (empty($entityIds))
		{
			return;
		}

		$closedTypeIds = $this->getClosedMultifieldTypeIds($entityIds, $categoryIds);
		// A type closed in every record of the results is not read at all.
		$closedInEveryRecord = $closedTypeIds === [] ? [] : array_intersect_key(...array_values($closedTypeIds));
		$typeIds = array_values(array_diff(['PHONE', 'EMAIL'], array_keys($closedInEveryRecord)));

		$multiFieldsList = \CCrmFieldMulti::GetListEx(
			[],
			[
				'=ENTITY_ID' => \CCrmOwnerType::ResolveName($this->getEntityTypeId()),
				'@ELEMENT_ID' => $entityIds,
				'@TYPE_ID' => $typeIds,
			]
		);

		$attributes = [];
		while ($multiFields = $multiFieldsList->Fetch())
		{
			if (!isset($adaptedResult[$multiFields['ELEMENT_ID']]))
			{
				continue;
			}

			if (isset($closedTypeIds[(int)$multiFields['ELEMENT_ID']][$multiFields['TYPE_ID']]))
			{
				continue;
			}

			if (!isset($attributes[$multiFields['ELEMENT_ID']]))
			{
				$attributes[$multiFields['ELEMENT_ID']] = [];
			}

			$typeId = mb_strtolower($multiFields['TYPE_ID']);
			if (!isset($attributes[$multiFields['ELEMENT_ID']][$typeId]))
			{
				$attributes[$multiFields['ELEMENT_ID']][$typeId] = [];
			}

			$attributes[$multiFields['ELEMENT_ID']][$typeId][] = [
				'type' => $multiFields['VALUE_TYPE'],
				'value' => $multiFields['VALUE'],
			];
		}

		foreach ($attributes as $entityId => $data)
		{
			if (!isset($adaptedResult[$entityId]))
			{
				continue;
			}

			foreach ($data as $typeId => $items)
			{
				$adaptedResult[$entityId]->setAttribute($typeId, $items);
			}
		}
	}

	/**
	 * The types of a multifield closed to the current user in each record, every record by its own pipeline.
	 * The pipeline comes with the loaded record, so the cut reads no record again; a record without one
	 * gets the union over the pipelines of the entity type.
	 *
	 * @param int[] $entityIds
	 * @param array<int, int|null> $categoryIds
	 * @return array<int, array<string, true>> entityId => closed type ids
	 */
	private function getClosedMultifieldTypeIds(array $entityIds, array $categoryIds): array
	{
		$entityTypeId = $this->getEntityTypeId();
		if (!EntityType::isValid($entityTypeId))
		{
			return [];
		}

		$byCategory = ServiceLocator::getInstance()->get(MultifieldAvailability::class)->unavailableTypeIdsByCategory(
			EntityType::fromId($entityTypeId),
			null,
			Container::getInstance()->getContext()->getUserId(),
		);

		$union = [];
		foreach ($byCategory as $typeIds)
		{
			$union += array_fill_keys($typeIds, true);
		}
		if (empty($union))
		{
			return [];
		}

		$closedTypeIds = [];
		foreach ($entityIds as $entityId)
		{
			$categoryId = $categoryIds[$entityId] ?? null;
			$closedTypeIds[$entityId] = ($categoryId !== null && isset($byCategory[$categoryId]))
				? array_fill_keys($byCategory[$categoryId], true)
				: $union
			;
		}

		return $closedTypeIds;
	}

	protected function sortResultByPriorityAndTitle(array $adaptedResult, array $prioritizedIds): array
	{
		$sortedResult = [];
		foreach ($prioritizedIds as $priority => $ids)
		{
			$samePriorityItems = [];
			foreach ($adaptedResult as $result)
			{
				if (in_array($result['id'], $ids))
				{
					$samePriorityItems[] = $result;
				}
			}
			Collection::sortByColumn(
				$samePriorityItems,
				['title' => SORT_ASC]
			);
			$sortedResult = array_merge($sortedResult, $samePriorityItems);
		}

		return $sortedResult;
	}

	protected function prepareEntityId(array $item)
	{
		return (int)$item['ID'];
	}

	abstract protected function loadItemsByIds(array $ids): array;

	abstract protected function getEntityTypeId(): int;

	abstract protected function prepareTitle(array $item): string;

	abstract protected function prepareSubTitle(array $item): string;

	abstract protected function areMultifieldsSupported(): bool;

	protected function prepareAttributes(array $item): array
	{
		return [];
	}

	/**
	 * @param Category|null $category
	 * @return Adapter
	 */
	public function setCategory(?Category $category): Adapter
	{
		$this->category = $category;

		return $this;
	}

	public function addCategoryLabel(int $categoryId, string $label): self
	{
		$this->categoryLabels[$categoryId] = $label;

		return $this;
	}

	protected function addCategoryLabelToSubtitle(int $categoryId, array &$subtitles): void
	{
		if (isset($this->categoryLabels[$categoryId]))
		{
			$subtitles[] = $this->categoryLabels[$categoryId];
		}
	}
}
