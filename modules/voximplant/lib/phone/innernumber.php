<?php

namespace Bitrix\Voximplant\Phone;

final class InnerNumber
{
	public const MAX_LENGTH = 10;
	// Inner numbers up to this length existed before MAX_LENGTH was raised and are still matched for external calls.
	public const LEGACY_MAX_LENGTH = 4;

	public static function normalize(?string $value): string
	{
		if ($value === null || $value === '')
		{
			return '';
		}

		return preg_replace('/\D/', '', $value);
	}

	public static function isValid(string $number): bool
	{
		return preg_match('/^\d{1,' . self::MAX_LENGTH . '}\z/', $number) === 1;
	}
}
