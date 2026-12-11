<?php

namespace Bitrix\Crm\Multifield;

use CCrmOwnerType;

/**
 * ENTITY_ID of a multifield owner: a smart process and its suspended twin are stored as a decimal entityTypeId,
 * other types keep their names. DYNAMIC_<id> and SUS_DYNAMIC_<id> are not recognized as owners.
 */
final class OwnerEntityIdConverter
{
	public static function toEntityId(int $entityTypeId): string
	{
		if (self::isSmartProcessOwner($entityTypeId))
		{
			return (string)$entityTypeId;
		}

		return CCrmOwnerType::ResolveName($entityTypeId);
	}

	public static function toEntityTypeId(string $entityId): int
	{
		if (preg_match('/^[1-9][0-9]*$/', $entityId) === 1)
		{
			$entityTypeId = (int)$entityId;
			if ((string)$entityTypeId === $entityId && self::isSmartProcessOwner($entityTypeId))
			{
				return $entityTypeId;
			}
		}

		$entityTypeId = CCrmOwnerType::ResolveID($entityId);
		if (self::isSmartProcessOwner($entityTypeId))
		{
			return CCrmOwnerType::Undefined;
		}

		return $entityTypeId;
	}

	private static function isSmartProcessOwner(int $entityTypeId): bool
	{
		return
			CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId)
			|| CCrmOwnerType::isPossibleSuspendedDynamicTypeId($entityTypeId);
	}
}
