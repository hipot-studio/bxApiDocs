<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Contract;

use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSettings;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentOutOfRangeException;

/**
 * The own conditions of a scanner node: the threshold N and the parameters of its source. The threshold rule is
 * common to the scanner nodes: an integer of 1 to 999 minutes, hours or days, not below the lowest N of the scanner.
 */
final class RunScanConditions
{
	public const UNIT_MINUTES = 'm';
	public const UNIT_HOURS = 'h';
	public const UNIT_DAYS = 'd';

	public const MIN_VALUE = 1;
	public const MAX_VALUE = 999;

	public const ERROR_NOT_INTEGER = 'threshold_not_integer';
	public const ERROR_OUT_OF_RANGE = 'threshold_out_of_range';
	public const ERROR_UNKNOWN_UNIT = 'threshold_unknown_unit';
	public const ERROR_BELOW_MINIMUM = 'threshold_below_minimum';

	private const UNIT_SECONDS = [
		self::UNIT_MINUTES => 60,
		self::UNIT_HOURS => 3600,
		self::UNIT_DAYS => 86400,
	];

	/**
	 * @param array $params the own conditions of the source, as the node keeps them in its rules
	 */
	public function __construct(
		public readonly int $thresholdSeconds,
		public readonly array $params = [],
	)
	{
		if ($thresholdSeconds < 1)
		{
			throw new ArgumentOutOfRangeException('thresholdSeconds', 1);
		}
	}

	public function getParam(string $name, mixed $default = null): mixed
	{
		return $this->params[$name] ?? $default;
	}

	/**
	 * @return list<string> the ERROR_* codes, empty - the threshold is valid
	 */
	public static function validateThreshold(mixed $value, mixed $unit): array
	{
		$errors = [];

		$number = self::parseInteger($value);
		if ($number === null)
		{
			$errors[] = self::ERROR_NOT_INTEGER;
		}
		elseif ($number < self::MIN_VALUE || $number > self::MAX_VALUE)
		{
			$errors[] = self::ERROR_OUT_OF_RANGE;
		}

		$isKnownUnit = is_string($unit) && isset(self::UNIT_SECONDS[$unit]);
		if (!$isKnownUnit)
		{
			$errors[] = self::ERROR_UNKNOWN_UNIT;
		}

		if (
			$errors === []
			&& self::toSeconds($number, $unit) < (new RunScanSettings())->getMinThresholdSeconds()
		)
		{
			$errors[] = self::ERROR_BELOW_MINIMUM;
		}

		return $errors;
	}

	public static function toSeconds(int $value, string $unit): int
	{
		if (!isset(self::UNIT_SECONDS[$unit]))
		{
			throw new ArgumentException('Unknown unit of a threshold: ' . $unit, 'unit');
		}

		return $value * self::UNIT_SECONDS[$unit];
	}

	private static function parseInteger(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value;
		}

		if (is_string($value) && preg_match('/^-?\d{1,18}$/', $value) === 1)
		{
			return (int)$value;
		}

		return null;
	}
}
