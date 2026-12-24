<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\StaffTrackMobile;

use Bitrix\Main\Loader;
use Bitrix\StaffTrackMobile\Public\Features\CheckInFeature;

final class CheckInFeatureAccess
{
	public static function isAvailable(): bool
	{
		return Loader::includeModule('stafftrackmobile') && class_exists(CheckInFeature::class);
	}

	public static function isEnabled(): bool
	{
		return class_exists(CheckInFeature::class) && (new CheckInFeature())->isEnabled();
	}
}
