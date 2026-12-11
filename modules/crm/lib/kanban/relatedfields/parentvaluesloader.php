<?php

namespace Bitrix\Crm\Kanban\RelatedFields;

use Bitrix\Crm\Field;
use Bitrix\Crm\Item;
use Bitrix\Crm\Relation\EntityRelationTable;
use Bitrix\Crm\RelationIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Display;
use Bitrix\Crm\Service\Display\Field as DisplayField;
use Bitrix\Crm\Service\Display\Options as DisplayOptions;
use Bitrix\Crm\Service\Factory;

/**
 * Values of the fields of the parent elements of the kanban cards of one page.
 *
 * One query of the bindings for all the cards and all the parent types, then one read of the items per parent
 * type with all its selected fields. Items the current user may not read are not returned.
 */
final class ParentValuesLoader
{
	private readonly ParentPopupFields $popupFields;

	public function __construct(?ParentPopupFields $popupFields = null)
	{
		$this->popupFields = $popupFields ?? new ParentPopupFields();
	}

	/**
	 * @param int $childEntityTypeId Type of the kanban cards.
	 * @param int[] $childIds IDs of the kanban cards.
	 * @param array<int, string[]> $fieldNamesByParentTypeId Parent type ID => names of its fields.
	 * @param int[]|null $childCategoryIds The pipelines of the cards; null - every pipeline. A parent whose binding
	 *     of the cards is closed to the current user in them is not read ({@see ParentPopupFields}).
	 *
	 * @return array<int, array<int, array{id: int, values: array<string, list<string>>}>>
	 *     Child ID => parent type ID => the parent element and the plain text values of its fields.
	 */
	public function load(
		int $childEntityTypeId,
		array $childIds,
		array $fieldNamesByParentTypeId,
		?array $childCategoryIds = null,
	): array
	{
		$childIds = array_filter(array_map('intval', $childIds), static fn(int $id): bool => $id > 0);
		$childIds = array_values(array_unique($childIds));
		if (empty($childIds))
		{
			return [];
		}

		$userId = Container::getInstance()->getContext()->getUserId();
		$closedParentTypeIds = $this->popupFields->getParentEntityTypeIdsOfClosedBindings(
			$childEntityTypeId,
			$childCategoryIds,
		);

		$fieldsByParentTypeId = [];
		foreach ($fieldNamesByParentTypeId as $parentTypeId => $fieldNames)
		{
			$parentTypeId = (int)$parentTypeId;
			if (isset($closedParentTypeIds[$parentTypeId]))
			{
				continue;
			}

			$factory = $this->getParentFactory($childEntityTypeId, $parentTypeId);
			if ($factory === null)
			{
				continue;
			}

			$fields = $this->getReadableFields($factory, (array)$fieldNames, $userId);
			if (!empty($fields))
			{
				$fieldsByParentTypeId[$parentTypeId] = ['factory' => $factory, 'fields' => $fields];
			}
		}

		if (empty($fieldsByParentTypeId))
		{
			return [];
		}

		$parentIdByChild = $this->loadParentIds($childEntityTypeId, $childIds, array_keys($fieldsByParentTypeId));

		$parentIdsByTypeId = [];
		foreach ($parentIdByChild as $parents)
		{
			foreach ($parents as $parentTypeId => $parentId)
			{
				$parentIdsByTypeId[$parentTypeId][$parentId] = $parentId;
			}
		}

		$valuesByTypeId = [];
		foreach ($parentIdsByTypeId as $parentTypeId => $parentIds)
		{
			['factory' => $factory, 'fields' => $fields] = $fieldsByParentTypeId[$parentTypeId];
			$valuesByTypeId[$parentTypeId] = $this->loadValues($factory, $fields, array_values($parentIds), $userId);
		}

		$result = [];
		foreach ($parentIdByChild as $childId => $parents)
		{
			foreach ($parents as $parentTypeId => $parentId)
			{
				if (!isset($valuesByTypeId[$parentTypeId][$parentId]))
				{
					continue;
				}

				$result[$childId][$parentTypeId] = [
					'id' => $parentId,
					'values' => $valuesByTypeId[$parentTypeId][$parentId],
				];
			}
		}

		return $result;
	}

	private function getParentFactory(int $childEntityTypeId, int $parentTypeId): ?Factory
	{
		if ($parentTypeId <= 0 || !\CCrmOwnerType::IsDefined($parentTypeId))
		{
			return null;
		}

		$container = Container::getInstance();
		$relation = $container->getRelationManager()->getRelation(
			new RelationIdentifier($parentTypeId, $childEntityTypeId),
		);
		if ($relation === null || $relation->isPredefined() || !$relation->getSettings()->isBinding())
		{
			return null;
		}

		if (!$container->getIntranetToolsManager()->checkEntityTypeAvailability($parentTypeId))
		{
			return null;
		}

		return $container->getFactory($parentTypeId);
	}

	/**
	 * @param string[] $fieldNames
	 *
	 * @return array<string, Field> Field name => field, only of the fields allowed in the popup
	 *     {@see ParentPopupFields::getAllowedFields()}.
	 */
	private function getReadableFields(Factory $factory, array $fieldNames, int $userId): array
	{
		$allowedFields = $this->popupFields->getAllowedFields($factory, $userId);

		$fields = [];
		foreach ($fieldNames as $fieldName)
		{
			$fieldName = (string)$fieldName;
			if (isset($allowedFields[$fieldName]))
			{
				$fields[$fieldName] = $allowedFields[$fieldName];
			}
		}

		return $fields;
	}

	/**
	 * @param int[] $childIds
	 * @param int[] $parentTypeIds
	 *
	 * @return array<int, array<int, int>> Child ID => parent type ID => parent ID (the first bound one).
	 */
	private function loadParentIds(int $childEntityTypeId, array $childIds, array $parentTypeIds): array
	{
		$rows = EntityRelationTable::getList([
			'select' => ['SRC_ENTITY_TYPE_ID', 'SRC_ENTITY_ID', 'DST_ENTITY_ID'],
			'filter' => [
				'=DST_ENTITY_TYPE_ID' => $childEntityTypeId,
				'@DST_ENTITY_ID' => $childIds,
				'@SRC_ENTITY_TYPE_ID' => $parentTypeIds,
			],
			'order' => [
				'DST_ENTITY_ID' => 'ASC',
				'SRC_ENTITY_TYPE_ID' => 'ASC',
				'SRC_ENTITY_ID' => 'ASC',
			],
		]);

		$result = [];
		while ($row = $rows->fetch())
		{
			$childId = (int)$row['DST_ENTITY_ID'];
			$parentTypeId = (int)$row['SRC_ENTITY_TYPE_ID'];
			$result[$childId][$parentTypeId] ??= (int)$row['SRC_ENTITY_ID'];
		}

		return $result;
	}

	/**
	 * @param array<string, Field> $fields
	 * @param int[] $parentIds
	 *
	 * @return array<int, array<string, list<string>>> Parent ID => field name => values, only of readable items.
	 */
	private function loadValues(Factory $factory, array $fields, array $parentIds, int $userId): array
	{
		$select = array_merge([Item::FIELD_NAME_ID], array_keys($fields));
		if ($factory->isFieldExists(Item::FIELD_NAME_CURRENCY_ID))
		{
			// Money fields are formatted in the currency of the item.
			$select[] = Item::FIELD_NAME_CURRENCY_ID;
		}

		$items = $factory->getItemsFilteredByPermissions(
			[
				'select' => array_values(array_unique($select)),
				'filter' => ['@' . Item::FIELD_NAME_ID => $parentIds],
			],
			$userId,
		);

		$result = [];
		$rows = [];
		$rowParentIds = [];
		foreach ($items as $item)
		{
			$result[$item->getId()] = [];
			foreach ($this->splitIntoRows($item->getCompatibleDataForFields($select), $fields) as $row)
			{
				$rowId = count($rows) + 1;
				$rows[$rowId] = $row;
				$rowParentIds[$rowId] = $item->getId();
			}
		}

		if (empty($rows))
		{
			return $result;
		}

		$displayFields = [];
		foreach ($fields as $fieldName => $field)
		{
			$displayField = $field->isUserField()
				? DisplayField::createFromUserField($fieldName, $field->getUserField())
				: DisplayField::createFromBaseField($fieldName, $field->toArray());
			$displayField->setContext(DisplayField::EXPORT_CONTEXT);
			$displayFields[$fieldName] = $displayField;
		}

		$display = new Display($factory->getEntityTypeId(), $displayFields, new DisplayOptions());
		foreach ($display->processValues($rows) as $rowId => $values)
		{
			$parentId = $rowParentIds[$rowId];
			foreach ($values as $fieldName => $value)
			{
				$text = $this->toPlainText($value);
				if ($text !== '')
				{
					$result[$parentId][$fieldName][] = $text;
				}
			}
		}

		return $result;
	}

	/**
	 * A row per value of the multiple fields, so that every value is formatted on its own: the export context
	 * joins the values of a multiple field into one string. Single fields go to the first row only.
	 *
	 * @param array<string, Field> $fields
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function splitIntoRows(array $data, array $fields): array
	{
		$valuesCount = 1;
		foreach ($fields as $fieldName => $field)
		{
			if ($field->isMultiple() && is_array($data[$fieldName] ?? null))
			{
				$valuesCount = max($valuesCount, count($data[$fieldName]));
			}
		}

		$rows = [];
		for ($index = 0; $index < $valuesCount; $index++)
		{
			$row = $data;
			foreach ($fields as $fieldName => $field)
			{
				if ($field->isMultiple() && is_array($data[$fieldName] ?? null))
				{
					$values = array_values($data[$fieldName]);
					$row[$fieldName] = array_key_exists($index, $values) ? [$values[$index]] : null;
				}
				elseif ($index > 0)
				{
					$row[$fieldName] = null;
				}
			}
			$rows[] = $row;
		}

		return $rows;
	}

	private function toPlainText(mixed $value): string
	{
		if (is_array($value))
		{
			$value = implode(', ', array_filter($value, 'is_scalar'));
		}

		if (!is_scalar($value))
		{
			return '';
		}

		return trim(htmlspecialcharsback(strip_tags((string)$value)));
	}
}
