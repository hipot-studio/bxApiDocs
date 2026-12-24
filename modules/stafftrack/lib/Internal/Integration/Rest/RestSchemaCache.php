<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Rest;

use Bitrix\Main\Loader;
use Bitrix\Rest\V3\CacheManager;

final class RestSchemaCache
{
	public static function clean(): void
	{
		if (Loader::includeModule('rest') && class_exists(CacheManager::class))
		{
			CacheManager::cleanAll();
		}
	}
}
