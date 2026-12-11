<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Service\SystemField;

use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\SystemField\CompositeFieldRegistry;
use Bitrix\Crm\V2\Internal\Service\SystemField\ListRequestSanitizer;
use Bitrix\Crm\V2\Internal\Service\SystemField\Multifield\MultifieldAvailability;
use Bitrix\Crm\V2\Internal\Service\SystemField\SurfaceAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;

/**
 * What the mobile surfaces of CRM may not show a reader: the system fields and the types of a multifield
 * closed to them, and the conditions of a filter that address such a field.
 *
 * The one door of the settings of system fields for another module. It holds no rules of its own and
 * delegates every answer to the services of CRM; the state of the switch is not repeated here and is
 * read from {@see SystemFieldFeature}.
 *
 * `null` in $categoryIds means every pipeline of the entity type, and the answer is then the union of
 * their restrictions. An empty answer means everything is available. Administrators of the portal and
 * of CRM always get an empty answer. The reader 0 - a call outside the hit of a user - is closed every
 * configured field.
 *
 * With the switch off every method answers with an empty set, or with the filter it was given, and asks
 * the storage nothing. Nothing is cached here: the answers are remembered by the services underneath for
 * the request and dropped by them when a setting is saved.
 */
final class MobileFieldAvailability
{
	/**
	 * The names in the dictionary of the factory - the keys of the data of an item and of its select.
	 * A closed type of a multifield brings its flag of presence along, since the data of an item carries
	 * it as a field of its own.
	 *
	 * @param int[]|null $categoryIds
	 * @return list<string>
	 */
	public function unavailableFieldNames(EntityType $entityType, ?array $categoryIds, int $readerId): array
	{
		return self::union($this->unavailableFieldNamesByCategory($entityType, $categoryIds, $readerId));
	}

	/**
	 * The same names kept apart by pipeline, for rows of different pipelines. Every pipeline in the scope
	 * is a key of a non-empty answer, with an empty list where nothing is closed.
	 *
	 * @param int[]|null $categoryIds
	 * @return array<int, list<string>> categoryId => names
	 */
	public function unavailableFieldNamesByCategory(
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
	): array
	{
		if (!$this->isEnabled())
		{
			return [];
		}

		$byCategory = $this->surfaceAvailability()->namesByCategory(
			$entityType,
			$categoryIds,
			$readerId,
			NameDictionary::Canonical,
		);
		$multifieldNames = $this->multifieldAvailability()->unavailableNamesByCategory(
			$entityType,
			$categoryIds,
			$readerId,
			NameDictionary::Legacy,
		);
		foreach ($multifieldNames as $categoryId => $names)
		{
			$byCategory[$categoryId] = array_values(array_unique([...($byCategory[$categoryId] ?? []), ...$names]));
		}

		return $byCategory;
	}

	/**
	 * The identifiers of the columns of a list, the client columns of a type of a multifield included.
	 *
	 * @param int[]|null $categoryIds
	 * @return list<string>
	 */
	public function unavailableColumnNames(EntityType $entityType, ?array $categoryIds, int $readerId): array
	{
		if (!$this->isEnabled())
		{
			return [];
		}

		return $this->surfaceAvailability()->unavailableNames(
			$entityType,
			$categoryIds,
			$readerId,
			NameDictionary::GridColumn,
		);
	}

	/**
	 * The types of a multifield closed to the reader, as `PHONE` or `EMAIL`.
	 *
	 * @param int[]|null $categoryIds
	 * @return list<string>
	 */
	public function unavailableMultifieldTypeIds(EntityType $ownerType, ?array $categoryIds, int $readerId): array
	{
		if (!$this->isEnabled())
		{
			return [];
		}

		return $this->multifieldAvailability()->unavailableTypeIds($ownerType, $categoryIds, $readerId);
	}

	/**
	 * The same types kept apart by pipeline, for related records of different pipelines cut at once: the
	 * rules of every pipeline listed are read together rather than one pipeline at a time.
	 *
	 * An empty answer means every type is available in every pipeline asked about: the switch is off, the
	 * owner carries no setting, or its entity type has no multifields. Otherwise every pipeline of the scope
	 * is a key, with an empty list where nothing is closed. The scope is the pipelines listed, and every
	 * pipeline of the owner for `null`. A negative value names no pipeline and is absent from the answer,
	 * except the level "all pipelines" (`-1`) of an entity type that has one; a contact and a company have
	 * none, and `-1` among their pipelines stands for every pipeline of the owner.
	 *
	 * @param int[]|null $categoryIds
	 * @return array<int, list<string>> categoryId => types of a multifield
	 */
	public function unavailableMultifieldTypeIdsByCategory(
		EntityType $ownerType,
		?array $categoryIds,
		int $readerId,
	): array
	{
		if (!$this->isEnabled())
		{
			return [];
		}

		return $this->multifieldAvailability()->unavailableTypeIdsByCategory($ownerType, $categoryIds, $readerId);
	}

	/**
	 * The same filter without the conditions addressing a closed field; the service keys and the order
	 * of what is left are kept.
	 *
	 * @param int[]|null $categoryIds
	 */
	public function sanitizeFilter(array $filter, EntityType $entityType, ?array $categoryIds, int $readerId): array
	{
		if (!$this->isEnabled())
		{
			return $filter;
		}

		return $this->listRequestSanitizer()->sanitizeFilter($filter, $entityType, $categoryIds, $readerId);
	}

	/**
	 * The fields a copy takes from its source past the closed ones given: the parts of a hidden client,
	 * whose visible parts leave the form along with it - see
	 * {@see CompositeFieldRegistry::partsOfTheHiddenClient()}.
	 *
	 * @param list<string> $unavailableFieldNames the names of {@see self::unavailableFieldNames()}
	 * @return list<string>
	 */
	public function partsOfTheHiddenClient(EntityType $entityType, array $unavailableFieldNames): array
	{
		return ServiceLocator::getInstance()
			->get(CompositeFieldRegistry::class)
			->partsOfTheHiddenClient($entityType, $unavailableFieldNames)
		;
	}

	/** A fresh switch on every call - see {@see SystemFieldFeature}. */
	private function isEnabled(): bool
	{
		return (new SystemFieldFeature())->isAvailabilityEnabled();
	}

	private function surfaceAvailability(): SurfaceAvailability
	{
		return ServiceLocator::getInstance()->get(SurfaceAvailability::class);
	}

	private function multifieldAvailability(): MultifieldAvailability
	{
		return ServiceLocator::getInstance()->get(MultifieldAvailability::class);
	}

	private function listRequestSanitizer(): ListRequestSanitizer
	{
		return ServiceLocator::getInstance()->get(ListRequestSanitizer::class);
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
