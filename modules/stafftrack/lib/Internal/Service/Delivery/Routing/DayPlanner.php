<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * The plan of the day of the drivers by the time of the way (PRD Д-1…Д-14, Р29, Р40) with the bases (design 10.3):
 * one model of time for the panel, «Список», the choice of a driver, the sheet and the problems of a date. It counts
 * in seconds; only the page rounds.
 *
 * A route leaves its start base at the start of the day, today not earlier than now rounded up to five minutes;
 * without a base it starts at the first stop at that time and comes to no base (AC-014, AC-041). A driver early for a
 * window waits for its start: the window bounds the start of the work, not its end. When the first stop waits for its
 * window, the departure moves so as to come at the start of the window, the bases before the stop with it, and the
 * waiting at the next stops stays. A stop without road time takes only its time at the stop: the way runs from the
 * place with road time before it to the one after it.
 *
 * A stop takes its goods at the base of its zone ({@see RouteBases}): the route comes to that base right before the
 * stop unless a visit covers it, and goes back to it when the goods were not there yet at the last visit (AC-016a).
 * The route takes no time at a base. After the last stop it comes to its finish bases, the nearest first.
 *
 * An issued route keeps what was fixed at the issue (Д-11): the times of the issued stops in their original positions
 * up to the first change of order (Р40) and the bases before them, the departure and the way of that part,
 * its start and its finishes; the whole route issued — its end, way and km too. The rest of the route goes from the
 * fixed departure of the last of them, today not earlier than now.
 *
 * @phpstan-import-type ReusablePlan from RoutePlanCache
 * @phpstan-import-type PlanBase from PlanInput
 * @phpstan-import-type PlanBaseRow from PlanInput
 * @phpstan-import-type PlanFixed from PlanInput
 * @phpstan-import-type PlanDriver from PlanInput
 * @phpstan-import-type PlanStop from PlanInput
 * @phpstan-type Row array{
 *     id: int,
 *     arrival: ?int,
 *     wait: int,
 *     departure: ?int,
 *     resumeAfter?: array{key: ?string, time: int},
 *     lateness: int,
 *     afterDay: bool,
 *     state: string,
 *     issued: bool,
 *     fixed: bool,
 *     baseId: ?int,
 * }
 */
final class DayPlanner
{
	private const STEP_SECONDS = 300;
	private const STEP_MINUTES = 5;

	/**
	 * @return array<int, DriverPlan> by driver id
	 */
	public function plan(PlanInput $input): array
	{
		$plans = [];
		foreach ($input->drivers as $driver)
		{
			$plans[$driver['driverId']] = $this->driverPlan($input->forDriver($driver), $driver);
		}

		return $plans;
	}

	/**
	 * @param PlanDriver $driver
	 * @return ReusablePlan
	 */
	public function reusablePlan(PlanInput $input, array $driver): array
	{
		$input = $input->forDriver($driver);
		$rounded = $input->notBefore === null ? null : $this->ceilToStep($input->notBefore);
		$clock = new GeometryPlanClock($rounded === null ? null : max(0, $rounded - self::STEP_SECONDS + 1), $rounded);
		$plan = $this->driverPlan($input, $driver, $clock);

		return [
			'plan' => $plan,
			'from' => $clock->from,
			'to' => $clock->to,
		];
	}

	/**
	 * @param PlanDriver $driver
	 */
	private function driverPlan(
		PlanInput $input,
		array $driver,
		?GeometryPlanClock $geometryClock = null,
	): DriverPlan
	{
		$stops = $driver['stops'];
		if ($stops === [])
		{
			return new DriverPlan(null, null, null, 0, true, 0, false, [], []);
		}

		$travel = $input->travel;
		$fixed = $driver['fixed'];
		$notBefore = $input->notBefore === null ? null : $this->ceilToStep($input->notBefore);
		$dayStart = $notBefore === null ? $input->dayFrom : max($input->dayFrom, $notBefore);
		$fixedCount = $fixed === null ? 0 : $this->fixedCount($stops);
		$start = $fixed === null
			? $driver['start']
			: ($this->snapshotRows($fixed, BasePlan::KIND_START)[0]['base'] ?? null)
		;
		$departure = $fixedCount > 0 ? ($fixed['start'] ?? $input->dayFrom) : $dayStart;
		$route = new RouteBases($start, $departure);
		$baseRows = $start === null ? [] : [$this->baseRow(BasePlan::KIND_START, $start, null, $departure)];

		$incomplete = $start !== null && !$travel->has($start['key']);
		// The chosen start is the origin even while its matrix row is missing.
		$last = $start['key'] ?? null;
		// The issued part counts its way by its fixed times, from the start or, without one, from the first stop
		$previousDeparture = $start === null ? null : $departure;
		$frozenSeconds = 0;
		$frozenLegs = [];
		$legs = [];
		$rows = [];
		$stopBases = [];
		$time = $departure;
		foreach ($stops as $index => $stop)
		{
			$state = $this->stateOf($travel, $stop);
			$key = $stop['key'];

			if ($fixed !== null && $index < $fixedCount)
			{
				foreach ($start === null ? [] : $this->snapshotRows($fixed, BasePlan::KIND_GATE, $stop['id']) as $gate)
				{
					$baseRows[] = $gate;
					if ($gate['at'] === null)
					{
						continue;
					}

					$route->visit($gate['base'], $gate['at']);
					$frozenSeconds += max(0, $gate['at'] - ($previousDeparture ?? $gate['at']));
					$time = $gate['at'];
					$previousDeparture = $gate['at'];
					$leg = $last === null ? null : $travel->leg($last, $gate['base']['key']);
					if ($leg !== null)
					{
						$frozenLegs[] = $leg;
					}
					$last = $gate['base']['key'];
				}

				$base = $route->baseFor($stop['bases']);
				$row = $this->fixedRow($stop, $state, $fixed['dayTo'] ?? $input->dayTo, $base);
				if ($row['arrival'] !== null)
				{
					$frozenSeconds += max(0, $row['arrival'] - ($previousDeparture ?? $row['arrival']));
					if ($key !== null)
					{
						$leg = $last === null ? null : $travel->leg($last, $key);
						if ($leg !== null)
						{
							$frozenLegs[] = $leg;
						}
						$last = $key;
					}
				}

				if ($base !== null)
				{
					$stopBases[] = $base;
				}
				if ($row['departure'] !== null)
				{
					$time = $row['departure'];
					$previousDeparture = $time;
				}
				else
				{
					// Its issue stored no clock. Count the service without adding a road leg or publishing a new time.
					$incomplete = true;
					$time += $stop['serviceSeconds'] ?? $input->serviceSeconds;
					$row['resumeAfter'] = ['key' => $last, 'time' => $time];
					if ($previousDeparture !== null)
					{
						$previousDeparture = $time;
					}
				}
				$rows[] = $row;

				continue;
			}

			if ($fixed !== null && $index === $fixedCount && $fixedCount > 0)
			{
				$previouslyIssued = array_filter(
					$stops,
					static fn (array $stop): bool => $stop['issued'] && !($stop['issuing'] ?? false),
				);
				if (count($previouslyIssued) === $fixedCount)
				{
					// Reuse the issued travel total up to the last stop. Recompute the return after the added stops.
					$oldReturnSeconds = max(0, $fixed['end'] - $time);
					$frozenSeconds = max(0, $fixed['travelSeconds'] - $oldReturnSeconds);
					if ($fixed['start'] === null)
					{
						$time = max($time, $fixed['end']);
					}
				}

				// The first stop after the fixed ones, today: not before now (Д-7, Д-11, Р40)
				$time = max($time, $notBefore ?? $time);
			}

			$base = $route->baseFor($stop['bases']);
			if ($base !== null)
			{
				$stopBases[] = $base;
			}
			$gate = $route->gateFor(
				$stop['bases'],
				$stop['issued'] ? $stop['issuedAt'] : $input->notBefore,
				$stop['issued'] ? null : $geometryClock,
			);
			if ($gate !== null)
			{
				$leg = $last === null ? null : $travel->leg($last, $gate['key']);
				$hasGate = $travel->has($gate['key']);
				$isReached = $hasGate && ($last === null || $leg !== null);
				if ($leg !== null)
				{
					$legs[] = $leg;
					$time += $leg->seconds;
				}

				$baseRows[] = $this->baseRow(BasePlan::KIND_GATE, $gate, $stop['id'], $isReached ? $time : null);
				if ($isReached)
				{
					$last = $gate['key'];
					$route->visit($gate, $time);
				}
				elseif ($state === StopPlan::STATE_OK)
				{
					$state = $hasGate && $last !== null && $travel->has($last)
						? StopPlan::STATE_FAR
						: StopPlan::STATE_PENDING;
				}
			}

			$leg = null;
			if ($state === StopPlan::STATE_OK && $last !== null && $key !== null)
			{
				$leg = $travel->leg($last, $key);
				if ($leg === null)
				{
					$state = $travel->has($last) ? StopPlan::STATE_FAR : StopPlan::STATE_PENDING;
				}
			}

			$service = $stop['serviceSeconds'] ?? $input->serviceSeconds;
			if ($state !== StopPlan::STATE_OK || $key === null)
			{
				$incomplete = true;
				$time += $service;
				$rows[] = $this->row($stop, null, 0, $time, $state, false, $base);

				continue;
			}

			$arrival = $time;
			if ($leg !== null)
			{
				$legs[] = $leg;
				$arrival += $leg->seconds;
			}

			$workStart = max($arrival, $stop['from'] ?? $arrival);
			$time = $workStart + $service;
			$rows[] = $this->row($stop, $arrival, $workStart - $arrival, $time, $state, $time > $input->dayTo, $base);
			$last = $key;

			if ($index === 0 && $workStart > $arrival)
			{
				// The first stop waits for its window: the departure and the bases before the stop move, the rest of
				// the route does not change (Р29)
				$shift = $workStart - $arrival;
				$departure += $shift;
				$rows[0]['arrival'] = $workStart;
				$rows[0]['wait'] = 0;
				$baseRows = $this->shifted($baseRows, $shift, $route);
			}
		}

		$dayTo = $input->dayTo;
		if ($fixed !== null && $fixedCount === count($stops))
		{
			// The whole route is issued: its finish and its totals are the fixed ones, not the current legs
			$finishRows = $start === null ? [] : $this->snapshotRows($fixed, BasePlan::KIND_FINISH);
			$baseRows = [...$baseRows, ...$finishRows];
			$incomplete = $incomplete || in_array(null, array_column($finishRows, 'at'), true);
			$dayTo = $fixed['dayTo'] ?? $dayTo;
			$end = $fixed['end'];
			$travelSeconds = $fixed['travelSeconds'];
			$meters = $fixed['meters'];
		}
		else
		{
			$finishes = $fixed === null
				? $route->finishSet($stopBases)
				: array_column($start === null ? [] : $this->snapshotRows($fixed, BasePlan::KIND_FINISH), 'base')
			;
			[$finishRows, $finishLegs, $end] = $this->finishes($travel, $last, $time, $finishes);
			$baseRows = [...$baseRows, ...$finishRows];
			$incomplete = $incomplete || count($finishLegs) < count($finishes);
			$legs = [...$legs, ...$finishLegs];
			$travelSeconds = $frozenSeconds + array_sum(array_map(static fn(Leg $leg): int => $leg->seconds, $legs));
			$meters = $this->meters([...$frozenLegs, ...$legs], $input->source);
		}

		if ($fixed !== null && $fixedCount > 0 && $fixed['start'] !== null)
		{
			$routeStart = $fixed['start'];
		}
		else
		{
			$routeStart = $start === null ? $this->firstWorkStart($rows) : $departure;
		}

		return new DriverPlan(
			start: $routeStart,
			end: $end,
			meters: $meters,
			travelSeconds: $travelSeconds,
			fits: $end <= $dayTo,
			lateCount: count(array_filter(
				$rows,
				static fn(array $row): bool => !$row['issued'] && $row['lateness'] > 0,
			)),
			incomplete: $incomplete,
			stops: array_map($this->stopPlan(...), $rows),
			travelMode: $driver['mode'] ?? 'car',
			dayTo: $dayTo,
			serviceSeconds: $input->serviceSeconds,
			source: $input->source,
			straightReason: $driver['straightReason'] ?? null,
			bases: array_map(
				static fn(array $row): BasePlan
					=> new BasePlan($row['kind'], $row['base'], $row['beforeStopId'], $row['at']),
				$baseRows,
			),
		);
	}

	/**
	 * The original issued prefix. Older planner inputs without sheet numbers identify it by their fixed times.
	 *
	 * @param list<PlanStop> $stops
	 */
	private function fixedCount(array $stops): int
	{
		$count = 0;
		foreach ($stops as $stop)
		{
			$samePosition = array_key_exists('issuedNumber', $stop)
				? $stop['issuedNumber'] === $count + 1
				: $stop['fixedDeparture'] !== null
			;
			if (!$stop['issued'] || !$samePosition)
			{
				break;
			}

			$count++;
		}

		return $count;
	}

	/**
	 * The rows of bases of the issue of the given kind; the gates — of the given stop.
	 *
	 * @param PlanFixed $fixed
	 * @return list<PlanBaseRow>
	 */
	private function snapshotRows(array $fixed, string $kind, ?int $beforeStopId = null): array
	{
		return array_values(array_filter(
			$fixed['bases'],
			static fn(array $row): bool => $row['kind'] === $kind
				&& ($kind !== BasePlan::KIND_GATE || $row['beforeStopId'] === $beforeStopId),
		));
	}

	/**
	 * The finishes after the last stop, the nearest by the time of the way first, at a tie the smaller id. A base
	 * with no way to it goes last, without a time.
	 *
	 * @param string|null $from the last place with road time
	 * @param int $time the departure from the last stop
	 * @param list<PlanBase> $finishes
	 * @return array{list<PlanBaseRow>, list<Leg>, int} the rows, the legs to the finishes reached and the arrival at
	 *     the last of them
	 */
	private function finishes(TravelTimes $travel, ?string $from, int $time, array $finishes): array
	{
		$rows = [];
		$legs = [];
		while ($from !== null && $finishes !== [])
		{
			$reachable = [];
			foreach ($finishes as $index => $base)
			{
				$leg = $travel->leg($from, $base['key']);
				if ($leg !== null)
				{
					$reachable[] = ['index' => $index, 'id' => $base['id'], 'leg' => $leg];
				}
			}

			if ($reachable === [])
			{
				break;
			}

			usort(
				$reachable,
				static fn(array $one, array $other): int
					=> [$one['leg']->seconds, $one['id']] <=> [$other['leg']->seconds, $other['id']],
			);
			['index' => $index, 'leg' => $leg] = $reachable[0];
			$base = $finishes[$index];
			unset($finishes[$index]);
			$legs[] = $leg;
			$time += $leg->seconds;
			$rows[] = $this->baseRow(BasePlan::KIND_FINISH, $base, null, $time);
			$from = $base['key'];
		}

		usort($finishes, static fn(array $one, array $other): int => $one['id'] <=> $other['id']);
		foreach ($finishes as $base)
		{
			$rows[] = $this->baseRow(BasePlan::KIND_FINISH, $base, null, null);
		}

		return [$rows, $legs, $time];
	}

	/**
	 * @param list<PlanBaseRow> $baseRows
	 * @return list<PlanBaseRow>
	 */
	private function shifted(array $baseRows, int $shift, RouteBases $route): array
	{
		foreach ($baseRows as $index => $row)
		{
			if ($row['at'] !== null)
			{
				$baseRows[$index]['at'] = $row['at'] + $shift;
				$route->visit($row['base'], $row['at'] + $shift);
			}
		}

		return $baseRows;
	}

	/**
	 * @param PlanStop $stop
	 */
	private function stateOf(TravelTimes $travel, array $stop): string
	{
		if ($stop['key'] === null)
		{
			return StopPlan::STATE_NO_COORDS;
		}

		if ($stop['untimed'])
		{
			return StopPlan::STATE_FAR;
		}

		return $travel->has($stop['key']) ? StopPlan::STATE_OK : StopPlan::STATE_PENDING;
	}

	/**
	 * @param PlanBase $base
	 * @return PlanBaseRow
	 */
	private function baseRow(string $kind, array $base, ?int $beforeStopId, ?int $at): array
	{
		return ['kind' => $kind, 'base' => $base, 'beforeStopId' => $beforeStopId, 'at' => $at];
	}

	/**
	 * @param PlanStop $stop
	 * @param PlanBase|null $base
	 * @return Row
	 */
	private function fixedRow(array $stop, string $state, int $dayTo, ?array $base): array
	{
		$arrival = $stop['fixedArrival'];
		$departure = $stop['fixedDeparture'];
		if ($arrival === null && $stop['key'] !== null)
		{
			$state = StopPlan::STATE_FAR;
		}
		$wait = $arrival === null || $stop['from'] === null ? 0 : max(0, $stop['from'] - $arrival);

		$row = $this->row($stop, $arrival, $wait, $departure, $state, $departure !== null && $departure > $dayTo, $base);
		$row['fixed'] = $departure !== null;

		return $row;
	}

	/**
	 * @param PlanStop $stop
	 * @param PlanBase|null $base
	 * @return Row
	 */
	private function row(
		array $stop,
		?int $arrival,
		int $wait,
		?int $departure,
		string $state,
		bool $afterDay,
		?array $base,
	): array
	{
		$lateness = $arrival !== null && $stop['to'] !== null && $arrival > $stop['to'] ? $arrival - $stop['to'] : 0;

		return [
			'id' => $stop['id'],
			'arrival' => $arrival,
			'wait' => $wait,
			'departure' => $departure,
			'lateness' => $lateness,
			'afterDay' => $afterDay,
			'state' => $state,
			'issued' => $stop['issued'],
			'fixed' => false,
			'baseId' => $base === null ? null : $base['id'],
		];
	}

	/**
	 * The start of a route without a base: the start of the work at the first stop with road time.
	 *
	 * @param list<Row> $rows
	 */
	private function firstWorkStart(array $rows): ?int
	{
		foreach ($rows as $row)
		{
			if ($row['arrival'] !== null)
			{
				return $row['arrival'] + $row['wait'];
			}
		}

		return null;
	}

	/**
	 * @param list<Leg> $legs
	 */
	private function meters(array $legs, string $source): ?int
	{
		if ($source !== PlanInput::SOURCE_ROADS)
		{
			return null;
		}

		$meters = null;
		foreach ($legs as $leg)
		{
			if ($leg->meters !== null)
			{
				$meters = ($meters ?? 0) + $leg->meters;
			}
		}

		return $meters;
	}

	/**
	 * @param Row $row
	 */
	private function stopPlan(array $row): StopPlan
	{
		return new StopPlan(
			id: $row['id'],
			arrival: $row['arrival'],
			waitSeconds: $row['wait'],
			departure: $row['departure'],
			lateMinutes: intdiv($row['lateness'] + self::STEP_SECONDS - 1, self::STEP_SECONDS) * self::STEP_MINUTES,
			afterDayEnd: $row['afterDay'],
			state: $row['state'],
			lateSeconds: $row['lateness'],
			baseId: $row['baseId'],
			fixed: $row['fixed'],
			resumeAfter: $row['resumeAfter'] ?? null,
		);
	}

	private function ceilToStep(int $seconds): int
	{
		return intdiv($seconds + self::STEP_SECONDS - 1, self::STEP_SECONDS) * self::STEP_SECONDS;
	}
}
