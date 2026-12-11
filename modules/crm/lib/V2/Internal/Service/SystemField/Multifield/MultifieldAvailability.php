<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Multifield;

use Bitrix\Crm\Item;
use Bitrix\Crm\Multifield\Collection;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\SystemField\SurfaceAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;
use Bitrix\Main\DI\ServiceLocator;

/**
 * The single point the surfaces learn the hidden types of a multifield from (API-30, ALG-31).
 *
 * A thin adapter over the names closed to a reader (API-08): the canonical names are narrowed to the
 * types of a multifield, and the types are spelled in the dictionary a surface asks for (API-31). Values
 * are cut out of what was already read and never out of a path of writing, of the search index or of
 * the transfer of values on a merge.
 *
 * Nothing is memoized here, for the reason {@see SurfaceAvailability} gives: the memory of the request
 * lives in the reading service of the foundation and is dropped by it (API-06), a memo on this instance
 * would outlive a write. A switched off feature answers with an empty set before any storage is asked, and
 * a portal that configured nothing for the owner - before its types of a multifield are told. An entity
 * type without multifields answers with an empty set as well.
 *
 * An empty answer means every type is available. Administrators of the portal and of CRM always get an
 * empty answer (API-01).
 *
 * @internal
 */
final class MultifieldAvailability
{
	/**
	 * The characters an operator in front of the name of a field is spelled with, taken from the cut of
	 * API-09: an alphabet and not a list of prefixes, because a consumer reads several of them in a row
	 * and no field of CRM starts with one.
	 */
	private const OPERATOR_CHARACTERS = '!=<>@%?*+';

	private readonly SurfaceAvailability $surfaceAvailability;
	private readonly MultifieldDerivedNames $derivedNames;
	private readonly ?SystemFieldFeature $feature;

	public function __construct(
		?SurfaceAvailability $surfaceAvailability = null,
		?MultifieldDerivedNames $derivedNames = null,
		?SystemFieldFeature $feature = null,
	)
	{
		$serviceLocator = ServiceLocator::getInstance();

		$this->surfaceAvailability = $surfaceAvailability ?? $serviceLocator->get(SurfaceAvailability::class);
		$this->derivedNames = $derivedNames ?? $serviceLocator->get(MultifieldDerivedNames::class);
		$this->feature = $feature;
	}

	/**
	 * `null` in $categoryIds asks for the union over every pipeline of the owner.
	 *
	 * @param int[]|null $categoryIds
	 * @return list<string>
	 */
	public function unavailableTypeIds(EntityType $ownerType, ?array $categoryIds, int $readerId): array
	{
		return self::union($this->unavailableTypeIdsByCategory($ownerType, $categoryIds, $readerId));
	}

	/**
	 * The types kept apart by pipeline, for a caller whose rows belong to different ones. Every pipeline
	 * in the scope is a key of a non-empty answer.
	 *
	 * @param int[]|null $categoryIds
	 * @return array<int, list<string>>
	 */
	public function unavailableTypeIdsByCategory(EntityType $ownerType, ?array $categoryIds, int $readerId): array
	{
		if (!$this->feature()->isAvailabilityEnabled())
		{
			return [];
		}

		// The settings are asked before the types of the owner: telling those reads the settings of the entity
		// type, the map of the dynamic types along, and a portal that configured nothing must not pay for it.
		$namesByCategory = $this->surfaceAvailability->namesByCategory(
			$ownerType,
			$categoryIds,
			$readerId,
			NameDictionary::Canonical,
		);
		if ($namesByCategory === [] || $this->derivedNames->canonicalNames($ownerType) === [])
		{
			return [];
		}

		$typeIdsByCategory = [];
		foreach ($namesByCategory as $categoryId => $names)
		{
			$typeIdsByCategory[$categoryId] = array_values(array_filter(
				$names,
				fn (string $name): bool => $this->derivedNames->isMultifieldName($ownerType, $name),
			));
		}

		return $typeIdsByCategory;
	}

	/**
	 * `CCrmFieldMulti::GetEntityTypeInfos()` without the unavailable types, its shape kept.
	 *
	 * @param int[]|null $categoryIds
	 * @return array<string, array>
	 */
	public function visibleTypeInfos(EntityType $ownerType, ?array $categoryIds, int $readerId): array
	{
		$typeInfos = \CCrmFieldMulti::GetEntityTypeInfos();
		foreach ($this->unavailableTypeIds($ownerType, $categoryIds, $readerId) as $typeId)
		{
			unset($typeInfos[$typeId]);
		}

		return $typeInfos;
	}

	/**
	 * @param int[]|null $categoryIds
	 * @return list<string>
	 */
	public function unavailableNames(
		EntityType $ownerType,
		?array $categoryIds,
		int $readerId,
		NameDictionary $dictionary,
	): array
	{
		return self::union($this->unavailableNamesByCategory($ownerType, $categoryIds, $readerId, $dictionary));
	}

	/**
	 * @param int[]|null $categoryIds
	 * @return array<int, list<string>>
	 */
	public function unavailableNamesByCategory(
		EntityType $ownerType,
		?array $categoryIds,
		int $readerId,
		NameDictionary $dictionary,
	): array
	{
		$namesByCategory = [];
		foreach ($this->unavailableTypeIdsByCategory($ownerType, $categoryIds, $readerId) as $categoryId => $typeIds)
		{
			$names = [];
			foreach ($typeIds as $typeId)
			{
				foreach ($this->derivedNames->derivedNames($typeId, $dictionary) as $name)
				{
					$names[$name] = true;
				}
			}

			$namesByCategory[$categoryId] = array_keys($names);
		}

		return $namesByCategory;
	}

	/**
	 * The same keys of a request of a list without the ones addressing a type closed to the reader - a
	 * condition of the filter or a key of the sorting. The service keys, the numeric keys and the order
	 * of what is left are kept, and a request naming no closed type comes back as it came.
	 *
	 * The dropping is silent and belongs to the surfaces of a list alone: a selection with a condition
	 * over a closed type is obliged to answer what the same selection without it answers, while the same
	 * name in REST v3 answers with an error of an unknown field ([P1.T4]).
	 *
	 * A cut of its own rather than the one of API-09 on purpose: that contract drops every closed system
	 * field, and in the three legacy lists this block owns the multifields alone (section 4 of the SDD,
	 * the border with the block of the legacy surfaces). The shape of a key is read the way API-09 reads
	 * it - an operator in front of the name, and the name upper cased, because that is the spelling its
	 * consumer resolves it by.
	 *
	 * Two dictionaries are cut by: the conditions and the columns of these lists spell a type the legacy
	 * way, the flag of the presence included, while a client column of somebody else's list carries the
	 * same type under a prefix.
	 *
	 * @param array<int|string, mixed> $request
	 * @param int[]|null $categoryIds
	 * @return array<int|string, mixed>
	 */
	public function withoutClosedTypeKeys(
		array $request,
		EntityType $ownerType,
		?array $categoryIds,
		int $readerId,
	): array
	{
		if ($request === [])
		{
			return $request;
		}

		$closed = [];
		foreach ([NameDictionary::Legacy, NameDictionary::GridColumn] as $dictionary)
		{
			foreach ($this->unavailableNames($ownerType, $categoryIds, $readerId, $dictionary) as $name)
			{
				$closed[mb_strtoupper($name)] = true;
			}
		}

		if ($closed === [])
		{
			return $request;
		}

		$kept = [];
		foreach ($request as $key => $value)
		{
			if (is_string($key) && isset($closed[mb_strtoupper(ltrim($key, self::OPERATOR_CHARACTERS))]))
			{
				continue;
			}

			$kept[$key] = $value;
		}

		return $kept;
	}

	/**
	 * Rows of `b_crm_field_multi` (keyed by `TYPE_ID`) without the unavailable types, the keys kept.
	 *
	 * @param array<int|string, array> $rows
	 * @return array<int|string, array>
	 */
	public function filterRows(array $rows, EntityType $ownerType, ?int $categoryId, int $readerId): array
	{
		$hidden = $this->hiddenTypeIdsOfCategory($ownerType, $categoryId, $readerId);
		if ($hidden === [])
		{
			return $rows;
		}

		return array_filter(
			$rows,
			static fn (array $row): bool => !isset($hidden[(string)($row['TYPE_ID'] ?? '')]),
		);
	}

	/**
	 * The types closed to the reader in each of the records of the owner, every record by its own pipeline
	 * (ALG-32) - for a surface showing the values of several records at once. A record nothing is closed
	 * in is absent from the answer.
	 *
	 * The pipelines of the records are read only while the pipelines of the owner close different types:
	 * a rule of the level of all pipelines answers every record without a query. A record whose pipeline
	 * is not among those of the owner gets the union, because the rule of its own is not known.
	 *
	 * A caller that remembers the pipelines of the records it asks about again and again hands its own
	 * reading of them; it is asked only while the pipelines close different types, the way this one is.
	 *
	 * @param int[] $elementIds
	 * @param (\Closure(int[]): array<int, int>)|null $categoryIdsOf the pipelines of the records: elementId =>
	 *     categoryId, a record not found absent
	 * @return array<int, list<string>> elementId => typeIds
	 */
	public function unavailableTypeIdsByElement(
		EntityType $ownerType,
		array $elementIds,
		int $readerId,
		?\Closure $categoryIdsOf = null,
	): array
	{
		$elementIds = array_values(array_unique(array_filter(
			array_map('intval', $elementIds),
			static fn (int $elementId): bool => $elementId > 0,
		)));
		if ($elementIds === [])
		{
			return [];
		}

		$byCategory = $this->unavailableTypeIdsByCategory($ownerType, null, $readerId);
		$union = self::union($byCategory);
		if ($union === [])
		{
			return [];
		}

		$categoryIdsByElement = match (true)
		{
			self::closeTheSameEverywhere($byCategory, $union) => [],
			$categoryIdsOf !== null => $categoryIdsOf($elementIds),
			default => $this->categoryIdsOf($ownerType, $elementIds),
		};

		$typeIdsByElement = [];
		foreach ($elementIds as $elementId)
		{
			$categoryId = $categoryIdsByElement[$elementId] ?? null;
			$typeIds = $categoryId === null ? $union : ($byCategory[$categoryId] ?? $union);
			if ($typeIds !== [])
			{
				$typeIdsByElement[$elementId] = $typeIds;
			}
		}

		return $typeIdsByElement;
	}

	public function filterCollection(
		Collection $collection,
		EntityType $ownerType,
		?int $categoryId,
		int $readerId,
	): Collection
	{
		$hidden = $this->hiddenTypeIdsOfCategory($ownerType, $categoryId, $readerId);
		if ($hidden === [])
		{
			return $collection;
		}

		$visible = new Collection();
		foreach ($collection as $value)
		{
			if (!isset($hidden[(string)$value->getTypeId()]))
			{
				$visible->add(clone $value);
			}
		}

		return $visible;
	}

	/**
	 * @return array<string, true>
	 */
	private function hiddenTypeIdsOfCategory(EntityType $ownerType, ?int $categoryId, int $readerId): array
	{
		$categoryIds = $categoryId === null ? null : [$categoryId];

		return array_fill_keys($this->unavailableTypeIds($ownerType, $categoryIds, $readerId), true);
	}

	/**
	 * @param array<int, list<string>> $byCategory
	 * @param list<string> $union
	 */
	private static function closeTheSameEverywhere(array $byCategory, array $union): bool
	{
		foreach ($byCategory as $typeIds)
		{
			if (count($typeIds) !== count($union))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @param int[] $elementIds
	 * @return array<int, int> elementId => categoryId; empty for an owner without pipelines
	 */
	private function categoryIdsOf(EntityType $ownerType, array $elementIds): array
	{
		$factory = Container::getInstance()->getFactory($ownerType->getId());
		if ($factory === null || !$factory->isCategoriesSupported())
		{
			return [];
		}

		$categoryField = $factory->getEntityFieldNameByMap(Item::FIELD_NAME_CATEGORY_ID);
		$rows = $factory->getDataClass()::query()
			->setSelect(['ID', $categoryField])
			->whereIn('ID', $elementIds)
			->fetchAll()
		;

		$categoryIds = [];
		foreach ($rows as $row)
		{
			$categoryIds[(int)$row['ID']] = (int)$row[$categoryField];
		}

		return $categoryIds;
	}

	/** A fresh switch when none was given - see {@see SystemFieldFeature}. */
	private function feature(): SystemFieldFeature
	{
		return $this->feature ?? new SystemFieldFeature();
	}

	/**
	 * @param array<int, list<string>> $byCategory
	 * @return list<string>
	 */
	private static function union(array $byCategory): array
	{
		$names = [];
		foreach ($byCategory as $categoryNames)
		{
			foreach ($categoryNames as $name)
			{
				$names[$name] = true;
			}
		}

		return array_keys($names);
	}
}
