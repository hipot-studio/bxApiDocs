<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Field;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Display;
use Bitrix\Crm\Service\Display\Field as DisplayField;
use Bitrix\Crm\Service\Display\Field\FileField;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchGroupRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;
use Bitrix\Crm\V2\Internal\Service\SystemField\SurfaceAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Reads every displayable field of a chosen subset of a group's records, formatted for a
 * side-by-side comparison (API-07). Deliberately separate from
 * {@see ResultReader::readGroupItems()}: that one carries only the fields a search rule actually
 * matched on, this one carries the whole record — heavy enough that it is fetched by explicit
 * request, not on every page load.
 *
 * The field set comes from {@see \Bitrix\Crm\Service\Factory::getFieldsCollection()}, not
 * {@see FieldCatalog}: the catalog is deliberately narrower — only fields a duplicate rule can
 * compare by — while this reads everything a user could ever be shown, files and product rows
 * included.
 */
final class GroupFieldsReader
{
	public function __construct(
		private readonly SearchGroupRepository $groups = new SearchGroupRepository(),
		private readonly SearchRunRepository $runs = new SearchRunRepository(),
		private readonly SearchStorageSchemaInterface $schema = new SearchStorageSchema(),
		private readonly int $maxValues = 10000,
		private readonly int $maxBytes = 4194304,
	)
	{
	}

	/**
	 * @param int[] $entityIds
	 * @return array{groupId: int, items: array}|null null when a requested record is not one this
	 *     group visibly shows this user — the controller answers exactly as it does for an unknown
	 *     group, so the refusal never hints at the group's real composition.
	 */
	public function read(int $userId, int $entityTypeId, int $runId, int $groupId, array $entityIds): ?array
	{
		$entityIds = array_unique(array_map('intval', $entityIds));
		sort($entityIds);

		if ($entityIds === [])
		{
			return ['groupId' => $groupId, 'items' => []];
		}

		$run = $this->runs->getById($runId);
		if (
			$run === null
			|| (int)$run['ENTITY_TYPE_ID'] !== $entityTypeId
			|| !$this->runs->isResultReadable($run)
			|| !$this->schema->isTypeAvailable($entityTypeId)
			|| !$this->schema->exists($entityTypeId)
		)
		{
			return null;
		}

		// Asked about the requested records only: a group has no size cap (ADR decision 28), and
		// none of its other members answers whether these belong to it.
		$memberIds = array_keys($this->groups->findGroupIds($runId, $entityIds), $groupId, true);

		if (array_diff($entityIds, $memberIds) !== [])
		{
			return null;
		}

		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			return null;
		}

		$select = [Item::FIELD_NAME_ID];
		if ($factory->isFieldExists(Item::FIELD_NAME_CATEGORY_ID))
		{
			$select[] = Item::FIELD_NAME_CATEGORY_ID;
		}
		$items = $factory->getItemsFilteredByPermissions(
			[
				'select' => $select,
				'filter' => ['@' . Item::FIELD_NAME_ID => $entityIds],
			],
			$userId,
			UserPermissions::OPERATION_READ,
		);

		$byId = [];
		foreach ($items as $item)
		{
			$byId[$item->getId()] = $item;
		}

		// A group member the executor deleted, merged away or that this user lost access to since
		// the run finished is dropped the same way {@see ResultReader} drops it from the result — but
		// here it must fail the whole request instead of being silently skipped: the caller asked
		// for this exact set and a partial answer would misrepresent which records were compared.
		if (array_diff($entityIds, array_keys($byId)) !== [])
		{
			return null;
		}

		$fields = $factory->getFieldsCollection()->filter(
			static fn(Field $field): bool => $field->isDisplayed(),
		);

		$visibilityHiddenFields = VisibilityManager::getNotAccessibleFields($entityTypeId, null, $userId);
		$categoryIds = array_values(array_unique(array_map(
			static fn(Item $item): int => $item->getCategoryIdForPermissions() ?? 0,
			$items,
		)));
		$availabilityByCategory = ServiceLocator::getInstance()->get(SurfaceAvailability::class)->namesByCategory(
			EntityType::fromId($entityTypeId),
			$categoryIds,
			$userId,
			NameDictionary::Canonical,
		);
		$inaccessibleFieldsByEntity = [];
		$inaccessibleInAnyEntity = [];
		foreach ($byId as $entityId => $item)
		{
			$categoryId = $item->getCategoryIdForPermissions() ?? 0;
			$inaccessibleFieldsByEntity[$entityId] = array_values(array_unique([
				...$visibilityHiddenFields,
				...($availabilityByCategory[$categoryId] ?? []),
			]));
			foreach ($inaccessibleFieldsByEntity[$entityId] as $fieldId)
			{
				$inaccessibleInAnyEntity[$fieldId] = true;
			}
		}

		$budget = new ComparePayloadBudget($this->maxValues, $this->maxBytes);
		$rawValues = (new CompareValuesReader())->read(
			$factory, $entityIds, $fields, $inaccessibleFieldsByEntity, $budget,
		);
		foreach ($factory->getFlexibleContentTypeFields() as $fieldId => $field)
		{
			foreach ($rawValues as $entityId => &$values)
			{
				if (array_key_exists($fieldId, $values))
				{
					$byId[$entityId]->set($fieldId, $values[$fieldId]);
					$values[$fieldId] = $byId[$entityId]->get($fieldId);
				}
			}
			unset($values);
		}

		$formattedValues = $this->formatValues($entityTypeId, $fields, $rawValues);
		foreach ($formattedValues as $itemValues)
		{
			foreach ($itemValues as $value)
			{
				$budget->consume(0, strlen((string)$value));
			}
		}
		$comparisonValues = $formattedValues;
		foreach ($fields as $fieldId => $field)
		{
			if (!$field->isFileUserField() && $field->getType() !== Field::TYPE_FILE)
			{
				continue;
			}
			foreach ($rawValues as $entityId => $values)
			{
				$fileIds = array_filter(array_map('intval', (array)($values[$fieldId] ?? [])));
				$comparisonValues[$entityId][$fieldId] = implode(',', $fileIds);
			}
		}

		$responseItems = [];
		foreach ($entityIds as $entityId)
		{
			$responseItems[] = [
				'entityId' => $entityId,
				'fields' => $this->buildFieldEntries(
					$fields,
					$inaccessibleFieldsByEntity[$entityId],
					$inaccessibleInAnyEntity,
					$formattedValues,
					$comparisonValues,
					$entityId,
					$entityIds,
				),
			];
		}

		return ['groupId' => $groupId, 'items' => $responseItems];
	}

	/**
	 * @return array<int, array<string, string>> entityId => (fieldId => display value)
	 */
	private function formatValues(int $entityTypeId, Field\Collection $fields, array $rawValues): array
	{
		$displayFields = [];
		$fileFields = [];
		foreach ($fields as $fieldId => $field)
		{
			$displayField = $field->isUserField()
				? DisplayField::createFromUserField($fieldId, $field->getUserField())
				: DisplayField::createFromBaseField($fieldId, $field->toArray())
			;
			if ($displayField instanceof FileField)
			{
				$fileFields[$fieldId] = $field;
				continue;
			}
			// createFromBaseField() does not read the Multiple attribute on its own (unlike
			// createFromUserField(), which does) — without this a multi-value base field like
			// OBSERVERS renders as a single mis-cast value instead of a joined list.
			$displayField->setIsMultiple($field->isMultiple());
			// EXPORT_CONTEXT, not GRID_CONTEXT: the grid formatter renders several field kinds as
			// HTML (a clickable-user widget with an embedded <script> and a fresh id per call for
			// ASSIGNED_BY_ID/CREATED_BY/UPDATED_BY/LAST_ACTIVITY_BY, an <a><img></a> wrapper for
			// PHOTO, a <span class="fields ..."> wrapper for plain user fields). The fresh id per
			// call also broke comparison outright: two records with the same assignee produced
			// different markup and were reported as differing. Export formatters return the same
			// plain, human-readable text a CSV export would show — one stable string per value,
			// with rich labels preserved for enum/status fields and money/date fields still
			// formatted, not raw.
			$displayField->setContext(DisplayField::EXPORT_CONTEXT);
			$displayFields[$fieldId] = $displayField;
		}

		$display = new Display($entityTypeId, $displayFields);
		// An empty value has to come back as an explicit '', not be dropped from the map: a missing
		// key here would be indistinguishable from a value the formatter simply never wrote.
		$display->skipEmptyFields(false);
		$display->setItems($rawValues);

		$values = $display->getAllValues();
		$fileIds = [];
		foreach ($rawValues as $itemValues)
		{
			foreach (array_keys($fileFields) as $fieldId)
			{
				foreach ((array)($itemValues[$fieldId] ?? []) as $fileId)
				{
					if ((int)$fileId > 0)
					{
						$fileIds[] = (int)$fileId;
					}
				}
			}
		}
		$files = Container::getInstance()->getFileBroker()->getBunchByIds($fileIds);
		foreach ($rawValues as $entityId => $itemValues)
		{
			foreach (array_keys($fileFields) as $fieldId)
			{
				$names = [];
				foreach ((array)($itemValues[$fieldId] ?? []) as $fileId)
				{
					$file = $files[(int)$fileId] ?? null;
					if ($file !== null)
					{
						$names[] = (string)(($file['ORIGINAL_NAME'] ?? '') ?: ($file['FILE_NAME'] ?? ''));
					}
				}
				$values[$entityId][$fieldId] = implode(', ', $names);
			}
		}
		foreach ($fields as $fieldId => $field)
		{
			if ($field->getType() !== Field::TYPE_TEXT)
			{
				continue;
			}
			foreach ($values as $entityId => $itemValues)
			{
				$value = (string)($itemValues[$fieldId] ?? '');
				$value = htmlspecialcharsback($value);
				if ($fieldId === Item::FIELD_NAME_COMMENTS)
				{
					// CRM comments are already entity-escaped when stored, then escaped by the export formatter.
					$value = htmlspecialcharsback($value);
				}
				$values[$entityId][$fieldId] = $value;
			}
		}

		return $values;
	}

	/**
	 * @param string[] $inaccessibleFields
	 * @param array<int, array<string, string>> $formattedValues
	 * @param int[] $requestedIds
	 */
	private function buildFieldEntries(
		Field\Collection $fields,
		array $inaccessibleFields,
		array $inaccessibleInAnyEntity,
		array $formattedValues,
		array $comparisonValues,
		int $entityId,
		array $requestedIds,
	): array
	{
		$entries = [];
		foreach ($fields as $fieldId => $field)
		{
			$isHidden = in_array($fieldId, $inaccessibleFields, true);

			$entry = [
				'fieldId' => $fieldId,
				'fieldTitle' => $field->getTitle(),
			];

			// A hidden field carries no value at all — not an empty string, which would read as
			// "this field is blank" rather than "you may not see it".
			if (!$isHidden)
			{
				$entry['value'] = (string)($formattedValues[$entityId][$fieldId] ?? '');
			}

			// Withhold the diff if any requested record hides this field; otherwise it can reveal
			// information about a record whose value the reader cannot see.
			$entry['isDiffering'] = isset($inaccessibleInAnyEntity[$fieldId])
				? false
				: $this->isDiffering($fieldId, $comparisonValues, $requestedIds);
			$entry['isHidden'] = $isHidden;

			$entries[] = $entry;
		}

		return $entries;
	}

	/** @param array<int, array<string, string>> $formattedValues */
	private function isDiffering(string $fieldId, array $formattedValues, array $requestedIds): bool
	{
		$distinctValues = [];
		foreach ($requestedIds as $entityId)
		{
			$distinctValues[(string)($formattedValues[$entityId][$fieldId] ?? '')] = true;
		}

		return count($distinctValues) > 1;
	}
}
