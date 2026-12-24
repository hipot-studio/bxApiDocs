<?php

declare(strict_types=1);

namespace Bitrix\StaffTrackMobile\Internal\Integration\StaffTrack;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\StaffTrack\Public\Services\CheckInRestSchemaService;

final class CheckInRestSchema
{
	public static function refresh(): void
	{
		if (Loader::includeModule('stafftrack') && class_exists(CheckInRestSchemaService::class))
		{
			ServiceLocator::getInstance()->get(CheckInRestSchemaService::class)->refresh();
		}
	}
}
