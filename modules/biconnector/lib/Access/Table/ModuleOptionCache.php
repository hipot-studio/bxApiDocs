<?php

namespace Bitrix\BIConnector\Access\Table;

use Bitrix\Main\Config\Option;

final class ModuleOptionCache extends Option
{
	public static function reset(string $moduleId): void
	{
		static::clearCache($moduleId);
	}

	public static function loadModuleTriggers(string $moduleId): void
	{
		static::loadTriggers($moduleId);
	}
}
