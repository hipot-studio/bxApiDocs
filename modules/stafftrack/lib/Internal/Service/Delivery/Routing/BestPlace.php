<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * The place of a new stop in the route of a driver (PRD Д-10, Р24, Р35): what the choice of the driver does to his
 * route. The place is looked for after the issued stops at the start of the route, the order of the other stops does
 * not change. Each place is counted by {@see DayPlanner} with the bases on the way (design 10.3): the base of the
 * stop comes before it unless a visit covers it, the finishes after the last stop. An insertion must keep the
 * arrival times calculable for the stops and finishes that were reachable before it.
 *
 * Of the places, by the steps of Д-10:
 * 1. clean: the stop is in time, the stops that were in time stay so, the late ones are not later, the route ends in
 *    the working day — the one that adds the least way;
 * 2. only the stop is late — the least late, then the least way;
 * 3. the least harm to the route: the stops late or after the end of the day, the time after the end of the day,
 *    the sum of the lateness, the end of the route, the way.
 *
 * The issued stops are not counted as harmed: their times are the ones of the issue.
 *
 * @phpstan-import-type PlanStop from PlanInput
 * @phpstan-import-type PlanDriver from PlanInput
 * @phpstan-type Place array{
 *     position: int,
 *     arrival: ?int,
 *     addedTravelSeconds: int,
 *     state: 'on_time'|'late'|'after_day_end'|'harms_others',
 *     lateMinutes: int,
 *     othersLate: int,
 *     dayTo: ?int,
 * }
 * @phpstan-type Counted array{
 *     place: Place,
 *     fits: bool,
 *     lateSeconds: int,
 *     harm: array{int, int, int, int, int},
 * }
 */
final class BestPlace
{
	/** The stop is in time and nothing else gets worse. */
	public const STATE_ON_TIME = 'on_time';
	/** Only the stop is late. */
	public const STATE_LATE = 'late';
	/** The route ends after the end of the working day. */
	public const STATE_AFTER_DAY_END = 'after_day_end';
	/** Other stops of the route start being late or get later. */
	public const STATE_HARMS_OTHERS = 'harms_others';

	public function __construct(private readonly DayPlanner $planner = new DayPlanner())
	{
	}

	/**
	 * @param DriverPlan $plan the route of the driver without the stop
	 * @param PlanInput $input the input of that plan: the route of the driver without the stop
	 * @param PlanStop $stop the stop with the bases it has at this driver ({@see DayBaseFacts::stopBases()}); it is
	 *     placed as not issued
	 * @return Place|null null when there is no reachable insertion that preserves the reachability of the existing
	 *     stops and finishes, or the input has no route of the driver. `position` — the stops of the driver before it,
	 *     `arrival` and `lateMinutes` — of the stop,
	 *     `addedTravelSeconds` — the way of the route with the reserve after the stop is added minus before it,
	 *     `othersLate` — the stops that start being late, get later or start ending after the end of the day;
	 *     `state` — the worst of what happens, in this order: the route ends after the end of the day, the other
	 *     stops are harmed, the stop is late, all is in time
	 */
	public function find(DriverPlan $plan, PlanInput $input, int $driverId, array $stop): ?array
	{
		$driver = $this->driverOf($input, $driverId);
		if ($driver === null)
		{
			return null;
		}

		$input = $input->forDriver($driver);
		$stop = array_merge(
			$stop,
			['issued' => false, 'issuedAt' => null, 'fixedArrival' => null, 'fixedDeparture' => null],
		);
		$before = [];
		foreach ($plan->stops as $row)
		{
			$before[$row->id] = $row;
		}

		$issued = [];
		foreach ($driver['stops'] as $planStop)
		{
			$issued[$planStop['id']] = $planStop['issued'];
		}

		$counted = [];
		for ($position = $this->freeFrom($driver['stops']); $position <= count($driver['stops']); $position++)
		{
			$route = $driver;
			array_splice($route['stops'], $position, 0, [$stop]);
			$after = $this->planner->plan($input->forDriver($route))[$driverId];
			$place = $this->count($plan, $before, $issued, $after, $stop['id'], $position, $input->dayTo);
			if ($place !== null)
			{
				$counted[] = $place;
			}
		}

		return $this->best($counted);
	}

	/**
	 * {@see self::find()} for a stop the input already puts into the route of the driver, wherever it stands there:
	 * the rest of his route is the route the stop is placed into.
	 *
	 * @return Place|null null as {@see self::find()} gives it, and when the route of the driver has no such stop
	 */
	public function findFor(PlanInput $input, int $driverId, int $stopId): ?array
	{
		$parts = $this->splitRoute($input, $driverId, $stopId);
		if ($parts === null)
		{
			return null;
		}

		[$route, $stop] = $parts;
		$without = $input->forDriver($route);

		return $this->find($this->planner->plan($without)[$driverId], $without, $driverId, $stop);
	}

	public function keepsReachableRouteAt(PlanInput $input, int $driverId, int $stopId, int $position): bool
	{
		$parts = $this->splitRoute($input, $driverId, $stopId);
		if ($parts === null)
		{
			return true;
		}

		[$route, $stop] = $parts;
		$before = $this->planner->plan($input->forDriver($route))[$driverId];
		$position = max($this->freeFrom($route['stops']), min($position, count($route['stops'])));
		array_splice($route['stops'], $position, 0, [$stop]);
		$after = $this->planner->plan($input->forDriver($route))[$driverId];
		$arrivals = array_column($before->stops, 'arrival', 'id');
		foreach ($after->stops as $row)
		{
			if ($row->arrival === null && ($arrivals[$row->id] ?? null) !== null)
			{
				return false;
			}
		}

		return $after->keepsReachableFinishesOf($before);
	}

	/** @return array{PlanDriver, PlanStop}|null */
	private function splitRoute(PlanInput $input, int $driverId, int $stopId): ?array
	{
		$route = $this->driverOf($input, $driverId);
		$stop = null;
		$rest = [];
		foreach ($route['stops'] ?? [] as $planStop)
		{
			if ($planStop['id'] === $stopId)
			{
				$stop = $planStop;
			}
			else
			{
				$rest[] = $planStop;
			}
		}

		if ($route === null || $stop === null)
		{
			return null;
		}

		$route['stops'] = $rest;

		return [$route, $stop];
	}

	/**
	 * @return PlanDriver|null
	 */
	private function driverOf(PlanInput $input, int $driverId): ?array
	{
		foreach ($input->drivers as $driver)
		{
			if ($driver['driverId'] === $driverId)
			{
				return $driver;
			}
		}

		return null;
	}

	/**
	 * The issued stops at the start of the route: their order and their times stay (PRD Д-11, Р40).
	 *
	 * @param list<PlanStop> $stops
	 */
	private function freeFrom(array $stops): int
	{
		$count = 0;
		while ($count < count($stops) && $stops[$count]['issued'])
		{
			$count++;
		}

		return $count;
	}

	/**
	 * @param array<int, StopPlan> $before the stops of the route without the stop by id
	 * @param array<int, bool> $issued whether a stop of the route is issued, by id
	 * @return Counted|null null when the inserted stop has no road time or a reachable stop loses its arrival.
	 *     `harm`: the stops late or after the end of the day, the time after the end of the day,
	 *     the sum of the lateness, the end, the way
	 */
	private function count(
		DriverPlan $plan,
		array $before,
		array $issued,
		DriverPlan $after,
		int $stopId,
		int $position,
		int $dayTo,
	): ?array
	{
		$own = null;
		$worse = 0;
		$problems = 0;
		$lateness = 0;
		foreach ($after->stops as $row)
		{
			if ($row->id === $stopId)
			{
				$own = $row;
			}
			elseif ($row->arrival === null && ($before[$row->id]->arrival ?? null) !== null)
			{
				return null;
			}
			elseif ($issued[$row->id] ?? false)
			{
				continue;
			}
			elseif ($this->isWorse($row, $before[$row->id] ?? null))
			{
				$worse++;
			}

			$problems += $row->lateSeconds > 0 || $row->afterDayEnd ? 1 : 0;
			$lateness += $row->lateSeconds;
		}

		if ($own === null || $own->state !== StopPlan::STATE_OK || !$after->keepsReachableFinishesOf($plan))
		{
			return null;
		}

		if (!$after->fits)
		{
			$state = self::STATE_AFTER_DAY_END;
		}
		elseif ($worse > 0)
		{
			$state = self::STATE_HARMS_OTHERS;
		}
		else
		{
			$state = $own->lateSeconds > 0 ? self::STATE_LATE : self::STATE_ON_TIME;
		}

		$added = $after->travelSeconds - $plan->travelSeconds;
		$end = (int)$after->end;

		return [
			'place' => [
				'position' => $position,
				'arrival' => $own->arrival,
				'addedTravelSeconds' => $added,
				'state' => $state,
				'lateMinutes' => $own->lateMinutes,
				'othersLate' => $worse,
				'dayTo' => intdiv($dayTo, 60),
			],
			'fits' => $after->fits,
			'lateSeconds' => $own->lateSeconds,
			'harm' => [$problems, max(0, $end - $dayTo), $lateness, $end, $after->travelSeconds],
		];
	}

	private function isWorse(StopPlan $row, ?StopPlan $was): bool
	{
		if ($was === null)
		{
			return false;
		}

		return $row->lateSeconds > $was->lateSeconds || ($row->afterDayEnd && !$was->afterDayEnd);
	}

	/**
	 * @param list<Counted> $counted
	 * @return Place|null
	 */
	private function best(array $counted): ?array
	{
		$clean = [];
		$selfLate = [];
		$harmed = [];
		foreach ($counted as $item)
		{
			$place = $item['place'];
			$isKept = $item['fits'] && $place['othersLate'] === 0;
			if ($isKept && $item['lateSeconds'] === 0)
			{
				$clean[] = [[$place['addedTravelSeconds'], $place['position']], $place];
			}
			elseif ($isKept)
			{
				$selfLate[] = [[$item['lateSeconds'], $place['addedTravelSeconds'], $place['position']], $place];
			}

			$harmed[] = [[...$item['harm'], $place['position']], $place];
		}

		foreach ([$clean, $selfLate, $harmed] as $step)
		{
			if ($step !== [])
			{
				usort($step, static fn (array $one, array $other): int => $one[0] <=> $other[0]);

				return $step[0][1];
			}
		}

		return null;
	}
}
