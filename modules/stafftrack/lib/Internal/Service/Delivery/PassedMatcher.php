<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\StaffTrack\Internal\Geo\Distance;

/**
 * Whether a stop is passed (AC-061): its driver left a mark no farther than {@see self::RADIUS_METERS} from it.
 * The marks are sifted through a box first and measured by {@see Distance::inMeters()} only inside it; the box is
 * wide enough not to lose a mark the distance takes. The answer is not stored anywhere.
 */
class PassedMatcher
{
	public const RADIUS_METERS = 50;

	private const MAX_LATITUDE = 90.0;
	private const HALF_TURN = 180.0;
	private const FULL_TURN = 360.0;

	/**
	 * Returns whether one of the marks lies within the radius of the point.
	 *
	 * @param float $lat latitude of the stop
	 * @param float $lon longitude of the stop
	 * @param list<array{lat: float, lon: float}> $marks marks of the driver of the stop on its date
	 * @return bool
	 */
	public function isPassed(float $lat, float $lon, array $marks): bool
	{
		$latitudeDelta = Distance::latitudeDegreesFor(self::RADIUS_METERS);
		$longitudeDelta = $this->longitudeDelta($lat, $latitudeDelta);

		foreach ($marks as $mark)
		{
			if (
				abs($mark['lat'] - $lat) > $latitudeDelta
				|| ($longitudeDelta !== null && $this->longitudeGap($lon, $mark['lon']) > $longitudeDelta)
			)
			{
				continue;
			}

			if (Distance::inMeters($lat, $lon, $mark['lat'], $mark['lon']) <= self::RADIUS_METERS)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The half-width of the box in longitude: the radius along the parallel of the band edge nearest to the pole,
	 * where a degree of longitude is the shortest. Null when the band reaches the pole and longitude limits nothing.
	 */
	private function longitudeDelta(float $lat, float $latitudeDelta): ?float
	{
		$edgeLatitude = abs($lat) + $latitudeDelta;
		if ($edgeLatitude >= self::MAX_LATITUDE)
		{
			return null;
		}

		$longitudeDelta = $latitudeDelta / cos(deg2rad($edgeLatitude));

		return $longitudeDelta >= self::HALF_TURN ? null : $longitudeDelta;
	}

	/**
	 * The gap in longitude the shorter way round, as {@see Distance::inMeters()} counts it.
	 */
	private function longitudeGap(float $lon1, float $lon2): float
	{
		$gap = $lon2 - $lon1;

		return abs($gap - self::FULL_TURN * round($gap / self::FULL_TURN));
	}
}
