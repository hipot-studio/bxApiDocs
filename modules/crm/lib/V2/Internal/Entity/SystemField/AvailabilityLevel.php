<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\SystemField;

use Bitrix\Crm\V2\Public\EntityType;

/**
 * Whether an entity type carries the level "all pipelines" of the availability of a system field
 * ({@see AvailabilityRule::CATEGORY_ID_ALL}), and the category a request naming none addresses.
 *
 * Contacts and companies have none. Their categories are separate groups - the ordinary ones in the
 * category 0, the suppliers of the inventory in a category of their own - so a setting made in one of
 * them reaches no other, and a category created later inherits nothing. Every other entity type keeps
 * the level: the pipelines of deals and smart processes inherit it, and the lead and the quote, which
 * have no pipelines at all, store their only setting under it.
 *
 * This is the single place the rule lives in: the reading service, the surfaces, the write and the form
 * ask it instead of looking at the entity type themselves.
 *
 * @internal
 */
final class AvailabilityLevel
{
	private const ENTITY_TYPES_WITHOUT_LEVEL_ALL = [
		EntityType::CONTACT,
		EntityType::COMPANY,
	];

	/** The category of the ordinary contacts and companies - a category of its own, not "no category". */
	private const DEFAULT_CATEGORY_ID = 0;

	public static function hasLevelAll(EntityType $entityType): bool
	{
		return !in_array($entityType->getId(), self::ENTITY_TYPES_WITHOUT_LEVEL_ALL, true);
	}

	/**
	 * The category a request addresses: the one it names, and where it names none, the level for an entity
	 * type that has one and the default category for an entity type that has not.
	 */
	public static function resolveCategoryId(EntityType $entityType, ?int $categoryId): int
	{
		if ($categoryId !== null)
		{
			return $categoryId;
		}

		return self::hasLevelAll($entityType) ? AvailabilityRule::CATEGORY_ID_ALL : self::DEFAULT_CATEGORY_ID;
	}

	/**
	 * The category a write, a reset and the form of the setting address: for an entity type with the level,
	 * `null` stays `null`, which the guard reads as the level; an entity type without it gets the default
	 * category when it names none.
	 */
	public static function addressedCategoryId(EntityType $entityType, ?int $categoryId): ?int
	{
		return self::hasLevelAll($entityType) ? $categoryId : self::resolveCategoryId($entityType, $categoryId);
	}
}
