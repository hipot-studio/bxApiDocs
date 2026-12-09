<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Access;

use Bitrix\Main\Config\Option;

final class ManualStartRightsOption
{
	public const MODULE_ID = 'bizproc';
	public const NAME = 'manual_start_rights_enabled';
	public const VALUE_ENABLED = 'Y';
	public const VALUE_DISABLED = 'N';

	public static function isEnabled(): bool
	{
		return Option::get(self::MODULE_ID, self::NAME, self::VALUE_DISABLED) === self::VALUE_ENABLED;
	}

	public static function enable(): void
	{
		Option::set(self::MODULE_ID, self::NAME, self::VALUE_ENABLED);
	}
}
