<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * The key of a place of the travel matrix: its coordinates to six digits. A stop moved by more than that is a new
 * place with a row and a column of its own.
 */
final class PlaceKey
{
	private const PATTERN = '/^(-?\d{1,3}\.\d{6}),(-?\d{1,3}\.\d{6})$/';
	private const MAX_LATITUDE = 90;
	private const MAX_LONGITUDE = 180;

	public static function of(float $latitude, float $longitude): string
	{
		return sprintf('%.6F,%.6F', $latitude, $longitude);
	}

	/**
	 * @return array{float, float}|null [latitude, longitude] of the key; null when it is no key of a place
	 */
	public static function coordinates(string $key): ?array
	{
		if (!preg_match(self::PATTERN, $key, $match))
		{
			return null;
		}

		$latitude = (float)$match[1];
		$longitude = (float)$match[2];
		if (abs($latitude) > self::MAX_LATITUDE || abs($longitude) > self::MAX_LONGITUDE)
		{
			return null;
		}

		return [$latitude, $longitude];
	}
}
