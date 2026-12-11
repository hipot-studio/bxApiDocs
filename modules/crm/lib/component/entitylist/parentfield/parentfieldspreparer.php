<?php

namespace Bitrix\Crm\Component\EntityList\ParentField;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Display\Field;
use Bitrix\Crm\Service\ParentFieldManager;
use Bitrix\Crm\V2\Internal\Entity\Relation\ParentField;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\Relation\ParentFieldCatalog;
use Bitrix\Crm\V2\Internal\Service\Relation\ParentFieldValueLoader;
use Bitrix\Crm\V2\Internal\Service\Relation\ParentRelationAvailability;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacySurfaceGuard;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Localization\Loc;
use CCrmOwnerType;

/**
 * Columns of the fields of parent elements in the grid of an entity list: one section for all available
 * parent relations with a header category per relation, columns `PARENT_FIELD_<parentEntityTypeId>_<FIELD>`,
 * values loaded per relation. A grid that does not support header categories gets a section per relation.
 *
 * The settings of the system fields reach the columns the way they reach the columns of the list itself
 * ({@see LegacySurfaceGuard::filterGridHeaders()}: a column goes by the union of the pipelines). A relation whose
 * binding `PARENT_ID_<parentEntityTypeId>` of the child is closed to the reader in the pipelines of the list is not
 * offered at all, and a system field of the parent closed to the reader in any pipeline of the parent has no
 * column - so no value of it is selected, loaded or exported.
 */
final class ParentFieldsPreparer
{
	public const RELATIONS_SECTION_ID = 'PARENT_RELATIONS';

	private const COLUMN_ID_PREFIX = 'PARENT_FIELD_';

	private readonly ParentRelationAvailability $availability;
	private readonly ParentFieldCatalog $catalog;
	private readonly ParentFieldValueLoader $loader;

	/** @var array<int, array<string, ParentField>>|null by parent entity type id, then by column id */
	private ?array $fields = null;

	/** @var array<int, array<string, ParentField>> selected fields by parent entity type id */
	private array $selectedFields = [];

	/** @var string[] bindings added to the select only to load the values of the parent fields */
	private array $addedBindingFieldNames = [];

	/** @var array<int, string>|null initials of the available relations by parent entity type id */
	private ?array $initials = null;

	/** @var int[]|null the available parents without the ones whose binding is closed to the reader */
	private ?array $availableParentEntityTypeIds = null;

	private ?LegacySurfaceGuard $surfaceGuard = null;

	/**
	 * @param int[]|null $childCategoryIds the pipelines of the list, for the settings of the system fields of the
	 *     child; null - every pipeline
	 */
	public function __construct(
		private readonly int $childEntityTypeId,
		private readonly bool $isExportMode,
		private readonly bool $isHeaderCategoriesSupported = true,
		?ParentRelationAvailability $availability = null,
		?ParentFieldCatalog $catalog = null,
		?ParentFieldValueLoader $loader = null,
		private readonly ?array $childCategoryIds = null,
	)
	{
		$this->availability = $availability ?? new ParentRelationAvailability();
		$this->catalog = $catalog ?? new ParentFieldCatalog($this->availability);
		$this->loader = $loader ?? new ParentFieldValueLoader();
	}

	/**
	 * @internal
	 */
	public function getHeaders(): array
	{
		$headers = [];
		foreach ($this->getFields() as $parentEntityTypeId => $fields)
		{
			foreach ($fields as $field)
			{
				$header = [
					'id' => $field->columnId,
					'name' => $field->fullTitle,
					'sort' => false,
					'editable' => false,
					'default' => false,
				];
				if (!$this->isExportMode)
				{
					if (!$this->hasCoincidingInitials($parentEntityTypeId))
					{
						$header['name'] = $field->shortTitle;
					}
					$header['section_id'] = CCrmOwnerType::ResolveName($parentEntityTypeId);
					$header += $this->getRelationIcon($parentEntityTypeId);
				}

				$headers[] = $header;
			}
		}

		return $headers;
	}

	/**
	 * @internal
	 */
	public function getSections(): array
	{
		if ($this->isExportMode)
		{
			return [];
		}

		$parentEntityTypeIds = $this->getAvailableParentEntityTypeIds();
		if (empty($parentEntityTypeIds))
		{
			return [];
		}

		if (!$this->isHeaderCategoriesSupported)
		{
			// the grid shows a category per section, so every relation gets its own section
			$sections = [];
			foreach ($parentEntityTypeIds as $parentEntityTypeId)
			{
				$sections[] = [
					'id' => CCrmOwnerType::ResolveName($parentEntityTypeId),
					'name' => CCrmOwnerType::GetDescription($parentEntityTypeId),
					'selected' => false,
				];
			}

			return $sections;
		}

		return [
			[
				'id' => self::RELATIONS_SECTION_ID,
				'name' => Loc::getMessage('CRM_PARENT_FIELDS_PREPARER_RELATIONS_SECTION'),
				'selected' => true,
			],
		];
	}

	/**
	 * Header categories of the column settings popup: a category per grid section of the list, then a category
	 * per available relation inside the relations section.
	 *
	 * @param array $listSections header sections of the list without the relations section
	 *
	 * @internal
	 */
	public function getHeaderCategories(array $listSections): array
	{
		$parentEntityTypeIds = $this->getAvailableParentEntityTypeIds();
		if ($this->isExportMode || !$this->isHeaderCategoriesSupported || empty($parentEntityTypeIds))
		{
			return [];
		}

		$categories = [];
		foreach ($listSections as $section)
		{
			if (($section['grid'] ?? true) === false)
			{
				continue;
			}

			$categories[] = [
				'key' => $section['id'],
				'title' => $section['name'],
				'sectionKey' => $section['id'],
			];
		}

		foreach ($parentEntityTypeIds as $parentEntityTypeId)
		{
			$categories[] = [
				'key' => CCrmOwnerType::ResolveName($parentEntityTypeId),
				'title' => CCrmOwnerType::GetDescription($parentEntityTypeId),
				'sectionKey' => self::RELATIONS_SECTION_ID,
			];
		}

		return $categories;
	}

	/**
	 * Moves the binding column of each available relation into the category of the relation and gives it
	 * the icon of the relation.
	 *
	 * @internal
	 */
	public function assignBindingSections(array &$headers): void
	{
		if ($this->isExportMode)
		{
			return;
		}

		$parentEntityTypeIds = [];
		foreach ($this->getAvailableParentEntityTypeIds() as $parentEntityTypeId)
		{
			$parentEntityTypeIds[ParentFieldManager::getParentFieldName($parentEntityTypeId)] = $parentEntityTypeId;
		}

		foreach ($headers as &$header)
		{
			$parentEntityTypeId = $parentEntityTypeIds[(string)($header['id'] ?? '')] ?? null;
			if ($parentEntityTypeId !== null)
			{
				$header['section_id'] = CCrmOwnerType::ResolveName($parentEntityTypeId);
				$header = array_merge($header, $this->getRelationIcon($parentEntityTypeId));
			}
		}
		unset($header);
	}

	/**
	 * @internal
	 */
	public function isFieldExists(string $columnId): bool
	{
		return $this->findField($columnId) !== null;
	}

	/**
	 * Fields of parents are exported in the "all fields" mode only together with the client fields.
	 *
	 * @internal
	 */
	public function isExportAllField(string $columnId, bool $withClientFields): bool
	{
		return $withClientFields && $this->isFieldExists($columnId);
	}

	/**
	 * Removes all parent field columns from the select, the values are loaded in appendResult().
	 * Saved columns of fields that are not offered any more are dropped only from the select.
	 * A binding that is not selected is added to the select and removed from the rows in appendResult().
	 *
	 * @internal
	 */
	public function prepareSelect(array &$select): void
	{
		$this->selectedFields = [];
		$this->addedBindingFieldNames = [];

		foreach ($select as $index => $columnId)
		{
			if (!is_string($columnId) || !str_starts_with($columnId, self::COLUMN_ID_PREFIX))
			{
				continue;
			}

			unset($select[$index]);

			$field = $this->findField($columnId);
			if ($field !== null)
			{
				$this->selectedFields[$field->parentEntityTypeId][$field->columnId] = $field;
			}
		}

		foreach (array_keys($this->selectedFields) as $parentEntityTypeId)
		{
			$bindingFieldName = ParentFieldManager::getParentFieldName($parentEntityTypeId);
			if (!in_array($bindingFieldName, $select, true))
			{
				$select[] = $bindingFieldName;
				$this->addedBindingFieldNames[] = $bindingFieldName;
			}
		}
	}

	/**
	 * Writes the selected parent field values into the rows. Must be called while the rows still hold
	 * the raw ids of the parents in `PARENT_ID_<parentEntityTypeId>`. Bindings added by prepareSelect()
	 * are removed from the rows afterwards, so the list does not load and render the parents of the
	 * binding columns that are not shown.
	 *
	 * @internal
	 */
	public function appendResult(array &$items): void
	{
		if (empty($this->selectedFields) || empty($items))
		{
			return;
		}

		$context = $this->isExportMode ? Field::EXPORT_CONTEXT : Field::GRID_CONTEXT;

		foreach ($this->selectedFields as $parentEntityTypeId => $fields)
		{
			$bindingFieldName = ParentFieldManager::getParentFieldName($parentEntityTypeId);

			$parentIds = [];
			foreach ($items as $item)
			{
				$parentId = (int)($item[$bindingFieldName] ?? 0);
				if ($parentId > 0)
				{
					$parentIds[$parentId] = $parentId;
				}
			}

			$values = empty($parentIds)
				? []
				: $this->loader->load($parentEntityTypeId, array_values($parentIds), $fields, $context)
			;

			$copyNumbers = [];
			foreach ($items as &$item)
			{
				$parentId = (int)($item[$bindingFieldName] ?? 0);
				$copyNumber = $copyNumbers[$parentId] ?? 0;
				$copyNumbers[$parentId] = $copyNumber + 1;
				foreach ($fields as $columnId => $field)
				{
					$value = $values[$parentId][$columnId] ?? null;
					if ($value === null)
					{
						$item[$columnId] = '';
					}
					elseif ($value->isHtml)
					{
						$item[$columnId] = $copyNumber > 0
							? $this->makeNodeIdsUnique($value->value, $copyNumber)
							: $value->value
						;
					}
					else
					{
						$item[$columnId] = htmlspecialcharsbx($value->value);
					}
				}
			}
			unset($item);
		}

		$this->removeAddedBindings($items);
	}

	/**
	 * The HTML of a parent is shared by the rows of all its children, while widgets (the employee one) find
	 * their nodes by id. Every copy after the first gets its own ids, quoted references to them included.
	 */
	private function makeNodeIdsUnique(string $html, int $copyNumber): string
	{
		if (!preg_match_all('/(?<![\w-])id="([^"]+)"/', $html, $matches))
		{
			return $html;
		}

		$replacements = [];
		foreach (array_unique($matches[1]) as $id)
		{
			$uniqueId = $id . '_' . $copyNumber;
			$replacements['"' . $id . '"'] = '"' . $uniqueId . '"';
			$replacements["'" . $id . "'"] = "'" . $uniqueId . "'";
		}

		return strtr($html, $replacements);
	}

	private function removeAddedBindings(array &$items): void
	{
		if (empty($this->addedBindingFieldNames))
		{
			return;
		}

		foreach ($items as &$item)
		{
			foreach ($this->addedBindingFieldNames as $bindingFieldName)
			{
				// the rows of CDBResult::GetNext() also hold the raw value under the "~" key
				unset($item[$bindingFieldName], $item['~' . $bindingFieldName]);
			}
		}
		unset($item);
	}

	private function findField(string $columnId): ?ParentField
	{
		$parsed = ParentField::parseColumnId($columnId);
		if ($parsed === null)
		{
			return null;
		}

		return $this->getFields()[$parsed['parentEntityTypeId']][$columnId] ?? null;
	}

	/**
	 * @return array{iconUrl: string, iconTitle: string}
	 */
	private function getRelationIcon(int $parentEntityTypeId): array
	{
		return [
			'iconUrl' => RelationIcon::getIconUrl($this->getInitials()[$parentEntityTypeId] ?? ''),
			'iconTitle' => (string)CCrmOwnerType::GetDescription($parentEntityTypeId),
		];
	}

	/**
	 * Fields of relations are named shortly unless the icons of two available relations look the same.
	 */
	private function hasCoincidingInitials(int $parentEntityTypeId): bool
	{
		$initials = $this->getInitials();
		foreach ($initials as $typeId => $typeInitials)
		{
			if ($typeId !== $parentEntityTypeId && $typeInitials === ($initials[$parentEntityTypeId] ?? null))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<int, string>
	 */
	private function getInitials(): array
	{
		if ($this->initials === null)
		{
			$this->initials = [];
			foreach ($this->getAvailableParentEntityTypeIds() as $parentEntityTypeId)
			{
				$this->initials[$parentEntityTypeId] = RelationIcon::getInitials(
					(string)CCrmOwnerType::GetDescription($parentEntityTypeId),
				);
			}
		}

		return $this->initials;
	}

	/**
	 * @return int[]
	 */
	private function getAvailableParentEntityTypeIds(): array
	{
		if ($this->availableParentEntityTypeIds === null)
		{
			$parentEntityTypeIds = $this->availability->getAvailableParentEntityTypeIds($this->childEntityTypeId);
			$closed = $this->getParentEntityTypeIdsOfClosedBindings();
			$this->availableParentEntityTypeIds = $closed === []
				? $parentEntityTypeIds
				: array_values(array_filter(
					$parentEntityTypeIds,
					static fn (int $parentEntityTypeId): bool => !isset($closed[$parentEntityTypeId]),
				))
			;
		}

		return $this->availableParentEntityTypeIds;
	}

	/**
	 * @return array<int, array<string, ParentField>>
	 */
	private function getFields(): array
	{
		if ($this->fields === null)
		{
			$this->fields = [];
			foreach ($this->getAvailableParentEntityTypeIds() as $parentEntityTypeId)
			{
				$this->fields[$parentEntityTypeId] = $this->withoutClosedSystemFields(
					$parentEntityTypeId,
					$this->catalog->getFields($this->childEntityTypeId, $parentEntityTypeId),
				);
			}
		}

		return $this->fields;
	}

	/**
	 * @return array<int, true> the parents whose binding of the child is closed to the reader
	 */
	private function getParentEntityTypeIdsOfClosedBindings(): array
	{
		$readerId = $this->getReaderIdWhoMayBeClosedFrom();
		if ($readerId === null || !EntityType::isValid($this->childEntityTypeId))
		{
			return [];
		}

		$closed = [];
		$names = $this->getSurfaceGuard()->unavailableNames(
			EntityType::fromId($this->childEntityTypeId),
			$this->childCategoryIds,
			$readerId,
			NameDictionary::Canonical,
		);
		foreach ($names as $name)
		{
			if (ParentFieldManager::isParentFieldName($name))
			{
				$closed[ParentFieldManager::getEntityTypeIdFromFieldName($name)] = true;
			}
		}

		return $closed;
	}

	/**
	 * @param array<string, ParentField> $fields
	 * @return array<string, ParentField> without the system fields of the parent closed to the reader in any of
	 *     its pipelines
	 */
	private function withoutClosedSystemFields(int $parentEntityTypeId, array $fields): array
	{
		$readerId = $this->getReaderIdWhoMayBeClosedFrom();
		if ($readerId === null || $fields === [] || !EntityType::isValid($parentEntityTypeId))
		{
			return $fields;
		}

		$closed = array_fill_keys(
			$this->getSurfaceGuard()->unavailableNames(
				EntityType::fromId($parentEntityTypeId),
				null,
				$readerId,
				NameDictionary::Canonical,
			),
			true,
		);
		if ($closed === [])
		{
			return $fields;
		}

		return array_filter(
			$fields,
			static fn (ParentField $field): bool => $field->isUserField || !isset($closed[$field->fieldName]),
		);
	}

	/**
	 * @return int|null the reader of the list, or null for one nothing may be hidden from - no read of the settings
	 */
	private function getReaderIdWhoMayBeClosedFrom(): ?int
	{
		$readerId = (int)Container::getInstance()->getContext()->getUserId();

		return $readerId > 0 && (new LegacyHistoryGuard())->mayCloseAnythingTo($readerId) ? $readerId : null;
	}

	private function getSurfaceGuard(): LegacySurfaceGuard
	{
		return $this->surfaceGuard ??= new LegacySurfaceGuard();
	}
}
