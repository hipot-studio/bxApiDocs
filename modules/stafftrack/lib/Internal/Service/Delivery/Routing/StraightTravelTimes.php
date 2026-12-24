<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * Straight-line travel times use the speed of the travel mode, rounded to whole seconds. A road outage adds the
 * reserve (PRD Д-5, Д-9). A portal without road routing uses no reserve. A leg has no displayed distance.
 *
 * The distance and the arithmetic are the ones of the prototype: the haversine in meters, not rounded, then the time
 * with the reserve rounded once.
 */
final class StraightTravelTimes implements TravelTimes
{
	public const SPEED_KMH = 25;
	private const WALKING_SPEED_KMH = 5;
	private const CYCLING_SPEED_KMH = 15;

	private const METERS_IN_KILOMETER = 1000;
	private const SECONDS_IN_HOUR = 3600;
	private const EARTH_RADIUS_METERS = 6371000;

	/**
	 * @param array<string, array{float, float}> $places latitude and longitude by key
	 * @param float $reserve the share added to the time: 0.3 for 30 %
	 */
	public function __construct(
		private readonly array $places,
		private readonly float $reserve,
		private readonly string $mode = 'car',
	)
	{
	}

	public function has(string $key): bool
	{
		return isset($this->places[$key]);
	}

	public function leg(string $fromKey, string $toKey): ?Leg
	{
		$from = $this->places[$fromKey] ?? null;
		$to = $this->places[$toKey] ?? null;
		if ($from === null || $to === null)
		{
			return null;
		}

		$meters = $this->haversine($from, $to);
		$speed = match ($this->mode)
		{
			'foot' => self::WALKING_SPEED_KMH,
			'bike' => self::CYCLING_SPEED_KMH,
			default => self::SPEED_KMH,
		};
		$metersInHour = $speed * self::METERS_IN_KILOMETER;
		// In the order of the prototype: the same floats round to the same second
		$seconds = $meters * self::SECONDS_IN_HOUR / $metersInHour * (1 + $this->reserve);

		return new Leg((int)floor($seconds + 0.5), null);
	}

	/**
	 * @param array{float, float} $from
	 * @param array{float, float} $to
	 */
	private function haversine(array $from, array $to): float
	{
		$radians = M_PI / 180;
		$dLatitude = ($to[0] - $from[0]) * $radians;
		$dLongitude = ($to[1] - $from[1]) * $radians;
		$h = sin($dLatitude / 2) ** 2
			+ cos($from[0] * $radians) * cos($to[0] * $radians) * sin($dLongitude / 2) ** 2
		;

		return 2 * self::EARTH_RADIUS_METERS * asin(sqrt($h));
	}
}
