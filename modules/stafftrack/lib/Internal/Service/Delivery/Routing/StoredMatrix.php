<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * The travel matrix of a date as the portal keeps it: the time and the meters of OSRM between every two places, by the
 * keys of the places ({@see PlaceKey}), without the reserve.
 */
final class StoredMatrix
{
	public const FAR_FROM_ROAD_METERS = 500;

	/**
	 * @param array<string, array{lat: float, lon: float, snap: ?float}> $places by key; snap is the distance from the
	 *     place to the road it is driven to, in meters, null when OSRM did not tell it
	 * @param array<string, array<string, ?int>> $seconds by the key of the place the way starts at and the key of the
	 *     place it ends at; null when OSRM found no way
	 * @param array<string, array<string, ?int>> $meters the same
	 * @param array<string, bool> $waysByPlace reachability in the complete matrix for projected rows
	 */
	public function __construct(
		public readonly array $places,
		public readonly array $seconds,
		public readonly array $meters,
		private readonly array $waysByPlace = [],
	)
	{
	}

	/**
	 * Whether the matrix has the row and the column of the place.
	 */
	public function has(string $key): bool
	{
		return isset($this->places[$key], $this->seconds[$key]);
	}

	/**
	 * Whether a place of the matrix has no road time (PRD Д-8): it lies further than 500 m from a road, or there is no
	 * way to it and from it. A place the matrix does not have yet is not far: its time has not been counted.
	 */
	public function isFarFromRoad(string $key): bool
	{
		if (!$this->has($key))
		{
			return false;
		}

		$snap = $this->places[$key]['snap'];
		if ($snap !== null && $snap > self::FAR_FROM_ROAD_METERS)
		{
			return true;
		}

		return !$this->hasWay($key);
	}

	private function hasWay(string $key): bool
	{
		if (isset($this->waysByPlace[$key]))
		{
			return $this->waysByPlace[$key];
		}

		$hasOthers = false;
		foreach ($this->places as $other => $place)
		{
			if ($other === $key || !isset($this->seconds[$other]))
			{
				continue;
			}

			$hasOthers = true;
			if (isset($this->seconds[$key][$other]) || isset($this->seconds[$other][$key]))
			{
				return true;
			}
		}

		return !$hasOthers;
	}
}
