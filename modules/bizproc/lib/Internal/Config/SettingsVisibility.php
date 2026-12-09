<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Config;

use Bitrix\Main\Config\Option;

final class SettingsVisibility
{
	public static function isEnabled(): bool
	{
		return Option::get('bizproc', 'settings_visibility_v1_enabled', 'N') === 'Y';
	}
}
