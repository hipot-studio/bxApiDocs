<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

use Bitrix\StaffTrack\Internal\Geo\Distance;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\BasePlan;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\PlaceKey;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\PlanInput;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RoadTravelTimes;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RouteBases;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\TravelTimes;

/**
 * The time model of the route of a driver. The day starts at the first stop of the route at the start of the day. The
 * way between two stops is a straight line in whole meters at {@see self::SPEED_KMH}, rounded up to a whole minute. A
 * driver early for a window waits for its start, then spends the time at the stop. A stop is late when the driver
 * comes after the end of its window, so a window over before the day starts is late too. A stop without coordinates
 * takes only the time at the stop: the way runs from the stop before it to the stop after it. The day fits when the
 * driver leaves the last stop no later than the end of the day.
 *
 * The way between two stops is kept by their identifiers and counted again when one of them has moved.
 *
 * Given the time of the way of a date, the route is driven as the plan of the day drives it
 * ({@see \Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanner}, design 10.3), in seconds: from the
 * start base of the day by the directed legs, with the own time at a stop, to the base of the goods of a stop right
 * before it unless a visit covers it ({@see RouteBases}) and after the last stop to the finishes, the nearest first.
 * When the first stop waits for its window, the departure moves with it. A stop without the time of the way — without
 * coordinates, far from a road, not in the matrix yet or with no way to it — takes only its time at the stop. The day
 * fits when the route comes to its last finish no later than the end of the day. Only the arrival, the lateness and
 * the way are rounded up to minutes; the growth of the way of an insertion is in seconds.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type PlanTimes from StopRepository
 * @phpstan-import-type PlanBase from PlanInput
 * @phpstan-type Simulation array{
 *     arrivals: array<int, int|null>,
 *     lateness: array<int, int>,
 *     travelMinutes: int,
 *     fits: bool,
 * }
 * @phpstan-type Insertion array{position: int, lateness: int, addedTravel: int}
 * @phpstan-type Timeline array{
 *     arrivals: list<int>,
 *     departures: list<int>,
 *     lateness: list<int>,
 *     travel: list<int>,
 *     lastLocated: list<int>,
 * }
 * @phpstan-type Drive array{
 *     time: int,
 *     last: string|null,
 *     bases: RouteBases,
 *     stopBases: array<int, PlanBase>,
 *     travel: int,
 *     firstVisits: list<array{PlanBase, int}>,
 * }
 * @phpstan-type Visit array{arrival: int|null, lateness: int}
 * @phpstan-type Drives array{
 *     states: list<Drive>,
 *     arrivals: list<?int>,
 *     lateness: list<int>,
 *     fixedCount: int,
 *     end: int,
 *     travel: int,
 *     reachedFinishes: array<int, true>,
 * }
 */
class RouteTimeline
{
	public const SPEED_KMH = 25;

	private const METERS_IN_KILOMETER = 1000;
	private const MINUTES_IN_HOUR = 60;
	private const SECONDS_IN_MINUTE = 60;

	/**
	 * @var array<int, array<int, array{points: array{float, float, float, float}, minutes: int}>> the minutes of the
	 *     way and the coordinates it was counted for, by the lower and the higher stop identifier
	 */
	private array $travelMinutes = [];
	/** @var array<int, array{float, float, string}> the key of the place of a stop and its coordinates, by stop */
	private array $keys = [];
	/** @var array<string, bool> */
	private array $farKeys = [];
	/** @var array<string, array<string, int>> the seconds of a leg by its places, -1 for no way */
	private array $legSeconds = [];

	/**
	 * @param TravelTimes|null $travel the time of the way of the date; null — the straight line of the model above
	 */
	public function __construct(private readonly ?TravelTimes $travel = null)
	{
	}

	/**
	 * Drives the route.
	 *
	 * @param list<StoredStop> $route the stops in the order of the visits
	 * @return Simulation arrivals and lateness in minutes by stop identifier, lateness is 0 for a stop in time, the
	 *     arrival is null for a stop without the time of the way; travelMinutes is the way without waiting and the
	 *     time at the stops
	 */
	public function simulate(array $route, DayParams $params): array
	{
		if ($this->travel !== null)
		{
			return $this->simulateByTravel($route, $params);
		}

		$timeline = $this->timeline($route, $params);

		$arrivals = [];
		$lateness = [];
		foreach ($route as $index => $stop)
		{
			$arrivals[$stop['id']] = $timeline['arrivals'][$index];
			$lateness[$stop['id']] = $timeline['lateness'][$index];
		}

		$end = $timeline['departures'] === [] ? null : $timeline['departures'][array_key_last($timeline['departures'])];

		return [
			'arrivals' => $arrivals,
			'lateness' => $lateness,
			'travelMinutes' => array_sum($timeline['travel']),
			'fits' => $end === null || $end <= $params->dayTo,
		];
	}

	/**
	 * Returns the places the stop may take in the route: reachable stops and finishes stay reachable, the day still
	 * fits, every stop of the route in time stays in time, and a stop already late gets no more late.
	 *
	 * @param list<StoredStop> $route the stops in the order of the visits
	 * @param StoredStop $stop
	 * @param int $fromPosition the first place the stop may take, the places before it are kept
	 * @param bool $shiftOverflow becomes true if a permitted insertion was rejected at the end of the shift
	 * @return list<Insertion> by position, the place before the stop of the route at the position; lateness is the one
	 *     of the stop at the place, addedTravel is how much the way of the route grows, in minutes; by the time of the
	 *     way of the date, in seconds
	 */
	public function insertions(
		array $route,
		array $stop,
		int $fromPosition,
		DayParams $params,
		?int $lastPosition = null,
		bool &$shiftOverflow = false,
	): array
	{
		$lastPosition = min($lastPosition ?? count($route), count($route));
		if ($this->travel !== null)
		{
			return $this->insertionsByTravel($route, $stop, $fromPosition, $params, $lastPosition, $shiftOverflow);
		}

		$timeline = $this->timeline($route, $params);

		$insertions = [];
		for ($position = max(0, $fromPosition); $position <= $lastPosition; $position++)
		{
			$insertion = $this->insertAt($route, $timeline, $stop, $position, $params, $shiftOverflow);
			if ($insertion !== null)
			{
				$insertions[] = $insertion;
			}
		}

		return $insertions;
	}

	/**
	 * Whether the stop has no time of the way by roads (PRD Д-8): its place is in the matrix of the date and lies far
	 * from a road or has no way to it.
	 *
	 * @param StoredStop $stop
	 */
	public function isFarFromRoad(array $stop): bool
	{
		if (!$this->travel instanceof RoadTravelTimes)
		{
			return false;
		}

		$key = $this->keyOf($stop);

		return $key !== null && $this->isFarKey($key);
	}

	/**
	 * @param list<StoredStop> $route
	 * @return Simulation
	 */
	private function simulateByTravel(array $route, DayParams $params): array
	{
		$drives = $this->drives($route, $params, rememberStates: false);
		$arrivals = [];
		$lateness = [];
		foreach ($route as $index => $stop)
		{
			$arrival = $drives['arrivals'][$index];
			$arrivals[$stop['id']] = $arrival === null ? null : $this->minutesUp($arrival);
			$lateness[$stop['id']] = $this->minutesUp($drives['lateness'][$index]);
		}

		$dayTo = $params->dayTo * self::SECONDS_IN_MINUTE;
		if ($params->fixed !== null && $drives['fixedCount'] === count($route))
		{
			$dayTo = $params->fixed['dayTo'] ?? $dayTo;
		}

		return [
			'arrivals' => $arrivals,
			'lateness' => $lateness,
			'travelMinutes' => $this->minutesUp($drives['travel']),
			'fits' => $route === [] || $drives['end'] <= $dayTo,
		];
	}

	/**
	 * @param list<StoredStop> $route
	 * @param StoredStop $stop
	 * @return list<Insertion>
	 */
	private function insertionsByTravel(
		array $route,
		array $stop,
		int $fromPosition,
		DayParams $params,
		int $lastPosition,
		bool &$shiftOverflow,
	): array
	{
		$drives = $this->drives($route, $params);

		$insertions = [];
		for ($position = max($drives['fixedCount'], $fromPosition); $position <= $lastPosition; $position++)
		{
			$insertion = $this->insertByTravel($route, $drives, $stop, $position, $params, $shiftOverflow);
			if ($insertion !== null)
			{
				$insertions[] = $insertion;
			}
		}

		return $insertions;
	}

	/**
	 * Drives the route with the stop at the position from the stop before it, as long as the state of the drive
	 * differs from the route without it: the time, the last place, the visits and the bases needed for the finishes.
	 *
	 * @param list<StoredStop> $route
	 * @param Drives $drives of the route
	 * @param StoredStop $stop
	 * @return Insertion|null {@see self::insertAt()}
	 */
	private function insertByTravel(
		array $route,
		array $drives,
		array $stop,
		int $position,
		DayParams $params,
		bool &$shiftOverflow,
	): ?array
	{
		$drive = $position > 0 ? $drives['states'][$position - 1] : $this->firstDrive($params);
		$drive['bases'] = clone $drive['bases'];
		$inserted = $this->drive($drive, $stop, $position === 0, $params);
		if ($inserted['arrival'] === null && $this->keyOf($stop) !== null)
		{
			return null;
		}

		$end = null;
		$travel = 0;
		$count = count($route);
		for ($index = $position; $index < $count; $index++)
		{
			$visit = $this->drive($drive, $route[$index], false, $params);
			if (
				$visit['lateness'] > $drives['lateness'][$index]
				|| ($visit['arrival'] === null && $drives['arrivals'][$index] !== null)
			)
			{
				return null;
			}

			$state = $drives['states'][$index];
			if (
				$drive['time'] === $state['time']
				&& $drive['last'] === $state['last']
				&& $drive['bases'] == $state['bases']
				&& ($params->finishes !== null || $drive['stopBases'] == $state['stopBases'])
			)
			{
				$end = $drives['end'];
				$travel = $drive['travel'] + $drives['travel'] - $state['travel'];

				break;
			}
		}

		if ($end === null)
		{
			[$end, $finishTravel, $reachedFinishes] = $this->finish($drive, $params);
			if (array_diff_key($drives['reachedFinishes'], $reachedFinishes) !== [])
			{
				return null;
			}

			$travel = $drive['travel'] + $finishTravel;
		}

		if ($end > $params->dayTo * self::SECONDS_IN_MINUTE)
		{
			$shiftOverflow = true;

			return null;
		}

		return [
			'position' => $position,
			'lateness' => $this->minutesUp($inserted['lateness']),
			'addedTravel' => $travel - $drives['travel'],
		];
	}

	/**
	 * @param list<StoredStop> $route
	 * @return Drives by the index in the route: the state of the drive after the stop and its lateness in seconds;
	 *     the end of the route, its whole way and the finishes it can reach
	 */
	private function drives(array $route, DayParams $params, bool $rememberStates = true): array
	{
		$fixed = $params->fixed;
		$fixedTimes = $this->fixedPrefix($route, $params);
		$fixedCount = count($fixedTimes);
		$fixedStart = $fixedCount > 0 ? ($fixed['start'] ?? $params->dayFrom * self::SECONDS_IN_MINUTE) : null;
		$drive = $this->firstDrive($params, $fixedStart);
		$gates = [];
		if ($fixed !== null && $fixedCount > 0 && $params->start !== null)
		{
			foreach ($fixed['bases'] as $row)
			{
				if ($row['kind'] === BasePlan::KIND_GATE && $row['beforeStopId'] !== null && $row['at'] !== null)
				{
					$gates[$row['beforeStopId']][] = [$row['base'], $row['at']];
				}
			}
		}

		$notBefore = $params->notBeforeRounded();
		$states = [];
		$arrivals = [];
		$lateness = [];
		foreach ($route as $index => $stop)
		{
			if ($index < $fixedCount)
			{
				$visit = $this->driveFixed($drive, $stop, $index, $fixedTimes[$index], $gates[$stop['id']] ?? [], $params);
				if ($index + 1 === $fixedCount)
				{
					if (
						$fixed !== null
						&& $fixed['start'] === null
						&& count(array_filter($route, static fn (array $item): bool => $item['issueId'] !== null)) === $fixedCount
					)
					{
						$drive['time'] = max($drive['time'], $fixed['end']);
					}
					if ($notBefore !== null)
					{
						$drive['time'] = max($drive['time'], $notBefore * self::SECONDS_IN_MINUTE);
					}
				}
			}
			else
			{
				$visit = $this->drive($drive, $stop, $index === 0, $params);
			}

			$arrivals[] = $visit['arrival'];
			$lateness[] = $visit['lateness'];
			if ($rememberStates)
			{
				$states[] = ['bases' => clone $drive['bases']] + $drive;
			}
		}

		if ($fixed !== null && $fixedCount === count($route))
		{
			$end = $fixed['end'];
			$travel = $fixed['travelSeconds'];
			$reachedFinishes = [];
			foreach ($fixed['bases'] as $row)
			{
				if ($row['kind'] === BasePlan::KIND_FINISH && $row['at'] !== null)
				{
					$reachedFinishes[$row['base']['id']] = true;
				}
			}
		}
		else
		{
			[$end, $finishTravel, $reachedFinishes] = $this->finish($drive, $params);
			$travel = $drive['travel'] + $finishTravel;
		}

		return [
			'states' => $states,
			'arrivals' => $arrivals,
			'lateness' => $lateness,
			'fixedCount' => $fixedCount,
			'end' => $end,
			'travel' => $travel,
			// With no stops, there is no route whose finishes an insertion must preserve.
			'reachedFinishes' => $route === [] ? [] : $reachedFinishes,
		];
	}

	/**
	 * The prefix is fixed by the issued positions. A stop may have been issued without any stored time.
	 *
	 * @param list<StoredStop> $route
	 * @return list<PlanTimes|null>
	 */
	private function fixedPrefix(array $route, DayParams $params): array
	{
		$prefix = [];
		foreach ($params->fixed === null ? [] : $route as $index => $stop)
		{
			if (
				$stop['issueId'] === null
				|| ($stop['issuedNumber'] ?? null) !== $index + 1
			)
			{
				break;
			}

			$prefix[] = $params->planTimes[$stop['id']] ?? null;
		}

		return $prefix;
	}

	/**
	 * @param Drive $drive
	 * @param StoredStop $stop
	 * @param PlanTimes|null $times
	 * @param list<array{PlanBase, int}> $gates
	 * @return Visit
	 */
	private function driveFixed(
		array &$drive,
		array $stop,
		int $index,
		?array $times,
		array $gates,
		DayParams $params,
	): array
	{
		foreach ($gates as [$base, $at])
		{
			$drive['travel'] += max(0, $at - $drive['time']);
			$drive['time'] = $at;
			$drive['last'] = $base['key'];
			$drive['bases']->visit($base, $at);
		}

		$arrival = $times['arrival'] ?? null;
		if ($arrival !== null)
		{
			if ($params->start !== null || $index > 0)
			{
				$drive['travel'] += max(0, $arrival - $drive['time']);
			}
			$drive['last'] = $this->keyOf($stop) ?? $drive['last'];
		}

		$serviceMinutes = $stop['serviceMinutes'] ?? $params->serviceMinutes;
		$drive['time'] = $times['departure'] ?? ($drive['time'] + $serviceMinutes * self::SECONDS_IN_MINUTE);
		$windowTo = $stop['windowTo'] === null ? null : $stop['windowTo'] * self::SECONDS_IN_MINUTE;
		$lateness = $arrival === null || $windowTo === null ? 0 : max(0, $arrival - $windowTo);

		return ['arrival' => $arrival, 'lateness' => $lateness];
	}

	/**
	 * @return Drive at the start base at the start of the day
	 */
	private function firstDrive(DayParams $params, ?int $fixedStart = null): array
	{
		$start = $params->start;
		$time = $fixedStart ?? $params->start() * self::SECONDS_IN_MINUTE;

		return [
			'time' => $time,
			'last' => $start !== null && $this->travel?->has($start['key']) ? $start['key'] : null,
			'bases' => new RouteBases($start, $time),
			'stopBases' => [],
			'travel' => 0,
			'firstVisits' => $start === null ? [] : [[$start, $time]],
		];
	}

	/**
	 * Drives to the stop from the place before it, through the base of its goods when no visit covers it.
	 *
	 * @param Drive $drive
	 * @param StoredStop $stop
	 * @return Visit in seconds from midnight
	 */
	private function drive(array &$drive, array $stop, bool $isFirst, DayParams $params): array
	{
		$service = ($stop['serviceMinutes'] ?? $params->serviceMinutes) * self::SECONDS_IN_MINUTE;
		$route = $drive['bases'];
		$options = $params->stopBases($stop['id']);
		$base = $route->baseFor($options);
		if ($base !== null)
		{
			$drive['stopBases'][$base['id']] ??= $base;
		}

		$gate = $route->gateFor($options, $this->thresholdOf($stop, $params));
		if ($gate !== null)
		{
			$seconds = $drive['last'] === null ? null : $this->legSeconds($drive['last'], $gate['key']);
			if ($this->travel?->has($gate['key']) !== true || ($drive['last'] !== null && $seconds === null))
			{
				$drive['time'] += $service;

				return ['arrival' => null, 'lateness' => 0];
			}

			$drive['time'] += $seconds ?? 0;
			$drive['travel'] += $seconds ?? 0;
			$drive['last'] = $gate['key'];
			if ($isFirst)
			{
				$drive['firstVisits'][] = [$gate, $drive['time']];
			}
			$route->visit($gate, $drive['time']);
		}

		$key = $this->keyOf($stop);
		$seconds = null;
		$isTimed = $key !== null && !$this->isFarKey($key) && $this->travel?->has($key);
		if ($isTimed && $drive['last'] !== null)
		{
			$seconds = $this->legSeconds($drive['last'], (string)$key);
			// Both places are known, the source has no way between them
			$isTimed = $seconds !== null;
		}

		if (!$isTimed)
		{
			$drive['time'] += $service;

			return ['arrival' => null, 'lateness' => 0];
		}

		$arrival = $drive['time'] + (int)$seconds;
		$drive['travel'] += (int)$seconds;
		$windowFrom = $stop['windowFrom'] === null ? $arrival : $stop['windowFrom'] * self::SECONDS_IN_MINUTE;
		$windowTo = $stop['windowTo'] === null ? null : $stop['windowTo'] * self::SECONDS_IN_MINUTE;
		$workStart = max($arrival, $windowFrom);
		$drive['time'] = $workStart + $service;
		$drive['last'] = $key;
		$lateness = $windowTo !== null && $arrival > $windowTo ? $arrival - $windowTo : 0;

		if ($isFirst && $workStart > $arrival)
		{
			// The first stop waits for its window: the departure and the bases before it move with it (PRD Р29)
			foreach ($drive['firstVisits'] as [$visited, $at])
			{
				$route->visit($visited, $at + $workStart - $arrival);
			}
			$arrival = $workStart;
		}

		return ['arrival' => $arrival, 'lateness' => $lateness];
	}

	/**
	 * The finishes after the last stop, the nearest by the time of the way first, at a tie the smaller id; a base with
	 * no way to it is left out.
	 *
	 * @param Drive $drive after the last stop
	 * @return array{int, int, array<int, true>} the arrival at the last finish, the way to the finishes in seconds,
	 *     and the reached finishes by base ID
	 */
	private function finish(array $drive, DayParams $params): array
	{
		$finishes = $params->finishes ?? $drive['bases']->finishSet(array_values($drive['stopBases']));
		$time = $drive['time'];
		$travel = 0;
		$from = $drive['last'];
		$reached = [];
		while ($from !== null && $finishes !== [])
		{
			$nearest = null;
			foreach ($finishes as $index => $base)
			{
				$seconds = $this->legSeconds($from, $base['key']);
				if ($seconds !== null && ($nearest === null || [$seconds, $base['id']] < $nearest['order']))
				{
					$nearest = ['index' => $index, 'seconds' => $seconds, 'order' => [$seconds, $base['id']]];
				}
			}

			if ($nearest === null)
			{
				break;
			}

			$time += $nearest['seconds'];
			$travel += $nearest['seconds'];
			$base = $finishes[$nearest['index']];
			$from = $base['key'];
			$reached[$base['id']] = true;
			unset($finishes[$nearest['index']]);
		}

		return [$time, $travel, $reached];
	}

	/**
	 * @param StoredStop $stop
	 * @return int|null the visit of a base covers the stop from this time: the issue of an issued stop, now for the
	 *     rest, in seconds; null — any visit
	 */
	private function thresholdOf(array $stop, DayParams $params): ?int
	{
		if ($stop['issueId'] !== null)
		{
			return $params->issuedAt[$stop['id']] ?? null;
		}

		return $params->notBefore === null ? null : $params->notBefore * self::SECONDS_IN_MINUTE;
	}

	/**
	 * @param StoredStop $stop
	 * @return string|null null for a stop without coordinates
	 */
	private function keyOf(array $stop): ?string
	{
		$latitude = $stop['latitude'];
		$longitude = $stop['longitude'];
		if ($latitude === null || $longitude === null)
		{
			return null;
		}

		$known = $this->keys[$stop['id']] ?? null;
		if ($known !== null && $known[0] === $latitude && $known[1] === $longitude)
		{
			return $known[2];
		}

		$key = PlaceKey::of($latitude, $longitude);
		$this->keys[$stop['id']] = [$latitude, $longitude, $key];

		return $key;
	}

	private function isFarKey(string $key): bool
	{
		return $this->travel instanceof RoadTravelTimes
			&& ($this->farKeys[$key] ??= $this->travel->isFarFromRoad($key))
		;
	}

	/**
	 * @return int|null null when the source has no time for the way
	 */
	private function legSeconds(string $from, string $to): ?int
	{
		$seconds = $this->legSeconds[$from][$to] ??= $this->travel?->leg($from, $to)->seconds ?? -1;

		return $seconds < 0 ? null : $seconds;
	}

	private function minutesUp(int $seconds): int
	{
		return intdiv($seconds + self::SECONDS_IN_MINUTE - 1, self::SECONDS_IN_MINUTE);
	}

	/**
	 * Drives the route with the stop at the position from the stop before it, as long as the times differ from the
	 * route without it.
	 *
	 * @param list<StoredStop> $route
	 * @param Timeline $timeline of the route
	 * @param StoredStop $stop
	 * @param int<0, max> $position
	 * @return Insertion|null null when the day does not fit, a stop in time gets late or a stop already late gets
	 *     more late
	 */
	private function insertAt(
		array $route,
		array $timeline,
		array $stop,
		int $position,
		DayParams $params,
		bool &$shiftOverflow,
	): ?array
	{
		$lastLocated = $position === 0 ? -1 : $timeline['lastLocated'][$position - 1];
		$time = $position === 0 ? $params->start() : $timeline['departures'][$position - 1];
		$addedTravel = $lastLocated < 0 ? 0 : $this->travelMinutes($route[$lastLocated], $stop);

		$arrival = $time + $addedTravel;
		$lateness = $this->latenessAt($stop, $arrival);
		$time = $this->departureAt($stop, $arrival, $params);

		$isWayChanged = $this->isLocated($stop);
		$count = count($route);
		for ($index = $position; $index < $count; $index++)
		{
			$next = $route[$index];
			$travel = $timeline['travel'][$index];
			if ($isWayChanged && $this->isLocated($next))
			{
				$travel = $this->travelMinutes($stop, $next);
				$addedTravel += $travel - $timeline['travel'][$index];
				$isWayChanged = false;
			}

			$arrival = $time + $travel;
			if ($this->latenessAt($next, $arrival) > $timeline['lateness'][$index])
			{
				return null;
			}

			$time = $this->departureAt($next, $arrival, $params);
			if (!$isWayChanged && $time === $timeline['departures'][$index])
			{
				$time = $timeline['departures'][$count - 1];

				break;
			}
		}

		if ($time > $params->dayTo)
		{
			$shiftOverflow = true;

			return null;
		}

		return ['position' => $position, 'lateness' => $lateness, 'addedTravel' => $addedTravel];
	}

	/**
	 * @param list<StoredStop> $route
	 * @return Timeline by the index in the route; travel is the way to the stop, lastLocated is the index of the last
	 *     stop with coordinates up to the stop, -1 for none
	 */
	private function timeline(array $route, DayParams $params): array
	{
		$timeline = ['arrivals' => [], 'departures' => [], 'lateness' => [], 'travel' => [], 'lastLocated' => []];
		$time = $params->start();
		$lastLocated = -1;
		foreach ($route as $index => $stop)
		{
			$travel = 0;
			if ($this->isLocated($stop))
			{
				$travel = $lastLocated < 0 ? 0 : $this->travelMinutes($route[$lastLocated], $stop);
				$lastLocated = $index;
			}

			$arrival = $time + $travel;
			$time = $this->departureAt($stop, $arrival, $params);

			$timeline['arrivals'][] = $arrival;
			$timeline['departures'][] = $time;
			$timeline['lateness'][] = $this->latenessAt($stop, $arrival);
			$timeline['travel'][] = $travel;
			$timeline['lastLocated'][] = $lastLocated;
		}

		return $timeline;
	}

	/**
	 * @param StoredStop $stop
	 */
	private function latenessAt(array $stop, int $arrival): int
	{
		return $stop['windowTo'] !== null && $arrival > $stop['windowTo'] ? $arrival - $stop['windowTo'] : 0;
	}

	/**
	 * @param StoredStop $stop
	 */
	private function departureAt(array $stop, int $arrival, DayParams $params): int
	{
		return max($arrival, $stop['windowFrom'] ?? $arrival) + $params->serviceMinutes;
	}

	/**
	 * @param StoredStop $stop
	 */
	private function isLocated(array $stop): bool
	{
		return $stop['latitude'] !== null && $stop['longitude'] !== null;
	}

	/**
	 * @param StoredStop $from
	 * @param StoredStop $to
	 * @return int 0 when a stop has no coordinates
	 */
	private function travelMinutes(array $from, array $to): int
	{
		if (
			$from['latitude'] === null
			|| $from['longitude'] === null
			|| $to['latitude'] === null
			|| $to['longitude'] === null
		)
		{
			return 0;
		}

		if ($from['id'] > $to['id'])
		{
			[$from, $to] = [$to, $from];
		}

		$points = [$from['latitude'], $from['longitude'], $to['latitude'], $to['longitude']];
		$known = $this->travelMinutes[$from['id']][$to['id']] ?? null;
		if ($known !== null && $known['points'] === $points)
		{
			return $known['minutes'];
		}

		$meters = (int)round(Distance::inMeters(...$points));
		$metersInHour = self::SPEED_KMH * self::METERS_IN_KILOMETER;
		$minutes = intdiv($meters * self::MINUTES_IN_HOUR + $metersInHour - 1, $metersInHour);
		$this->travelMinutes[$from['id']][$to['id']] = ['points' => $points, 'minutes' => $minutes];

		return $minutes;
	}
}
