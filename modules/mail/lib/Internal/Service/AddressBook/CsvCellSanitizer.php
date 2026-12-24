<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\AddressBook;

/**
 * Protects a CSV cell from being run as a formula by a spreadsheet: a value that starts with a formula character,
 * possibly after leading blanks, or with a tab or a carriage return gets a leading apostrophe.
 */
final class CsvCellSanitizer
{
	private const FORMULA_PREFIX_PATTERN = '/^(?:[\t\r]|[\x00-\x20]*[=+\-@])/';

	public static function sanitize(string $value): string
	{
		if (preg_match(self::FORMULA_PREFIX_PATTERN, $value) === 1)
		{
			return "'" . $value;
		}

		return $value;
	}
}
