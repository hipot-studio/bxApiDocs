<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Timeline\Item\Activity\StaffTrack;

use Bitrix\Main\Application;
use Bitrix\Main\Context\Culture;

/**
 * Values of a visit of the module of visits (stafftrack) shown in the timeline: the time of the window and the
 * quantity of a product, in the formats of the culture of the portal (of the site), not of the user, since a pull
 * payload is built once for every user.
 */
final class VisitValueFormatter
{
	public const MINUTES_IN_DAY = 1440;

	private const DEFAULT_TIME_FORMAT = 'H:i';
	private const QUANTITY_PRECISION = 4;

	/**
	 * The time of a minute of the day (0-1440) in the short time format of the culture; null for another value.
	 */
	public static function minutesAsTime(mixed $minutes): ?string
	{
		if (!is_numeric($minutes))
		{
			return null;
		}

		$minutes = (int)$minutes;
		if ($minutes < 0 || $minutes > self::MINUTES_IN_DAY)
		{
			return null;
		}

		$format = self::getCulture()?->getShortTimeFormat();
		$format = is_string($format) && $format !== '' ? $format : self::DEFAULT_TIME_FORMAT;
		if ($minutes === self::MINUTES_IN_DAY)
		{
			// the end of the day stays 24:00 in a 24-hour format, a 12-hour one shows the midnight
			$format = preg_replace('/(?<!\\\\)[HG]/', '\\\\2\\\\4', $format);
		}

		$timestamp = mktime(intdiv($minutes, 60) % 24, $minutes % 60, 0, 1, 1, 2000);

		return (string)FormatDate($format, $timestamp);
	}

	/**
	 * The time 'HH:MM' of the data of a history entry in the short time format of the culture; a value of another
	 * form is returned as it is, null for an empty one.
	 */
	public static function clockTimeAsTime(mixed $time): ?string
	{
		if (!is_string($time) || $time === '')
		{
			return null;
		}

		if (preg_match('/^(\d{1,2}):(\d{2})$/', $time, $matches) !== 1 || (int)$matches[2] > 59)
		{
			return $time;
		}

		return self::minutesAsTime((int)$matches[1] * 60 + (int)$matches[2]) ?? $time;
	}

	/**
	 * A quantity without trailing zeros, with the separators of numbers of the culture.
	 */
	public static function quantity(float $quantity): string
	{
		$fixed = rtrim(rtrim(number_format($quantity, self::QUANTITY_PRECISION, '.', ''), '0'), '.');
		$dotPosition = strpos($fixed, '.');
		$decimals = $dotPosition === false ? 0 : strlen($fixed) - $dotPosition - 1;

		$culture = self::getCulture();
		$decimalSeparator = $culture?->getNumberDecimalSeparator();
		$thousandsSeparator = $culture?->getNumberThousandsSeparator();

		return number_format(
			(float)$fixed,
			$decimals,
			is_string($decimalSeparator) && $decimalSeparator !== '' ? $decimalSeparator : '.',
			is_string($thousandsSeparator) ? $thousandsSeparator : '',
		);
	}

	private static function getCulture(): ?Culture
	{
		return Application::getInstance()->getContext()?->getCulture();
	}
}
