<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Service\Rest;

use Bitrix\Iblock\PropertyTable;
use CIBlock;

/**
 * Single point of iblock property cache invalidation for the product property Rest services.
 * Called once per operation, only after a write, with the catalog iblock that write touched.
 */
final class PropertyCacheCleaner
{
	public static function clearByIblockId(int $iblockId): void
	{
		PropertyTable::cleanCache();
		CIBlock::clearIblockTagCache($iblockId);
	}
}
