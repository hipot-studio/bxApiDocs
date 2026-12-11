<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Public\Feature;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Lets the portal take the "System text size" mode of the mobile app back without an app release:
 * main:feature:disable / enable / reset, or UserIdRule / ModuleMinVersionRule for a narrower audience.
 * The app reads it as featureFlags.app_font_size_system of the checkout response.
 */
final class AppFontSizeSystemFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}
}
