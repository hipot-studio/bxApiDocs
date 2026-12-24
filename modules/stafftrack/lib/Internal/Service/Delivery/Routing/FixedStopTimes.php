<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/**
 * The times of a stop of a past date as its issue fixed them (PRD Д-12): the one rule of the lateness and of the end
 * of the day for the stops that are not planned any more, shared by the routes of the page and the problems of the
 * filter. A stop that was not issued has no times.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type PlanTimes from StopRepository
 * @phpstan-type FixedTimes array{
 *     arrival: ?int,
 *     departure: ?int,
 *     waitSeconds: int,
 *     lateSeconds: int,
 *     afterDayEnd: bool,
 *     fixed: bool,
 * }
 */
final class FixedStopTimes
{
	private const SECONDS_IN_MINUTE = 60;

	/**
	 * On a route with an issue snapshot a stop with no saved arrival was passed over by the planner.
	 *
	 * @param list<StoredStop> $stops
	 * @param array<int, PlanTimes> $planTimes
	 * @return array<int, true>
	 */
	public static function untimedIds(array $stops, array $planTimes): array
	{
		$ids = [];
		foreach ($stops as $stop)
		{
			if ($stop['issueId'] !== null && !isset($planTimes[$stop['id']]['arrival']))
			{
				$ids[$stop['id']] = true;
			}
		}

		return $ids;
	}

	/**
	 * @param StoredStop $stop
	 * @param array<int, PlanTimes> $planTimes the times the issues fixed, by stop id
	 * @param int $dayTo the end of the working day in seconds
	 * @return FixedTimes
	 */
	public static function of(array $stop, array $planTimes, int $dayTo): array
	{
		$times = $stop['issueId'] !== null ? ($planTimes[$stop['id']] ?? null) : null;

		return self::forWindow($times, $stop['windowFrom'], $stop['windowTo'], $dayTo);
	}

	/**
	 * @param array{arrival: ?int, departure: ?int}|null $times
	 * @return FixedTimes
	 */
	public static function forWindow(?array $times, ?int $fromMinutes, ?int $toMinutes, int $dayTo): array
	{
		$arrival = $times['arrival'] ?? null;
		$departure = $times['departure'] ?? null;
		$from = $fromMinutes === null ? null : $fromMinutes * self::SECONDS_IN_MINUTE;
		$to = $toMinutes === null ? null : $toMinutes * self::SECONDS_IN_MINUTE;

		return [
			'arrival' => $arrival,
			'departure' => $departure,
			'waitSeconds' => $arrival !== null && $from !== null ? max(0, $from - $arrival) : 0,
			'lateSeconds' => $arrival !== null && $to !== null && $arrival > $to ? $arrival - $to : 0,
			'afterDayEnd' => $departure !== null && $departure > $dayTo,
			'fixed' => $times !== null,
		];
	}
}
