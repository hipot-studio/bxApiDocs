<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Timeman\ExecutorScheduleService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\MatrixRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitFilterRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Filter\FilterSpec;

/**
 * The problems of the routes of the stops of the dates for the filter of the deliveries (design 5.6). Only with the
 * routing on, only from what the portal keeps: nothing here asks OSRM.
 *
 * - Today and later the plan is the one of the page, read through {@see DayPlanInputReader} without waiting for
 *   the roads: a stop that arrives after its window is `late`, a stop that is done after the end of the working day
 *   is `after_day_end`. A route with a hidden stop shows neither timing code. A date by roads whose matrix lacks
 *   a place is pending and has neither code. The rows of the bases give no problems.
 * - A past date is not planned (Д-12): its issued stops are judged by the times their issues fixed
 *   ({@see FixedStopTimes}). A route with a hidden issued stop shows neither timing code. Both timing codes
 *   require access to the planned hours.
 * - A stop of a date by roads whose place the matrix keeps farther than 500 m from a road is `far_from_road`, a
 *   past date too, while its matrix lives.
 * - A date without the shared run has no stops, so no code.
 *
 * @phpstan-import-type FilterPoint from VisitFilterRepository
 * @phpstan-import-type ExecutorOverride from DistributionSettingsRepository
 * @phpstan-import-type TravelMode from DistributionSettingsRepository
 */
final class RoutingProblemIndex
{
	private const DATE_FORMAT = 'Y-m-d';
	private const SECONDS_IN_MINUTE = 60;

	private ?int $plannedRunId = null;
	/** @var array<int, list<string>> codes of the last planned date, which can span two portions */
	private array $planned = [];
	private ?int $fixedRunId = null;
	/** @var array<int, true> drivers with hidden issued stops of the last historical run */
	private array $fixedHiddenDrivers = [];
	private ?int $defaultDayTo = null;
	private ?bool $canViewPlannedHours = null;
	/** @var array{mode: TravelMode, executors: array<int, ExecutorOverride>}|null */
	private ?array $executorSettings = null;

	/**
	 * @param bool $byRoads the portal has routing; false — the plan goes by the straight line and no place is far
	 * @param DateTime $now now in the time zone of the user
	 * @param int $offset the offset of the time zone of the user to the one of the server in seconds
	 */
	public function __construct(
		private readonly bool $byRoads,
		private readonly DateTime $now,
		private readonly int $offset,
		private readonly int $userId,
		private readonly DayPlanInputReader $reader = new DayPlanInputReader(),
		private readonly MatrixRepository $matrices = new MatrixRepository(),
		private readonly DistributionSettingsRepository $settings = new DistributionSettingsRepository(),
		private readonly ExecutorScheduleService $schedules = new ExecutorScheduleService(),
		private readonly RouteStopAccess $places = new RouteStopAccess(),
		private readonly StopRepository $stops = new StopRepository(),
	)
	{
	}

	/**
	 * @param list<FilterPoint> $points
	 * @param list<string> $problems
	 * @return array<int, list<string>> the codes of {@see FilterSpec::ROUTING_PROBLEMS} by stop id; a stop without a
	 *     problem is absent
	 */
	public function forPoints(array $points, array $problems): array
	{
		$timing = (
			in_array(FilterSpec::PROBLEM_LATE, $problems, true)
			|| in_array(FilterSpec::PROBLEM_AFTER_DAY_END, $problems, true)
		) && ($this->canViewPlannedHours ??= $this->schedules->canViewPlannedHours())
		;
		$roadDistance = $this->byRoads && in_array(FilterSpec::PROBLEM_FAR_FROM_ROAD, $problems, true);
		if (!$timing && !$roadDistance)
		{
			return [];
		}

		$today = $this->now->format(self::DATE_FORMAT);
		$planned = $timing ? $this->fromPlans($points, $today) : [];
		$codes = [];
		$places = [];
		$fixedRuns = [];
		$fixedRoutes = [];
		foreach ($points as $point)
		{
			$stopId = $point['stopId'];
			$runId = $point['runId'];
			if ($stopId === null || $runId === null)
			{
				continue;
			}

			$date = $point['date'];
			$isPast = $date < $today;
			if ($timing)
			{
				$stopCodes = $isPast
					? $this->fromFixedTimes($point)
					: $planned[$stopId] ?? [];
				if ($stopCodes !== [])
				{
					$codes[$stopId] = $stopCodes;
					if ($isPast && $point['driverId'] !== null)
					{
						$fixedRuns[$runId] = true;
						$fixedRoutes[$stopId] = [$runId, $point['driverId']];
					}
				}
			}
			if ($roadDistance && $point['latitude'] !== null && $point['longitude'] !== null)
			{
				$mode = $this->modeOf($point);
				$places[$mode][$date][$stopId] = PlaceKey::of($point['latitude'], $point['longitude']);
			}
		}
		$hiddenDrivers = $this->hiddenFixedDrivers($fixedRuns);
		foreach ($fixedRoutes as $stopId => [$runId, $driverId])
		{
			if (isset($hiddenDrivers[$runId][$driverId]))
			{
				unset($codes[$stopId]);
			}
		}
		foreach ($this->farFromRoad($places) as $stopId)
		{
			$codes[$stopId][] = FilterSpec::PROBLEM_FAR_FROM_ROAD;
		}

		return $codes;
	}

	/**
	 * @param array<int, true> $runs
	 * @return array<int, array<int, true>> run id => hidden drivers
	 */
	private function hiddenFixedDrivers(array $runs): array
	{
		$lastRunId = array_key_last($runs);
		if ($lastRunId === null)
		{
			return [];
		}

		$drivers = [];
		if ($this->fixedRunId !== null && isset($runs[$this->fixedRunId]))
		{
			$drivers[$this->fixedRunId] = $this->fixedHiddenDrivers;
			unset($runs[$this->fixedRunId]);
		}
		foreach ($this->stops->eachIssuedLegacyPlaceOwnerBatch(array_keys($runs)) as $owners)
		{
			$hiddenIds = $this->places->hiddenIds($this->userId, $owners);
			foreach (array_intersect_key($owners, $hiddenIds) as $owner)
			{
				$drivers[$owner['runId']][$owner['driverId']] = true;
			}
		}
		$this->fixedRunId = $lastRunId;
		$this->fixedHiddenDrivers = $drivers[$lastRunId] ?? [];

		return $drivers;
	}

	/**
	 * @param list<FilterPoint> $points
	 * @return array<int, list<string>> codes by stop id
	 */
	private function fromPlans(array $points, string $today): array
	{
		$datesByRun = [];
		$stopsByRun = [];
		$lastRunId = null;
		foreach ($points as $point)
		{
			$runId = $point['runId'];
			if ($runId === null || $point['stopId'] === null || $point['date'] < $today)
			{
				continue;
			}

			$datesByRun[$runId] ??= $point['date'];
			$stopsByRun[$runId][$point['stopId']] = true;
			$lastRunId = $runId;
		}

		$codes = [];
		if ($this->plannedRunId !== null && isset($datesByRun[$this->plannedRunId]))
		{
			$codes = array_intersect_key($this->planned, $stopsByRun[$this->plannedRunId]);
			unset($datesByRun[$this->plannedRunId]);
		}
		foreach ($this->reader->eachForProblemSearch($datesByRun, $this->byRoads, $this->now, $this->offset) as $id => $data)
		{
			$planned = $this->planCodes($data);
			$codes += array_intersect_key($planned, $stopsByRun[$id]);
			if ($id === $lastRunId)
			{
				$this->plannedRunId = $id;
				$this->planned = $planned;
			}
		}

		return $codes;
	}

	/**
	 * @return array<int, list<string>> codes by stop id
	 */
	private function planCodes(DayPlanData $data): array
	{
		if ($data->input === null)
		{
			return [];
		}

		$hiddenIds = $this->places->hiddenIds($this->userId, $data->stops);
		$codes = [];
		foreach ((new DayPlanner())->plan($data->input) as $plan)
		{
			if ($hiddenIds !== [] && array_intersect_key($hiddenIds, array_column($plan->stops, null, 'id')) !== [])
			{
				continue;
			}

			foreach ($plan->stops as $stop)
			{
				if ($stop->lateSeconds > 0)
				{
					$codes[$stop->id][] = FilterSpec::PROBLEM_LATE;
				}
				if ($stop->afterDayEnd)
				{
					$codes[$stop->id][] = FilterSpec::PROBLEM_AFTER_DAY_END;
				}
			}
		}

		return $codes;
	}

	/**
	 * @param FilterPoint $point
	 * @return list<string>
	 */
	private function fromFixedTimes(array $point): array
	{
		if (!$point['isIssued'] || !isset($point['planDeparture']))
		{
			return [];
		}

		$dayTo = $point['fixedDayTo'] ?? (
			$this->defaultDayTo ??= $this->settings->routeParams()['dayTo'] * self::SECONDS_IN_MINUTE
		);
		$times = FixedStopTimes::forWindow(
			['arrival' => $point['planArrival'] ?? null, 'departure' => $point['planDeparture']],
			$point['windowFrom'],
			$point['windowTo'],
			$dayTo,
		);
		$codes = [];
		if ($times['lateSeconds'] > 0)
		{
			$codes[] = FilterSpec::PROBLEM_LATE;
		}
		if ($times['afterDayEnd'])
		{
			$codes[] = FilterSpec::PROBLEM_AFTER_DAY_END;
		}

		return $codes;
	}

	/**
	 * @param FilterPoint $point
	 */
	private function modeOf(array $point): string
	{
		if (isset($point['fixedTravelMode']))
		{
			return $point['fixedTravelMode'];
		}

		$settings = $this->executorSettings ??= $this->settings->executorSettings();

		return $settings['executors'][$point['driverId']]['mode'] ?? $settings['mode'];
	}

	/**
	 * @param array<string, array<string, array<int, string>>> $places place keys by mode, date and stop id
	 * @return \Generator<int, int> stop ids
	 */
	private function farFromRoad(array $places): \Generator
	{
		foreach ($places as $mode => $datePlaces)
		{
			$dates = array_map(static fn(string $date): Date => new Date($date, self::DATE_FORMAT), array_keys($datePlaces));
			foreach ($this->matrices->forMode($mode)->eachStoredForDates($dates) as $date => $matrix)
			{
				foreach ($datePlaces[$date] as $stopId => $key)
				{
					if ($matrix->isFarFromRoad($key))
					{
						yield $stopId;
					}
				}
			}
		}
	}
}
