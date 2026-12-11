<?php

namespace Bitrix\Lists\Security;

use Bitrix\Iblock\IblockTable;

/**
 * Decides whether a collection of sections or elements of a list may be read.
 * The collection is filtered by the native iblock rights afterwards, so only the denied lists permission matters.
 */
final class CollectionReadPolicy
{
	public static function canRead(RightParam $rightParam, int|string $listsPermission): bool
	{
		if (is_int($listsPermission) && $listsPermission < 0)
		{
			return false;
		}

		if ($listsPermission !== \CListPermissions::ACCESS_DENIED)
		{
			return true;
		}

		// Extended rights outside a group: the lists permission of such a list is the iblock permission,
		// while the rights are granted on sections and elements.
		$iblockId = (int)$rightParam->getIblockId();
		if ((int)$rightParam->getSocnetGroupId() > 0 || $iblockId <= 0)
		{
			return false;
		}

		if (\CIBlock::GetArrayByID($iblockId, 'RIGHTS_MODE') !== IblockTable::RIGHTS_EXTENDED)
		{
			return false;
		}

		$typePermission = \CLists::GetPermission($rightParam->getIblockTypeId());

		return is_array($typePermission) && $typePermission !== [];
	}
}
