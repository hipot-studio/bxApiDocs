<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Quota;

use Bitrix\Main\Localization\Loc;

/**
 * Writes a size in bytes the way a person reads it, digit for digit as the client does in
 * restrictions-settings: the server now draws the same sizes in the rows of the list.
 */
final class QuotaSizeFormatter
{
	private const SIZE_KEYS = [
		'DISK_QUOTA_SIZE_FORMATTER_SIZE_BYTES',
		'DISK_QUOTA_SIZE_FORMATTER_SIZE_KB',
		'DISK_QUOTA_SIZE_FORMATTER_SIZE_MB',
		'DISK_QUOTA_SIZE_FORMATTER_SIZE_GB',
		'DISK_QUOTA_SIZE_FORMATTER_SIZE_TB',
	];

	private const DEFAULT_DECIMAL_SEPARATOR = '.';
	private const SIZE_STEP = 1024;
	private const FRACTION_DIGITS = 1;

	public function format(int $bytes): string
	{
		$lastUnit = count(self::SIZE_KEYS) - 1;
		$value = (float)$bytes;
		$unit = 0;

		while ($value >= self::SIZE_STEP && $unit < $lastUnit)
		{
			$value /= self::SIZE_STEP;
			$unit++;
		}

		// 1023.99 of a unit is written as 1024.0, and 1024 of a unit is one of the next
		$rounded = round($value, self::FRACTION_DIGITS);
		if ($rounded >= self::SIZE_STEP && $unit < $lastUnit)
		{
			$value = $rounded / self::SIZE_STEP;
			$unit++;
		}

		$fractionDigits = floor($value) === $value ? 0 : self::FRACTION_DIGITS;
		$number = number_format($value, $fractionDigits, $this->getDecimalSeparator(), '');

		return (string)Loc::getMessage(self::SIZE_KEYS[$unit], ['#NUMBER#' => $number]);
	}

	private function getDecimalSeparator(): string
	{
		$separator = (string)Loc::getMessage('DISK_QUOTA_SIZE_FORMATTER_DECIMAL_SEPARATOR');

		return mb_strlen($separator) === 1 ? $separator : self::DEFAULT_DECIMAL_SEPARATOR;
	}
}
