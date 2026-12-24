<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/**
 * What giving a stop to each of the drivers does to his route (PRD SC-3, И-6): the best place of the stop in it by
 * {@see BestPlace}. The choice of the driver shows it, and the stop given to a driver without a place takes it.
 *
 * The plan of the date is read once with a copy of the stop given to each driver: the reader plans the routes of the
 * drivers apart, and a copy gets the bases the stop has at its driver. A copy has the last place by route: it goes
 * after the issued stops and leaves the other stops of the driver in the order of the list they have without it.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type Place from BestPlace
 */
class CandidatePlaces
{
	public function __construct(
		private readonly DayPlanInputReader $reader = new DayPlanInputReader(),
		private readonly BestPlace $bestPlace = new BestPlace(),
	)
	{
	}

	/**
	 * @param StoredStop $stop a stop that is not issued
	 * @param list<StoredStop> $runStops the stops of the runs of the date of the stop as they are
	 * @param list<int> $driverIds
	 * @param bool $byRoads false — by the straight line, where a route without a start has nothing to count
	 *     (design 10.3)
	 * @param int $deadlineSeconds how long OSRM may be waited for the places the date has no roads of; 0 asks nothing
	 * @param int|null $notBefore {@see DayPlanInputReader::read()}
	 * @param int $offset {@see DayPlanInputReader::read()}
	 * @param bool $storedRowsOnly {@see DayPlanInputReader::read()}: the date never waits for its roads
	 * @return array<int, Place|null>|null by driver id: the place, null when the stop has no road time in his route
	 *     (PRD Д-8); a driver whose route has no start by the straight line is left out. Null while the roads of the
	 *     date are not counted
	 */
	public function of(
		array $stop,
		array $runStops,
		array $driverIds,
		bool $byRoads,
		int $deadlineSeconds,
		?int $notBefore,
		int $offset,
		bool $storedRowsOnly = false,
	): ?array
	{
		if ($driverIds === [])
		{
			return [];
		}

		$input = $this->read($stop, $runStops, $driverIds, $byRoads, $deadlineSeconds, $notBefore, $offset, $storedRowsOnly);
		if ($input === null)
		{
			return null;
		}

		$places = [];
		foreach ($input->drivers as $driver)
		{
			$driverId = $driver['driverId'];
			if (in_array($driverId, $driverIds, true) && ($byRoads || $driver['start'] !== null))
			{
				$places[$driverId] = $this->bestPlace->findFor($input, $driverId, $stop['id']);
			}
		}

		return $places;
	}

	/**
	 * @param StoredStop $stop
	 * @param list<StoredStop> $runStops
	 */
	public function positionForAssignment(
		array $stop,
		array $runStops,
		int $driverId,
		?int $position,
		bool $byRoads,
		?int $notBefore,
		int $offset,
	): int|false|null
	{
		$input = $this->read($stop, $runStops, [$driverId], $byRoads, 0, $notBefore, $offset, true);
		if ($input === null)
		{
			return $position;
		}
		if ($position !== null)
		{
			return $this->bestPlace->keepsReachableRouteAt($input, $driverId, $stop['id'], $position) ? $position : false;
		}

		$driver = $input->drivers[0] ?? null;
		if ($driver === null || (!$byRoads && $driver['start'] === null))
		{
			return null;
		}

		$place = $this->bestPlace->findFor($input, $driverId, $stop['id']);
		if ($place !== null)
		{
			return $place['position'];
		}

		// A stop without road time can go last if the rest of the route keeps its reachability.
		return $this->bestPlace->keepsReachableRouteAt($input, $driverId, $stop['id'], PHP_INT_MAX) ? PHP_INT_MAX : false;
	}

	/**
	 * @param StoredStop $stop
	 * @param list<StoredStop> $runStops
	 * @param list<int> $driverIds
	 */
	private function read(
		array $stop,
		array $runStops,
		array $driverIds,
		bool $byRoads,
		int $deadlineSeconds,
		?int $notBefore,
		int $offset,
		bool $storedRowsOnly,
	): ?PlanInput
	{
		$stops = array_values(array_filter(
			$runStops,
			static fn (array $runStop): bool => $runStop['id'] !== $stop['id'],
		));
		foreach ($driverIds as $driverId)
		{
			$stops[] = [
				'driverId' => $driverId,
				'sort' => PHP_INT_MAX,
				'sortSource' => StopRepository::SORT_SOURCE_ROUTE,
			] + $stop;
		}

		return $this->reader->read(
			$stop['runId'],
			$stop['deliveryDate'],
			$byRoads,
			$deadlineSeconds,
			$notBefore,
			$offset,
			$stops,
			storedRowsOnly: $storedRowsOnly,
			driverIds: $driverIds,
		)->input;
	}
}
