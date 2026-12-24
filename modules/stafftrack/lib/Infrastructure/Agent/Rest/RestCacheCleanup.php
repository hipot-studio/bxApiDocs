<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Agent\Rest;

use Bitrix\Main\Loader;
use Bitrix\Rest\Engine\ScopeManager;
use Bitrix\Rest\V3\CacheManager;

final class RestCacheCleanup
{
	public static function run(): string
	{
		if (!Loader::includeModule('rest'))
		{
			return '';
		}

		if (class_exists(CacheManager::class))
		{
			CacheManager::cleanAll();
		}

		ScopeManager::cleanCache();

		return '';
	}
}
