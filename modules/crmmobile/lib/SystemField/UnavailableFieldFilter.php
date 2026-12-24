<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\SystemField;

use Bitrix\Crm\Multifield\Collection;
use Bitrix\Crm\Multifield\Value;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Service\SystemField\MobileFieldAvailability;
use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;

/**
 * Cuts the system fields closed to a reader out of what a mobile surface of CRM sends to the device.
 *
 * The cut is on the server alone: the device shows what it receives, whatever version of the application
 * it runs, so a field closed to the reader has to be absent from the answer rather than left empty.
 *
 * The names are asked for once per request and remembered here, keyed by what they depend on; nothing is
 * asked per row. A switched off feature, an entity type the settings do not know and a reader nothing is
 * closed to leave every input as it came.
 */
final class UnavailableFieldFilter
{
	private const NO_CATEGORY = 'none';

	private readonly ?EntityType $entityType;
	private readonly ?array $categoryIds;
	private readonly MobileFieldAvailability $availability;

	private ?bool $featureEnabled = null;

	/** @var list<string>|null */
	private ?array $hiddenFieldNames = null;

	/** @var list<string>|null */
	private ?array $hiddenColumnNames = null;

	private ?array $hiddenNamesByCategory = null;

	/** @var array<int, list<string>> category out of the selection => hidden names */
	private array $hiddenNamesOutOfSelection = [];

	/** @var array<int|string, array<string, true>> category or NO_CATEGORY => hidden types of a multifield */
	private array $hiddenTypeIdsByCategory = [];

	/** @var array<string, array<string, true>> entityTypeId and category of an owner => hidden types of a multifield */
	private array $hiddenTypeIdsByOwner = [];

	/**
	 * `null` in $categoryId means the pipeline is not known, and the names are then the union of the
	 * restrictions of every pipeline of the entity type.
	 */
	public function __construct(
		int $entityTypeId,
		private readonly int $readerId,
		?int $categoryId = null,
	)
	{
		$this->entityType = self::entityTypeOf($entityTypeId);
		$this->categoryIds = $categoryId === null ? null : [$categoryId];
		$this->availability = new MobileFieldAvailability();
	}

	/**
	 * The feature is on and something of the entity type is closed to the reader.
	 */
	public function isActive(): bool
	{
		return $this->hiddenFieldNames() !== [];
	}

	/**
	 * The names of the factory closed to the reader in any pipeline of the selection - for the composition
	 * of a list and its select, which are built before any row is read.
	 *
	 * @return list<string>
	 */
	public function hiddenFieldNames(): array
	{
		if ($this->hiddenFieldNames === null)
		{
			$names = [];
			foreach ($this->hiddenNamesByCategory() as $categoryNames)
			{
				$names += array_fill_keys($categoryNames, true);
			}
			$this->hiddenFieldNames = array_keys($names);
		}

		return $this->hiddenFieldNames;
	}

	/**
	 * The same fields as identifiers of the columns of a list.
	 *
	 * @return list<string>
	 */
	public function hiddenColumnNames(): array
	{
		if ($this->hiddenColumnNames === null)
		{
			$this->hiddenColumnNames = $this->isActive() && $this->entityType
				? $this->availability->unavailableColumnNames($this->entityType, $this->categoryIds, $this->readerId)
				: []
			;
		}

		return $this->hiddenColumnNames;
	}

	/**
	 * The data of one item without the values closed to the reader in the pipeline of that item, the types
	 * of its multifield (`FM`) included. The pipeline of the item decides even when it is out of the pipelines
	 * of the selection. An item without a pipeline gets the union of the restrictions of the selection.
	 */
	public function filterItemData(array $itemData): array
	{
		if (!$this->isFeatureEnabled() || !$this->entityType)
		{
			return $itemData;
		}

		$categoryId = isset($itemData['CATEGORY_ID']) ? (int)$itemData['CATEGORY_ID'] : null;

		foreach ($this->hiddenNamesOfCategory($categoryId) as $name)
		{
			unset($itemData[$name]);
		}

		if (isset($itemData['FM']))
		{
			$itemData['FM'] = self::withoutTypes($itemData['FM'], $this->hiddenTypeIdsOfCategory($categoryId));
		}

		return $itemData;
	}

	/**
	 * Whether a field is closed to the reader in the pipeline of one item, by the rule of
	 * {@see self::filterItemData()} - for the values a surface adds to the item past its data.
	 */
	public function isHiddenInItem(string $fieldName, array $itemData): bool
	{
		if (!$this->isFeatureEnabled() || !$this->entityType)
		{
			return false;
		}

		$categoryId = isset($itemData['CATEGORY_ID']) ? (int)$itemData['CATEGORY_ID'] : null;

		return in_array($fieldName, $this->hiddenNamesOfCategory($categoryId), true);
	}

	/**
	 * The parts of the client hidden by the closed names given, the visible ones included, since they leave the
	 * form along with it. Which of them a copy may take is decided by the caller against both pipelines.
	 *
	 * @param list<string> $hiddenFieldNames names of {@see self::hiddenFieldNames()}
	 * @return list<string>
	 */
	public function partsOfTheHiddenClient(array $hiddenFieldNames): array
	{
		if (!$this->entityType || $hiddenFieldNames === [])
		{
			return [];
		}

		return $this->availability->partsOfTheHiddenClient($this->entityType, $hiddenFieldNames);
	}

	/**
	 * The values of a multifield of a related entity (the company of a contact, the contacts of a company)
	 * without the types closed to the reader for that entity type in the category of the related entity.
	 * Where its category is not known, the union of the restrictions of all its categories applies.
	 *
	 * @param Collection|array $multifields a collection, or a list of values
	 * @return Collection|array of the same kind as given
	 */
	public function filterMultifields(
		int $ownerTypeId,
		Collection|array $multifields,
		?int $ownerCategoryId = null,
	): Collection|array
	{
		$key = self::ownerKey($ownerTypeId, $ownerCategoryId);
		if (!array_key_exists($key, $this->hiddenTypeIdsByOwner))
		{
			$ownerType = self::entityTypeOf($ownerTypeId);
			$typeIds = $this->isFeatureEnabled() && $ownerType
				? $this->availability->unavailableMultifieldTypeIds(
					$ownerType,
					$ownerCategoryId === null ? null : [$ownerCategoryId],
					$this->readerId,
				)
				: []
			;
			$this->hiddenTypeIdsByOwner[$key] = array_fill_keys($typeIds, true);
		}

		return self::withoutTypes($multifields, $this->hiddenTypeIdsByOwner[$key]);
	}

	/**
	 * Asks for the types closed in every category of the related entities given at once, ahead of
	 * {@see self::filterMultifields()} over a list of them, which then asks nothing for those categories:
	 * without it every category first met by a related entity is asked for on its own. `null` stands for an
	 * entity whose category is not known, the way it does there; a category already asked for and a repeated
	 * one are not asked again. A switched off feature asks nothing.
	 *
	 * @param array<int|null> $ownerCategoryIds
	 */
	public function preloadMultifields(int $ownerTypeId, array $ownerCategoryIds): void
	{
		$ownerType = self::entityTypeOf($ownerTypeId);
		if (!$this->isFeatureEnabled() || !$ownerType)
		{
			return;
		}

		$pending = [];
		foreach ($ownerCategoryIds as $categoryId)
		{
			$categoryId = $categoryId === null ? null : (int)$categoryId;
			$key = self::ownerKey($ownerTypeId, $categoryId);
			if (!array_key_exists($key, $this->hiddenTypeIdsByOwner))
			{
				$pending[$key] = $categoryId;
			}
		}

		if ($pending === [])
		{
			return;
		}

		// An entity of an unknown category asks for every category of the owner, and that answer carries the
		// listed ones too.
		$byCategory = $this->availability->unavailableMultifieldTypeIdsByCategory(
			$ownerType,
			in_array(null, $pending, true) ? null : array_values($pending),
			$this->readerId,
		);

		foreach ($pending as $key => $categoryId)
		{
			if ($categoryId === null)
			{
				$typeIds = array_merge(...array_values($byCategory));
			}
			elseif ($byCategory === [] || isset($byCategory[$categoryId]))
			{
				$typeIds = $byCategory[$categoryId] ?? [];
			}
			else
			{
				// A value standing for no pipeline of the answer is left to filterMultifields() to ask about.
				continue;
			}

			$this->hiddenTypeIdsByOwner[$key] = array_fill_keys($typeIds, true);
		}
	}

	/**
	 * The conditions of a filter without the ones addressing a field closed to the reader.
	 */
	public function sanitizeFilter(array $filter): array
	{
		if (!$this->isActive() || !$this->entityType)
		{
			return $filter;
		}

		return $this->availability->sanitizeFilter($filter, $this->entityType, $this->categoryIds, $this->readerId);
	}

	/**
	 * @return list<string>
	 */
	private function hiddenNamesOfCategory(?int $categoryId): array
	{
		if ($categoryId === null)
		{
			return $this->hiddenFieldNames();
		}

		$byCategory = $this->hiddenNamesByCategory();
		if (isset($byCategory[$categoryId]))
		{
			return $byCategory[$categoryId];
		}

		if (!$this->entityType || ($this->categoryIds === null && $byCategory === []))
		{
			return [];
		}

		if (!isset($this->hiddenNamesOutOfSelection[$categoryId]))
		{
			$names = [];
			$ofCategory = $this->availability->unavailableFieldNamesByCategory(
				$this->entityType,
				[$categoryId],
				$this->readerId,
			);
			foreach ($ofCategory as $categoryNames)
			{
				$names += array_fill_keys($categoryNames, true);
			}
			$this->hiddenNamesOutOfSelection[$categoryId] = array_keys($names);
		}

		return $this->hiddenNamesOutOfSelection[$categoryId];
	}

	/**
	 * @return array<int, list<string>>
	 */
	private function hiddenNamesByCategory(): array
	{
		if ($this->hiddenNamesByCategory === null)
		{
			$this->hiddenNamesByCategory = $this->isFeatureEnabled() && $this->entityType
				? $this->availability->unavailableFieldNamesByCategory(
					$this->entityType,
					$this->categoryIds,
					$this->readerId,
				)
				: []
			;
		}

		return $this->hiddenNamesByCategory;
	}

	/**
	 * Asked once per pipeline met among the rows, never once per row. An item without a pipeline gets the
	 * pipelines of the selection.
	 *
	 * @return array<string, true>
	 */
	private function hiddenTypeIdsOfCategory(?int $categoryId): array
	{
		if (!$this->entityType)
		{
			return [];
		}

		$key = $categoryId === null ? self::NO_CATEGORY : (string)$categoryId;
		if (!isset($this->hiddenTypeIdsByCategory[$key]))
		{
			$typeIds = $this->availability->unavailableMultifieldTypeIds(
				$this->entityType,
				$categoryId === null ? $this->categoryIds : [$categoryId],
				$this->readerId,
			);
			$this->hiddenTypeIdsByCategory[$key] = array_fill_keys($typeIds, true);
		}

		return $this->hiddenTypeIdsByCategory[$key];
	}

	private function isFeatureEnabled(): bool
	{
		$this->featureEnabled ??= (new SystemFieldFeature())->isAvailabilityEnabled();

		return $this->featureEnabled;
	}

	/**
	 * @param array<string, true> $hiddenTypeIds
	 */
	private static function withoutTypes(mixed $multifields, array $hiddenTypeIds): mixed
	{
		if ($hiddenTypeIds === [])
		{
			return $multifields;
		}

		if ($multifields instanceof Collection)
		{
			$visible = new Collection();
			foreach ($multifields->getAll() as $value)
			{
				if (!isset($hiddenTypeIds[(string)$value->getTypeId()]))
				{
					$visible->add(clone $value);
				}
			}

			return $visible;
		}

		if (!is_array($multifields))
		{
			return $multifields;
		}

		return array_filter(
			$multifields,
			static fn (mixed $value): bool => !($value instanceof Value)
				|| !isset($hiddenTypeIds[(string)$value->getTypeId()]),
		);
	}

	private static function ownerKey(int $ownerTypeId, ?int $ownerCategoryId): string
	{
		return $ownerTypeId . ':' . ($ownerCategoryId ?? self::NO_CATEGORY);
	}

	private static function entityTypeOf(int $entityTypeId): ?EntityType
	{
		return EntityType::isValid($entityTypeId) ? new EntityType($entityTypeId) : null;
	}
}
