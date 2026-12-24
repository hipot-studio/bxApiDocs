<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * The order of the stops of one driver by VROOM (PRD Д-17, design 10.3): what is asked of it and how its answer
 * becomes the order of the route. The model counts the times (Р25): VROOM gives only the order.
 *
 * The issued stops do not move: the tail after the last of them is ordered (Р6, Д-11). The vehicle starts at the
 * last issued stop at its departure; without one at the start base at the start of the working day; without a base
 * at the first stop with road time at its departure, and that stop stays first (Д-17). Today it starts not earlier
 * than now rounded up to five minutes. It ends at the finish base when the route has one, else anywhere: the model
 * adds the finishes after the answer.
 *
 * A stop whose base the start or an issued visit already covers is a job; another one is a shipment taken at its base
 * and delivered at the stop, so VROOM comes to the base before it. A stop without road time keeps its number in the
 * tail (AC-18), the stops VROOM leaves out take their places by Д-10 ({@see BestPlace}, Р7).
 *
 * @phpstan-import-type PlanBase from PlanInput
 * @phpstan-import-type PlanDriver from PlanInput
 * @phpstan-import-type PlanStop from PlanInput
 * @phpstan-type Window array{int, int}
 * @phpstan-type Visit array{place: int, service: int, windows: list<Window>}
 * @phpstan-type OptimizeRequest array{
 *     mode: string,
 *     places: list<array{float, float}>,
 *     seconds: list<list<int>>,
 *     meters: list<list<int>>,
 *     start: ?int,
 *     end: ?int,
 *     shift: array{int, int},
 *     jobs: list<array{id: int, place: int, service: int, windows: list<Window>}>,
 *     shipments: list<array{id: int, pickup: Visit, delivery: Visit}>,
 * }
 * @phpstan-type Prepared array{
 *     driver: PlanDriver,
 *     before: DriverPlan,
 *     prefixLength: int,
 *     issuedPrefixLength: int,
 *     kept: array<int, int>,
 *     movable: list<int>,
 *     request: OptimizeRequest,
 * }
 */
final class RouteOptimization
{
	/** The stops VROOM orders at most (design: the limits of the routing). */
	public const MAX_STOPS = 100;

	public const OUTCOME_NO_BETTER = 'no_better';
	public const OUTCOME_FAILED = 'failed';

	private const STEP_SECONDS = 300;
	/** The end of a window that has only a start: two days, past any working day. */
	private const OPEN_WINDOW_END = 172800;
	/** The time of a leg the matrix has no way of: VROOM leaves such an order alone. */
	private const NO_WAY_SECONDS = 172800;

	public function __construct(
		private readonly DayPlanner $planner = new DayPlanner(),
		private readonly BestPlace $bestPlace = new BestPlace(),
	)
	{
	}

	/**
	 * @param list<int> $protectedStopIds
	 * @return Prepared|string what to ask VROOM; {@see self::OUTCOME_NO_BETTER} when the route has fewer than two stops
	 *     to order or the optimization window has expired, {@see self::OUTCOME_FAILED} when it has more than VROOM
	 *     orders or no place to start from
	 */
	public function prepare(PlanInput $input, int $driverId, array $protectedStopIds = []): array|string
	{
		$driver = $this->driverOf($input, $driverId);
		if ($driver === null)
		{
			return self::OUTCOME_NO_BETTER;
		}

		$input = $input->forDriver($driver);
		$before = $this->planner->plan($input)[$driverId];
		$stops = $driver['stops'];
		$rows = [];
		foreach ($before->stops as $row)
		{
			$rows[$row->id] = $row;
		}

		$protected = array_fill_keys($protectedStopIds, true);
		$issuedPrefixLength = 0;
		$prefixLength = 0;
		foreach ($stops as $index => $stop)
		{
			$issuedPrefixLength = $stop['issued'] ? $index + 1 : $issuedPrefixLength;
			if ($stop['issued'] || isset($protected[$stop['id']]))
			{
				$prefixLength = $index + 1;
			}
		}

		$start = null;
		$startAt = null;
		$finishes = [];
		$prefixIds = array_flip(array_column(array_slice($stops, 0, $prefixLength), 'id'));
		$gates = [];
		foreach ($before->bases as $row)
		{
			if ($row->kind === BasePlan::KIND_START)
			{
				$start = $row->base;
				$startAt = $row->at;
			}
			elseif ($row->kind === BasePlan::KIND_FINISH)
			{
				$finishes[] = $row->base;
			}
			elseif ($row->at !== null && isset($prefixIds[$row->beforeStopId]))
			{
				$gates[] = $row;
			}
		}

		$travel = $input->travel;
		$notBefore = $input->notBefore === null ? null : $this->ceilToStep($input->notBefore);
		$dayStart = $notBefore === null ? $input->dayFrom : max($input->dayFrom, $notBefore);
		[$anchorKey, $anchorTime, $anchorStopId] = $this->anchor($stops, $rows, $prefixLength, $start, $dayStart);
		$shiftStart = $notBefore === null ? $anchorTime : max($anchorTime, $notBefore);
		if ($shiftStart > $input->dayTo)
		{
			return self::OUTCOME_NO_BETTER;
		}

		if ($anchorKey === null || !$travel->has($anchorKey))
		{
			return self::OUTCOME_FAILED;
		}

		// The start covers the stops as the plan visits it: an issued route left it at its fixed departure
		$route = new RouteBases($start, $startAt ?? $dayStart);
		foreach ($gates as $gate)
		{
			$route->visit($gate->base, (int)$gate->at);
		}

		$places = new class {
			/** @var array<string, int> */
			public array $indexes = [];

			public function of(string $key): int
			{
				return $this->indexes[$key] ??= count($this->indexes);
			}
		};
		$startIndex = $places->of($anchorKey);
		$end = count($finishes) === 1 && $start !== null && $travel->has($finishes[0]['key'])
			? $places->of($finishes[0]['key'])
			: null
		;

		$kept = [];
		$movable = [];
		$jobs = [];
		$shipments = [];
		foreach (array_slice($stops, $prefixLength) as $index => $stop)
		{
			$key = $stop['key'];
			if (
				$stop['id'] === $anchorStopId
				|| $key === null
				|| ($rows[$stop['id']] ?? null)?->state !== StopPlan::STATE_OK
			)
			{
				$kept[$index] = $stop['id'];

				continue;
			}

			$movable[] = $stop['id'];
			$visit = [
				'place' => $places->of($key),
				'service' => $stop['serviceSeconds'] ?? $input->serviceSeconds,
				'windows' => $this->windowsOf($stop),
			];
			$gate = $route->gateFor($stop['bases'], $input->notBefore);
			if ($gate !== null && $travel->has($gate['key']))
			{
				$shipments[] = [
					'id' => $stop['id'],
					'pickup' => ['place' => $places->of($gate['key']), 'service' => 0, 'windows' => []],
					'delivery' => $visit,
				];
			}
			else
			{
				$jobs[] = ['id' => $stop['id']] + $visit;
			}
		}

		if (count($movable) < 2)
		{
			return self::OUTCOME_NO_BETTER;
		}
		if (count($movable) > self::MAX_STOPS)
		{
			return self::OUTCOME_FAILED;
		}

		$keys = array_keys($places->indexes);
		$coordinates = [];
		foreach ($keys as $key)
		{
			// A key of the plan is always made of coordinates
			$coordinates[] = PlaceKey::coordinates($key) ?? [0.0, 0.0];
		}

		return [
			'driver' => $driver,
			'before' => $before,
			'prefixLength' => $prefixLength,
			'issuedPrefixLength' => $issuedPrefixLength,
			'kept' => $kept,
			'movable' => $movable,
			'request' => [
				'mode' => $driver['mode'] ?? 'car',
				'places' => $coordinates,
				...$this->matrixOf($travel, $keys),
				'start' => $startIndex,
				'end' => $end,
				'shift' => [$shiftStart, $input->dayTo],
				'jobs' => $jobs,
				'shipments' => $shipments,
			],
		];
	}

	/**
	 * The new order of the route of the driver: the issued stops as they are, the stops without road time at their
	 * numbers, the others in the order of the visits and those VROOM left out at their best places.
	 *
	 * @param Prepared $prepared
	 * @param list<int> $visits the stops in the order VROOM visits them
	 * @return array{order: list<int>, unplaced: list<int>} `unplaced` — the stops VROOM left out
	 */
	public function order(PlanInput $input, int $driverId, array $prepared, array $visits): array
	{
		$driver = $prepared['driver'];
		$movable = array_flip($prepared['movable']);
		$sequence = [];
		foreach ($visits as $stopId)
		{
			if (isset($movable[$stopId]) && !in_array($stopId, $sequence, true))
			{
				$sequence[] = $stopId;
			}
		}
		$unplaced = array_values(array_diff($prepared['movable'], $sequence));

		$prefix = array_column(array_slice($driver['stops'], 0, $prepared['prefixLength']), 'id');
		$kept = $prepared['kept'];
		$tail = $this->withKept($kept, $sequence);
		$stopsById = array_column($driver['stops'], null, 'id');
		foreach ($unplaced as $stopId)
		{
			$route = $this->routeOf($driver, [...$prefix, ...$tail]);
			$routeInput = $input->forDriver($route);
			$place = $this->bestPlace->find(
				$this->planner->plan($routeInput)[$driverId],
				$routeInput,
				$driverId,
				$stopsById[$stopId],
			);
			$position = $place === null
				? count($tail)
				: max(0, $place['position'] - $prepared['prefixLength'])
			;
			array_splice($tail, $position, 0, [$stopId]);
		}

		$keptIds = array_flip($kept);
		$tail = $this->withKept(
			$kept,
			array_values(array_filter($tail, static fn (int $stopId): bool => !isset($keptIds[$stopId]))),
		);

		return ['order' => [...$prefix, ...$tail], 'unplaced' => $unplaced];
	}

	/**
	 * The plan of the route of the driver in the order.
	 *
	 * @param PlanDriver $driver
	 * @param list<int> $order
	 */
	public function planOf(PlanInput $input, array $driver, array $order): DriverPlan
	{
		return $this->planner->plan($input->forDriver($this->routeOf($driver, $order)))[$driver['driverId']];
	}

	/**
	 * @param list<PlanStop> $stops
	 * @param array<int, StopPlan> $rows
	 * @param PlanBase|null $start
	 * @return array{?string, int, ?int} the place, the time and the stop the vehicle starts at
	 */
	private function anchor(array $stops, array $rows, int $prefixLength, ?array $start, int $dayStart): array
	{
		if ($prefixLength > 0)
		{
			$lastRow = $rows[$stops[$prefixLength - 1]['id']];
			if ($lastRow->resumeAfter !== null)
			{
				return [$lastRow->resumeAfter['key'], $lastRow->resumeAfter['time'], null];
			}
			$key = null;
			for ($index = $prefixLength - 1; $index >= 0 && $key === null; $index--)
			{
				$isTimed = ($rows[$stops[$index]['id']] ?? null)?->state === StopPlan::STATE_OK;
				$key = $isTimed ? $stops[$index]['key'] : null;
			}
			$time = $lastRow->departure ?? $dayStart;

			return [$key ?? $start['key'] ?? null, $time, null];
		}

		if ($start !== null)
		{
			return [$start['key'], $dayStart, null];
		}

		foreach ($stops as $stop)
		{
			$row = $rows[$stop['id']] ?? null;
			if ($row?->state === StopPlan::STATE_OK && $stop['key'] !== null)
			{
				return [$stop['key'], $row->departure ?? $dayStart, $stop['id']];
			}
		}

		return [null, $dayStart, null];
	}

	/**
	 * @param PlanStop $stop
	 * @return list<Window>
	 */
	private function windowsOf(array $stop): array
	{
		if ($stop['from'] === null && $stop['to'] === null)
		{
			return [];
		}

		return [[$stop['from'] ?? 0, $stop['to'] ?? self::OPEN_WINDOW_END]];
	}

	/**
	 * The time of the legs with the reserve, as the plan counts them (API-8, Р25).
	 *
	 * @param list<string> $keys
	 * @return array{seconds: list<list<int>>, meters: list<list<int>>}
	 */
	private function matrixOf(TravelTimes $travel, array $keys): array
	{
		$seconds = [];
		$meters = [];
		foreach ($keys as $from)
		{
			$secondsRow = [];
			$metersRow = [];
			foreach ($keys as $to)
			{
				$leg = $from === $to ? new Leg(0, 0) : $travel->leg($from, $to);
				$secondsRow[] = $leg->seconds ?? self::NO_WAY_SECONDS;
				$metersRow[] = $leg->meters ?? 0;
			}
			$seconds[] = $secondsRow;
			$meters[] = $metersRow;
		}

		return ['seconds' => $seconds, 'meters' => $meters];
	}

	/**
	 * The tail with the kept stops at their numbers and the others in the sequence around them.
	 *
	 * @param array<int, int> $kept the stop by its number in the tail
	 * @param list<int> $sequence
	 * @return list<int>
	 */
	private function withKept(array $kept, array $sequence): array
	{
		$tail = [];
		$total = count($kept) + count($sequence);
		$next = 0;
		for ($index = 0; $index < $total; $index++)
		{
			if (isset($kept[$index]))
			{
				$tail[] = $kept[$index];
			}
			elseif ($next < count($sequence))
			{
				$tail[] = $sequence[$next++];
			}
		}

		// A kept stop past the end of a shorter tail ends it
		ksort($kept);
		foreach ($kept as $index => $stopId)
		{
			if ($index >= $total)
			{
				$tail[] = $stopId;
			}
		}

		return [...$tail, ...array_slice($sequence, $next)];
	}

	/**
	 * @param PlanDriver $driver
	 * @param list<int> $order
	 * @return PlanDriver
	 */
	private function routeOf(array $driver, array $order): array
	{
		$stopsById = array_column($driver['stops'], null, 'id');
		$driver['stops'] = array_values(array_map(static fn (int $stopId): array => $stopsById[$stopId], $order));

		return $driver;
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

	private function ceilToStep(int $seconds): int
	{
		return intdiv($seconds + self::STEP_SECONDS - 1, self::STEP_SECONDS) * self::STEP_SECONDS;
	}
}
