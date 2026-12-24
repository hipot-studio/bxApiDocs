<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Config;

use Bitrix\BizprocDesigner\Public\Feature\Editor\FieldsFrameworkFlag;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Loader;

/**
 * The settings of activities and their declarations live in bizproc, the switch of the fields framework is a flag
 * of the designer: one flag governs both.
 *
 * The flag class came to the designer on 15.09 (26.1400.0). The feature manager takes a flag class it cannot find
 * for one removed from the code and answers that it is on, so the class is checked first: with an older designer
 * the feature is off, and a save keeps hidden settings and does not check `Depends`. The namespace of the designer
 * is registered when the module is included, so the module is included before the check. When the flag leaves
 * the code, this class goes together with the checks that call it.
 */
final class FieldsFrameworkFeature
{
	public static function isEnabled(): bool
	{
		return Loader::includeModule('bizprocdesigner') && self::isFlagEnabled(FieldsFrameworkFlag::class);
	}

	/**
	 * @param class-string $flag
	 */
	private static function isFlagEnabled(string $flag): bool
	{
		return class_exists($flag) && Feature::isEnabled($flag);
	}
}
