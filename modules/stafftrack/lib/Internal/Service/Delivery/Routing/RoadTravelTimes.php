<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * The time of the way by roads: the stored matrix of the date with the reserve of the portal, rounded to the nearest
 * whole second, as the prototype and VROOM get it (PRD Д-5). The meters do not depend on the reserve.
 */
final class RoadTravelTimes implements TravelTimes
{
	private const PERCENT = 100;

	private readonly int $reservePercent;

	/**
	 * @param float $reserve the share added to the time of OSRM: 0.3 for 30 %
	 */
	public function __construct(
		private readonly StoredMatrix $matrix,
		float $reserve,
	)
	{
		$this->reservePercent = (int)round($reserve * self::PERCENT);
	}

	public function has(string $key): bool
	{
		return $this->matrix->has($key);
	}

	public function leg(string $fromKey, string $toKey): ?Leg
	{
		if (!$this->matrix->has($fromKey) || !$this->matrix->has($toKey))
		{
			return null;
		}

		$seconds = $this->matrix->seconds[$fromKey][$toKey] ?? null;
		if ($seconds === null)
		{
			return null;
		}

		// Whole numbers: 605 × 1.3 in floats may fall on either side of 786.5
		$withReserve = intdiv($seconds * (self::PERCENT + $this->reservePercent) + self::PERCENT / 2, self::PERCENT);

		return new Leg($withReserve, $this->matrix->meters[$fromKey][$toKey] ?? null);
	}

	/**
	 * {@see StoredMatrix::isFarFromRoad()}
	 */
	public function isFarFromRoad(string $key): bool
	{
		return $this->matrix->isFarFromRoad($key);
	}
}
