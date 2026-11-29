<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Localization;

use Bitrix\Main\Context;

/**
 * Writes whole numbers the way the culture of the portal groups their thousands.
 */
final class CultureNumberFormatter
{
	/**
	 * The mark between groups of thousands in the current culture. A hit without a culture
	 * (an agent, a console) groups nothing.
	 */
	public static function thousandsSeparator(): string
	{
		$culture = Context::getCurrent()?->getCulture();

		return $culture === null ? '' : (string)$culture->getNumberThousandsSeparator();
	}

	public static function formatInteger(int $value): string
	{
		return number_format($value, 0, '', self::thousandsSeparator());
	}
}
