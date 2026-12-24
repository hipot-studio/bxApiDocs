<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Timeman\ExecutorScheduleService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteBaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteFixRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverGroupOrder;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;

/**
 * The one reader of the input of the plan of a date (design 5.4, 10.3): the day, the issue, the choice of a driver and
 * the optimization plan through it. Only with the routing on.
 *
 * - The time of the way: by roads the matrix of the date with every place of the date
 *   ({@see MatrixService::placesOf()}), by the straight line without the reserve when the portal has no routing
 *   (PRD Р14) and with it when the roads of the date are down (Д-5). Without waiting for OSRM a date whose matrix
 *   lacks a place is pending; read by the stored rows only, it is not, and the place has no road time (Д-8).
 * - The start of a route: a fixed route uses its snapshot. A fully issued route without a snapshot has no base (Б17).
 *   An unfixed route with stops waiting to be issued uses the chosen or default base.
 * - The stops of a driver in the order of his group. An issued stop of a fixed route keeps the times of the issue
 *   while it keeps the place it was issued at (Р40); the planner keeps them from the first stop up to the first one
 *   without them.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type PlanTimes from StopRepository
 * @phpstan-import-type RouteBaseRow from RouteBaseRepository
 * @phpstan-import-type RouteFix from RouteFixRepository
 * @phpstan-import-type PlanBase from PlanInput
 * @phpstan-import-type PlanDriver from PlanInput
 * @phpstan-import-type PlanFixed from PlanInput
 * @phpstan-import-type PlanStop from PlanInput
 * @phpstan-import-type RouteParams from DistributionSettingsRepository
 * @phpstan-import-type ExecutorOverride from DistributionSettingsRepository
 * @phpstan-import-type Ensured from MatrixService
 * @phpstan-type PlanSettings array{
 *     params: RouteParams,
 *     mode: string,
 *     executors: array<int, ExecutorOverride>,
 *     version: string,
 * }
 * @phpstan-type ScheduledDriver array{
 *     driverId: int,
 *     mode: string,
 *     dayFrom: int,
 *     dayTo: int,
 *     scheduleFrom: ?int,
 *     scheduleTo: ?int,
 *     serviceSeconds: int,
 *     notBefore: ?int,
 *     timeZone: ?string,
 *     start: ?PlanBase,
 *     fixed: ?PlanFixed,
 *     stops: list<PlanStop>,
 * }
 * @phpstan-type PlanRows array{
 *     stored: list<StoredStop>,
 *     planned: list<StoredStop>,
 *     modes: array<int, string>,
 *     snapshots: array<int, list<RouteBaseRow>>,
 *     fixes: array<int, RouteFix>,
 *     planTimes: array<int, PlanTimes>,
 * }
 */
class DayPlanInputReader
{
	public const CURRENT_ISSUE_ID = PHP_INT_MAX;

	private const SECONDS_IN_MINUTE = 60;
	private const SECONDS_IN_HOUR = 3600;
	private const PERCENT = 100;
	private const DATE_FORMAT = 'Y-m-d';
	private const PROBLEM_DATE_BATCH = 8;

	public function __construct(
		private readonly MatrixService $matrixService = new MatrixService(),
		private readonly RouteBaseFacts $routeBaseFacts = new RouteBaseFacts(),
		private readonly DistributionSettingsRepository $settings = new DistributionSettingsRepository(),
		private readonly StopRepository $stopRepository = new StopRepository(),
		private readonly RouteBaseRepository $routeBaseRepository = new RouteBaseRepository(),
		private readonly RouteFixRepository $routeFixRepository = new RouteFixRepository(),
		private readonly ExecutorScheduleService $schedules = new ExecutorScheduleService(),
		private readonly ?int $dispatcherId = null,
	)
	{
	}

	/**
	 * @param list<StoredStop> $stops including current visit coordinates for the selected sheets
	 * @param list<int> $driverIds the sheets about to be issued
	 * @return array{placeKeys: list<string>, modes: list<string>}|null null while a required matrix is calculating
	 */
	public function prepareIssueMatrices(int $runId, Date $date, array $stops, array $driverIds): ?array
	{
		$snapshots = $this->routeBaseRepository->listByRuns([$runId])[$runId] ?? [];
		$modes = $this->driverModes(
			$driverIds,
			$this->routeFixRepository->listByRun($runId),
			$this->settings->executorSettingsSnapshot(),
		);
		$stops = self::withoutUnavailableUnassignedStops($stops, $this->unavailableUnassignedVisitIds($stops));
		$places = MatrixService::placesOf($stops, $this->routeBaseFacts->bases(), $snapshots);
		$modes = array_values(array_unique($modes));
		$matrices = $this->matrixService->ensureForModes($date, $places, $modes, MatrixService::DEADLINE_SECONDS);

		return in_array(true, array_column($matrices, 'inProgress'), true)
			? null
			: ['placeKeys' => array_keys($places), 'modes' => $modes]
		;
	}

	/**
	 * @param bool $byRoads the portal has routing; false — the straight line without the reserve
	 * @param int $deadlineSeconds how long OSRM may be waited for; 0 asks nothing
	 * @param int|null $notBefore today: now in seconds from midnight ({@see self::notBefore()}); null for another
	 *     date
	 * @param int $offset the offset of the time zone of the user to the one of the server in seconds: the time of an
	 *     issue is counted from the midnight of the date in the time zone of the user
	 * @param list<StoredStop>|null $stops the stops to plan as they are going to be, the issue ones; null — the stops
	 *     of the runs as they are
	 * @param array<int, ?int> $starts the start of a route without a fixation by driver id instead of the rule above:
	 *     a base, 0 — «Без базы», null — the default one of the driver
	 * @param list<int>|null $driverIds only plan these drivers, keeping the complete matrix of the date
	 * @param bool $storedRowsOnly by roads, the rows the date keeps, OSRM not asked whatever the deadline: a place
	 *     without a row is planned without road time, as a place far from the roads (PRD Д-8), and the date does not
	 *     wait for its roads, even without a matrix
	 * @param bool $straightWithoutMatrix issue a sheet by straight lines if its profile has no road matrix or the
	 *     first visit of an unfixed route is waiting for matrix rows, including its zone base
	 * @param DateTime|null $currentInstant the current instant, if already read by the caller
	 * @param bool $retryRoads whether the planner requested a new attempt through the road retry action
	 * @param bool $onlyGeometry read a plan for the requested route geometry from the stored matrix rows
	 * @param bool $reuseReadyPlans reuse the routed day when complete stored matrices cover its places
	 */
	public function read(
		int $runId,
		Date $date,
		bool $byRoads,
		int $deadlineSeconds,
		?int $notBefore,
		int $offset,
		?array $stops = null,
		array $starts = [],
		bool $storedRowsOnly = false,
		?array $driverIds = null,
		bool $straightWithoutMatrix = false,
		?DateTime $currentInstant = null,
		bool $useCachedSettings = false,
		bool $retryRoads = false,
		bool $onlyGeometry = false,
		bool $reuseReadyPlans = false,
	): DayPlanData
	{
		$stored = $this->stopRepository->listByRun($runId);
		$unavailableUnassignedIds = $this->unavailableUnassignedVisitIds($stops === null ? $stored : [...$stored, ...$stops]);
		$stored = self::withoutUnavailableUnassignedStops($stored, $unavailableUnassignedIds);
		$planned = $stops === null ? $stored : self::withoutUnavailableUnassignedStops($stops, $unavailableUnassignedIds);
		if ($driverIds !== null)
		{
			$wanted = array_fill_keys($driverIds, true);
			$planned = array_values(array_filter($planned, static fn (array $stop): bool => isset($wanted[$stop['driverId']])));
		}
		$snapshots = $this->routeBaseRepository->listByRuns([$runId])[$runId] ?? [];
		$fixes = $this->routeFixRepository->listByRun($runId);
		$planTimes = $this->stopRepository->listPlanTimesByRun($runId);
		$facts = $this->routeBaseFacts->ofDay($planned);
		$settings = $useCachedSettings
			? $this->settings->cachedExecutorSettingsSnapshot()
			: $this->settings->executorSettingsSnapshot();
		$rows = [
			'stored' => $stored,
			'planned' => $planned,
			'modes' => $this->driverModes((new DriverGroupOrder())->driverIds($planned), $fixes, $settings),
			'snapshots' => $snapshots,
			'fixes' => $fixes,
			'planTimes' => $planTimes,
		];

		if ($onlyGeometry || ($reuseReadyPlans && $byRoads && !$retryRoads))
		{
			$ready = $this->storedRoutePlans(
				$runId, $date, $offset, $notBefore, $rows, $facts, $settings, !$onlyGeometry,
				allowPendingMatrices: $deadlineSeconds === 0,
			);
			if ($ready !== null)
			{
				return new DayPlanData(
					null,
					$ready['source'],
					$facts,
					$planned,
					$fixes,
					$snapshots,
					$planTimes,
					$settings['version'],
					readyPlans: $ready['plans'],
					plannedDriverInputs: $ready['drivers'],
				);
			}
		}

		return $this->planData(
			$date,
			$byRoads,
			$deadlineSeconds,
			$notBefore,
			$offset,
			$rows,
			$facts,
			$settings,
			$starts,
			$storedRowsOnly,
			$straightWithoutMatrix,
			currentInstant: $currentInstant,
			retryRoads: $retryRoads,
			projectStoredDrivers: $storedRowsOnly && $driverIds !== null && !$onlyGeometry,
			cacheRunId: $reuseReadyPlans ? $runId : null,
		);
	}

	/**
	 * @param array<int, string> $datesByRun
	 * @return \Generator<int, DayPlanData> by run id
	 */
	public function eachForProblemSearch(array $datesByRun, bool $byRoads, DateTime $now, int $offset): \Generator
	{
		if ($datesByRun === [])
		{
			return;
		}

		$settings = $this->settings->cachedExecutorSettingsSnapshot();
		$currentInstant = DateTime::createFromTimestamp($now->getTimestamp() - $offset);
		asort($datesByRun, SORT_STRING);
		$order = new DriverGroupOrder();
		foreach (array_chunk($datesByRun, self::PROBLEM_DATE_BATCH, true) as $batch)
		{
			$runIds = array_keys($batch);
			$planStopsByRun = $this->stopRepository->listPlanStopsByRuns($runIds);
			$unavailableUnassignedIds = $this->unavailableUnassignedVisitIds(
				array_merge(...array_column($planStopsByRun, 'stops')),
			);
			$fixesByRun = $this->routeFixRepository->listByRuns($runIds);
			$snapshotsByRun = $this->routeBaseRepository->listByRuns($runIds);
			$stopsByRun = [];
			$modesByRun = [];
			$modesByDate = [];
			foreach ($batch as $runId => $dateKey)
			{
				$stopsByRun[$runId] = self::withoutUnavailableUnassignedStops(
					$planStopsByRun[$runId]['stops'] ?? [],
					$unavailableUnassignedIds,
				);
				$modesByRun[$runId] = $this->driverModes(
					$order->driverIds($stopsByRun[$runId]),
					$fixesByRun[$runId] ?? [],
					$settings,
				);
				$modesByDate[$dateKey] = array_values(array_unique([
					...($modesByDate[$dateKey] ?? []),
					...$this->activeModes($modesByRun[$runId], $settings),
				]));
			}
			$matrices = $byRoads ? $this->matrixService->eachStoredForDates($modesByDate) : null;
			foreach ($this->routeBaseFacts->eachDay($stopsByRun) as $runId => $facts)
			{
				$dateKey = $batch[$runId];
				while ($matrices !== null && $matrices->valid() && $matrices->key() < $dateKey)
				{
					$matrices->next();
				}
				$date = new Date($dateKey, self::DATE_FORMAT);
				yield $runId => $this->planData(
					$date,
					$byRoads,
					0,
					self::notBefore($date, $now),
					$offset,
					[
						'stored' => $stopsByRun[$runId],
						'planned' => $stopsByRun[$runId],
						'modes' => $modesByRun[$runId],
						'snapshots' => $snapshotsByRun[$runId] ?? [],
						'fixes' => $fixesByRun[$runId] ?? [],
						'planTimes' => $planStopsByRun[$runId]['planTimes'] ?? [],
					],
					$facts,
					$settings,
					storedMatrices: $matrices !== null && $matrices->key() === $dateKey ? $matrices->current() : [],
					currentInstant: $currentInstant,
					allowPartialMatrices: true,
				);
			}
		}
	}

	/**
	 * An assigned or issued route can keep historical stops. Leftover stops of unavailable unassigned visits
	 * have no route to plan and do not use a place in the day matrix.
	 *
	 * @param list<StoredStop> $stops
	 * @param array<int, true> $unavailableVisitIds
	 * @return list<StoredStop>
	 */
	public static function withoutUnavailableUnassignedStops(array $stops, array $unavailableVisitIds): array
	{
		if ($unavailableVisitIds === [])
		{
			return $stops;
		}

		return array_values(array_filter(
			$stops,
			static fn (array $stop): bool => $stop['driverId'] !== null
				|| $stop['issueId'] !== null
				|| !isset($unavailableVisitIds[$stop['visitId']]),
		));
	}

	/**
	 * @param list<StoredStop> $stops
	 * @return array<int, true>
	 */
	private function unavailableUnassignedVisitIds(array $stops): array
	{
		$ids = [];
		foreach ($stops as $stop)
		{
			if (
				$stop['driverId'] === null
				&& $stop['issueId'] === null
				&& ($stop['visitId'] ?? null) !== null
				&& $stop['latitude'] !== null
				&& $stop['longitude'] !== null
			)
			{
				$ids[$stop['visitId']] = true;
			}
		}

		if ($ids !== [])
		{
			$source = DeliveryActivitySourceFactory::create();
			foreach ($source->activityStatesByIds(array_keys($ids)) as $visitId => $state)
			{
				if (!$state['isActivityDeleted'] && !$state['isCancelled'])
				{
					unset($ids[$visitId]);
				}
			}
		}

		return $ids;
	}

	/**
	 * @param PlanRows $rows
	 * @param PlanSettings $settings
	 * @param array<int, ?int> $starts
	 * @param array<string, StoredMatrix>|null $storedMatrices
	 */
	private function planData(
		Date $date,
		bool $byRoads,
		int $deadlineSeconds,
		?int $notBefore,
		int $offset,
		array $rows,
		DayBaseFacts $facts,
		array $settings,
		array $starts = [],
		bool $storedRowsOnly = false,
		bool $straightWithoutMatrix = false,
		?array $storedMatrices = null,
		?DateTime $currentInstant = null,
		bool $retryRoads = false,
		bool $allowPartialMatrices = false,
		bool $projectStoredDrivers = false,
		?int $cacheRunId = null,
	): DayPlanData
	{
		$dispatcherZone = $this->dispatcherZone($offset);
		$offset = $this->dispatcherOffsetOn($date, $offset);

		['stored' => $stored, 'planned' => $planned, 'modes' => $modes,
			'snapshots' => $snapshots, 'fixes' => $fixes, 'planTimes' => $planTimes] = $rows;
		$params = $settings['params'];
		$reserve = $params['reserve'] / self::PERCENT;
		$places = MatrixService::placesOf([...$stored, ...$planned], $facts->bases(), $snapshots);

		$activeModes = $this->activeModes($modes, $settings);
		$roadInputs = $storedRowsOnly && $byRoads
			? ['placeKeys' => array_keys($places), 'modes' => $activeModes]
			: null
		;
		if ($byRoads && $projectStoredDrivers && count($places) <= MatrixService::MAX_PLACES)
		{
			$storedMatrices = [];
			foreach ($activeModes as $mode)
			{
				$driverIds = array_keys(array_filter($modes, static fn (string $driverMode): bool => $driverMode === $mode));
				$matrix = $this->matrixForDrivers($date, $mode, $rows, $facts, $driverIds)['matrix'] ?? null;
				if ($matrix !== null)
				{
					$storedMatrices[$mode] = $matrix;
				}
			}
		}
		$matrices = $byRoads
			? $this->matrices(
				$date,
				$places,
				$activeModes,
				$storedRowsOnly ? 0 : $deadlineSeconds,
				$storedMatrices,
				$retryRoads,
			)
			: []
		;
		$sources = [];
		$reasons = [];
		$travels = [];
		foreach ($activeModes as $mode)
		{
			$result = $matrices[$mode] ?? null;
			$isStraight = !$byRoads || ($result['straight'] ?? false)
				|| ($straightWithoutMatrix && !isset($result['matrix']))
			;
			if ($byRoads && $isStraight)
			{
				$reasons[$mode] = count($places) > MatrixService::MAX_PLACES
					? DayPlanData::STRAIGHT_LIMIT
					: DayPlanData::STRAIGHT_OUTAGE
				;
			}
			elseif (
				$result !== null
				&& !$storedRowsOnly
				&& (
					$result['matrix'] === null
					|| (!$allowPartialMatrices && $deadlineSeconds <= 0 && $result['pendingKeys'] !== [])
				)
			)
			{
				$sources[$mode] = DayPlanData::SOURCE_PENDING;
				continue;
			}

			$sources[$mode] = $isStraight ? PlanInput::SOURCE_STRAIGHT : PlanInput::SOURCE_ROADS;
			$travels[$mode] = $isStraight
				? new StraightTravelTimes($places, $byRoads ? $reserve : 0.0, $mode)
				: new RoadTravelTimes($result['matrix'] ?? new StoredMatrix([], [], []), $reserve)
			;
		}
		$source = match (true)
		{
			in_array(DayPlanData::SOURCE_PENDING, $sources, true) => DayPlanData::SOURCE_PENDING,
			in_array(PlanInput::SOURCE_STRAIGHT, $sources, true) => PlanInput::SOURCE_STRAIGHT,
			default => PlanInput::SOURCE_ROADS,
		};
		$straightReason = $reasons === [] ? null : reset($reasons);
		if ($travels === [])
		{
			return new DayPlanData(
				null, $source, $facts, $planned, $fixes, $snapshots, $planTimes, $settings['version'],
				roadInputs: $roadInputs,
			);
		}

		$drivers = $this->driverInputs(
			$date, $offset, $notBefore, $dispatcherZone, $currentInstant,
			$rows, $facts, $settings, $starts,
			array_filter($modes, static fn (string $mode): bool => isset($travels[$mode])),
		);
		$cacheRoutePlans = $cacheRunId !== null
			&& (!$byRoads || ($deadlineSeconds > 0 && $source === PlanInput::SOURCE_ROADS));
		$straightVersion = $cacheRoutePlans && !$byRoads ? 'straight-' . hash('sha256', serialize($places)) : null;
		$cacheVersions = [];
		foreach ($drivers as &$driver)
		{
			$mode = $driver['mode'];
			$travelVersion = $straightVersion ?? $matrices[$mode]['version'] ?? null;
			if ($cacheRoutePlans && $travelVersion !== null)
			{
				$cacheVersions[$driver['driverId']] = $this->driverPlanVersion($driver, $reserve) . $travelVersion;
			}
			$driver['source'] = $sources[$mode];
			$driver['straightReason'] = $reasons[$mode] ?? null;
			$driver['travel'] = $travels[$mode];
			$matrix = $matrices[$mode]['matrix'] ?? null;
			if ($driver['source'] !== PlanInput::SOURCE_ROADS || $matrix === null)
			{
				continue;
			}

			$driver['stops'] = $this->withRoadAccess($driver['stops'], $matrix);
			if (
				$straightWithoutMatrix
				&& array_key_exists($driver['driverId'], $starts)
				&& $matrices[$mode]['pendingKeys'] !== []
				&& $this->startLegIsPending($driver, $matrix, $driver['travel'])
			)
			{
				$driver['source'] = PlanInput::SOURCE_STRAIGHT;
				$driver['straightReason'] = DayPlanData::STRAIGHT_OUTAGE;
				$driver['travel'] = new StraightTravelTimes($places, $reserve, $mode);
				if ($source !== DayPlanData::SOURCE_PENDING)
				{
					$source = PlanInput::SOURCE_STRAIGHT;
				}
				$straightReason ??= DayPlanData::STRAIGHT_OUTAGE;
			}
		}
		unset($driver);

		$input = new PlanInput(
			dayFrom: $params['dayFrom'] * self::SECONDS_IN_MINUTE,
			dayTo: $params['dayTo'] * self::SECONDS_IN_MINUTE,
			serviceSeconds: $params['serviceMinutes'] * self::SECONDS_IN_MINUTE,
			notBefore: $notBefore,
			travel: reset($travels),
			source: $source,
			drivers: $drivers,
		);
		$plans = $cacheRoutePlans && $cacheRunId !== null && count($cacheVersions) === count($drivers)
			? $this->cachedPlans($input, $cacheRunId, $cacheVersions)
			: null
		;

		return new DayPlanData(
			$input,
			$source,
			$facts,
			$planned,
			$fixes,
			$snapshots,
			$planTimes,
			$settings['version'],
			$straightReason,
			$roadInputs,
			readyPlans: $plans,
		);
	}

	/**
	 * @param PlanRows $rows
	 * @param PlanSettings $settings
	 * @param array<int, ?int> $starts
	 * @param array<int, string> $modes
	 * @return list<ScheduledDriver>
	 */
	private function driverInputs(
		Date $date,
		int $offset,
		?int $notBefore,
		?\DateTimeZone $dispatcherZone,
		?DateTime $currentInstant,
		array $rows,
		DayBaseFacts $facts,
		array $settings,
		array $starts,
		array $modes,
	): array
	{
		['planned' => $planned, 'snapshots' => $snapshots, 'fixes' => $fixes, 'planTimes' => $planTimes] = $rows;
		$params = $settings['params'];
		$order = new DriverGroupOrder();
		$this->schedules->prime(array_keys($rows['modes']), $date);
		$now = new \DateTimeImmutable('@' . ($currentInstant?->getTimestamp() ?? time()));
		$drivers = [];
		foreach ($modes as $driverId => $mode)
		{
			$fix = $fixes[$driverId] ?? null;
			$fixedZone = $fix['timeZone'] ?? null;
			$routeZone = $fixedZone === null ? $dispatcherZone : new \DateTimeZone($fixedZone);
			$routeNotBefore = $notBefore;
			if ($routeZone !== null && $fixedZone !== null && $fixedZone !== $dispatcherZone?->getName())
			{
				$routeNotBefore = self::notBefore($date, $now->setTimezone($routeZone));
			}
			$schedule = $this->schedules->forPlanner($driverId, $date, $offset, $this->dispatcherId, $routeZone);
			$drivers[] = [
				'mode' => $mode,
				'notBefore' => $routeNotBefore,
				'timeZone' => $routeZone?->getName(),
				'dayFrom' => $schedule['from'] ?? $params['dayFrom'] * self::SECONDS_IN_MINUTE,
				'dayTo' => $schedule['to'] ?? $fix['dayTo'] ?? $params['dayTo'] * self::SECONDS_IN_MINUTE,
				'scheduleFrom' => $schedule['from'],
				'scheduleTo' => $schedule['to'],
				'serviceSeconds' => ($settings['executors'][$driverId]['serviceMinutes'] ?? $params['serviceMinutes'])
					* self::SECONDS_IN_MINUTE,
			] + $this->driver(
				$driverId,
				$order->current($planned, $driverId),
				$date,
				$offset,
				$facts,
				$fix,
				$snapshots[$driverId] ?? [],
				$planTimes,
				$starts,
				$routeZone,
			);
		}

		return $drivers;
	}

	/** @param ScheduledDriver $driver */
	private function startLegIsPending(array $driver, StoredMatrix $matrix, TravelTimes $travel): bool
	{
		$start = $driver['start'];
		if ($driver['fixed'] !== null || $start === null)
		{
			return false;
		}

		$firstStop = null;
		foreach ($driver['stops'] as $index => $stop)
		{
			if ($stop['key'] !== null && !$stop['untimed'])
			{
				$firstStop = $stop;
				$driver['stops'] = array_slice($driver['stops'], 0, $index + 1);
				break;
			}
		}
		if ($firstStop === null)
		{
			return false;
		}

		// The planner may reach a zone base even if the visit that requires it has no road time.
		$input = new PlanInput(
			dayFrom: $driver['dayFrom'],
			dayTo: $driver['dayTo'],
			serviceSeconds: $driver['serviceSeconds'],
			notBefore: $driver['notBefore'],
			travel: $travel,
			source: PlanInput::SOURCE_ROADS,
			drivers: [$driver],
		);
		$plan = (new DayPlanner())->plan($input)[$driver['driverId']];
		$from = $start['key'];
		$destinations = [];
		foreach ($plan->bases as $base)
		{
			if ($base->kind !== BasePlan::KIND_GATE)
			{
				continue;
			}
			if ($base->beforeStopId === $firstStop['id'])
			{
				$destinations[] = $base->base['key'];
			}
			elseif ($base->at !== null)
			{
				$from = $base->base['key'];
			}
		}

		$destinations[] = $firstStop['key'];

		return $this->hasPendingLeg($matrix, $from, $destinations);
	}

	/** @param list<string> $destinations */
	private function hasPendingLeg(StoredMatrix $matrix, string $from, array $destinations): bool
	{
		$pending = false;
		foreach ($destinations as $to)
		{
			if (!$matrix->has($from) || !$matrix->has($to))
			{
				$pending = true;
			}
			elseif (!isset($matrix->seconds[$from][$to]))
			{
				return false;
			}
			$from = $to;
		}

		return $pending;
	}

	/**
	 * @param PlanRows $rows
	 * @param PlanSettings $settings
	 * @return array{source: string, plans: array<int, DriverPlan>, drivers: list<ScheduledDriver>}|null
	 */
	private function storedRoutePlans(
		int $runId,
		Date $date,
		int $offset,
		?int $notBefore,
		array $rows,
		DayBaseFacts $facts,
		array $settings,
		bool $requireCompleteMatrices,
		bool $allowPendingMatrices,
	): ?array
	{
		$places = MatrixService::placesOf($rows['stored'], $facts->bases(), $rows['snapshots']);
		if (count($places) > MatrixService::MAX_PLACES || (!$requireCompleteMatrices && $rows['modes'] === []))
		{
			return $requireCompleteMatrices ? null : ['source' => PlanInput::SOURCE_ROADS, 'plans' => [], 'drivers' => []];
		}
		if ($requireCompleteMatrices && $places === [])
		{
			return null;
		}

		$modes = $this->activeModes($rows['modes'], $settings);
		$required = $requireCompleteMatrices ? array_keys($places) : null;
		$versions = $this->matrixService->storedVersions($date, $modes, $required);
		$source = PlanInput::SOURCE_ROADS;
		if ($requireCompleteMatrices && count($versions) !== count($modes))
		{
			if (!$allowPendingMatrices)
			{
				return null;
			}
			$source = DayPlanData::SOURCE_PENDING;
			if ($versions === [])
			{
				return ['source' => $source, 'plans' => [], 'drivers' => []];
			}
		}

		$dispatcherZone = $this->dispatcherZone($offset);
		$offset = $this->dispatcherOffsetOn($date, $offset);

		$cache = new RoutePlanCache();
		$plans = array_fill_keys(array_keys($rows['modes']), null);
		/** @var array<string, array<int, array{ScheduledDriver, string, string}>> $inputsByMode */
		$inputsByMode = [];
		/** @var array<string, array<int, array{ScheduledDriver, string, string}>> $pending */
		$pending = [];
		$reserve = $settings['params']['reserve'] / self::PERCENT;
		$scheduled = $this->driverInputs(
			$date, $offset, $notBefore, $dispatcherZone, null,
			$rows, $facts, $settings, [],
			array_filter($rows['modes'], static fn (string $mode): bool => isset($versions[$mode])),
		);
		foreach ($scheduled as $driver)
		{
			$driverId = $driver['driverId'];
			$mode = $driver['mode'];
			$id = $runId . '_' . $driverId;
			$driverVersion = $this->driverPlanVersion($driver, $reserve);
			$inputsByMode[$mode][$driverId] = [$driver, $id, $driverVersion];
			$plan = $cache->get($id, $driverVersion . $versions[$mode], $driver['notBefore']);
			if ($plan !== null)
			{
				$plans[$driverId] = $plan;
			}
			else
			{
				$pending[$mode][$driverId] = [$driver, $id, $driverVersion];
			}
		}

		$planner = new DayPlanner();
		foreach ($pending as $mode => $drivers)
		{
			$stored = $this->matrixForDrivers(
				$date, $mode, $rows, $facts, array_keys($drivers), $requireCompleteMatrices,
			);
			if (($stored['version'] ?? null) !== $versions[$mode] && count($drivers) < count($inputsByMode[$mode]))
			{
				// The matrix changed during the read. Use one version for the whole profile.
				$drivers = $inputsByMode[$mode];
				foreach (array_keys($drivers) as $driverId)
				{
					$plans[$driverId] = null;
				}
				$stored = $this->matrixForDrivers(
					$date, $mode, $rows, $facts, array_keys($drivers), $requireCompleteMatrices,
				);
			}
			if ($stored === null || $stored['matrix'] === null)
			{
				if ($requireCompleteMatrices)
				{
					return null;
				}

				continue;
			}
			$matrix = $stored['matrix'];
			$travel = new RoadTravelTimes($matrix, $reserve);
			foreach ($drivers as $driverId => [$driver, $id, $driverVersion])
			{
				$driver['stops'] = $this->withRoadAccess($driver['stops'], $matrix);
				$input = new PlanInput(
					$driver['dayFrom'], $driver['dayTo'], $driver['serviceSeconds'], $driver['notBefore'],
					$travel, PlanInput::SOURCE_ROADS, [$driver],
				);
				$planned = $planner->reusablePlan($input, $driver);
				$cache->put($id, $driverVersion . $stored['version'], $planned);
				$plans[$driverId] = $planned['plan'];
			}
		}

		return ['source' => $source, 'plans' => array_filter($plans), 'drivers' => $scheduled];
	}

	/** @param ScheduledDriver $driver */
	private function driverPlanVersion(array $driver, float $reserve): string
	{
		return hash('sha256', serialize([$reserve, array_diff_key($driver, ['notBefore' => true])]));
	}

	/**
	 * @param array<int, string> $versions
	 * @return array<int, DriverPlan>
	 */
	private function cachedPlans(PlanInput $input, int $runId, array $versions): array
	{
		$cache = new RoutePlanCache();
		$planner = new DayPlanner();
		$plans = [];
		foreach ($input->drivers as $driver)
		{
			$driverId = $driver['driverId'];
			$id = $runId . '_' . $driverId;
			$version = $versions[$driverId];
			$notBefore = array_key_exists('notBefore', $driver) ? $driver['notBefore'] : $input->notBefore;
			$plan = $cache->get($id, $version, $notBefore);
			if ($plan === null)
			{
				$calculated = $planner->reusablePlan($input, $driver);
				$cache->put($id, $version, $calculated);
				$plan = $calculated['plan'];
			}
			$plans[$driverId] = $plan;
		}

		return $plans;
	}

	/**
	 * @param PlanRows $rows
	 * @param list<int> $driverIds
	 * @return array{matrix: ?StoredMatrix, version: string}|null
	 */
	private function matrixForDrivers(
		Date $date,
		string $mode,
		array $rows,
		DayBaseFacts $facts,
		array $driverIds,
		bool $requireComplete = false,
	): ?array
	{
		$wanted = array_fill_keys($driverIds, true);
		$stops = array_filter($rows['planned'], static fn (array $stop): bool => isset($wanted[$stop['driverId']]));
		$places = MatrixService::placesOf($stops, $facts->bases(), array_intersect_key($rows['snapshots'], $wanted));

		$stored = $this->matrixService->storedForPlaces($date, $mode, array_keys($places));
		if ($requireComplete && array_diff_key($places, $stored['matrix']->places ?? []) !== [])
		{
			return null;
		}

		return $stored;
	}

	/**
	 * @param list<PlanStop> $stops
	 * @return list<PlanStop>
	 */
	private function withRoadAccess(array $stops, StoredMatrix $matrix): array
	{
		foreach ($stops as &$stop)
		{
			$stop['untimed'] = $stop['key'] !== null && $matrix->isFarFromRoad($stop['key']);
		}
		unset($stop);

		return $stops;
	}

	/**
	 * @param array<int, string> $modes
	 * @param PlanSettings $settings
	 * @return list<string>
	 */
	private function activeModes(array $modes, array $settings): array
	{
		return array_values(array_unique($modes)) ?: [$settings['mode']];
	}

	/**
	 * @param array<string, array{float, float}> $places
	 * @param list<string> $activeModes
	 * @param array<string, StoredMatrix>|null $storedMatrices
	 * @return array<string, Ensured>
	 */
	private function matrices(
		Date $date,
		array $places,
		array $activeModes,
		int $deadlineSeconds,
		?array $storedMatrices,
		bool $retryRoads,
	): array
	{
		if ($storedMatrices === null)
		{
			return $this->matrixService->ensureForModes($date, $places, $activeModes, $deadlineSeconds, $retryRoads);
		}

		$matrices = [];
		foreach ($activeModes as $mode)
		{
			$matrices[$mode] = $this->matrixService->fromStored($storedMatrices[$mode] ?? null, $places);
		}

		return $matrices;
	}

	public function baseFactsStamp(): string
	{
		return $this->routeBaseFacts->stamp();
	}

	private function dispatcherOffsetOn(Date $date, int $offset): int
	{
		return $this->dispatcherId === null
			? $offset
			: (int)\CTimeZone::GetOffset($this->dispatcherId, false, DateTime::createFromTimestamp($date->getTimestamp()));
	}

	protected function dispatcherZone(int $offset): ?\DateTimeZone
	{
		return $this->dispatcherId === null ? null : $this->schedules->plannerTimeZone($this->dispatcherId, $offset);
	}

	/**
	 * @param list<int> $driverIds
	 * @param array<int, RouteFix> $fixes
	 * @param array{mode: string, executors: array<int, array{mode?: string, serviceMinutes?: int}>} $settings
	 * @return array<int, string>
	 */
	private function driverModes(array $driverIds, array $fixes, array $settings): array
	{
		$modes = [];
		foreach ($driverIds as $driverId)
		{
			$modes[$driverId] = isset($fixes[$driverId])
				? ($fixes[$driverId]['mode'] ?? 'car')
				: ($settings['executors'][$driverId]['mode'] ?? $settings['mode'])
			;
		}

		return $modes;
	}

	/**
	 * The moment the plan of the date starts not earlier than: now in seconds from midnight today, none for another
	 * date.
	 *
	 * @param DateTime $now now in the time zone of the user
	 */
	public static function notBefore(Date $date, DateTime|\DateTimeImmutable $now): ?int
	{
		if ($date->format(self::DATE_FORMAT) !== $now->format(self::DATE_FORMAT))
		{
			return null;
		}

		return (int)$now->format('G') * self::SECONDS_IN_HOUR
			+ (int)$now->format('i') * self::SECONDS_IN_MINUTE
			+ (int)$now->format('s')
		;
	}

	/**
	 * The fixation of an issued route: its departure, end, way, km and the rows of its bases as they were issued.
	 *
	 * @param RouteFix $fix
	 * @param list<RouteBaseRow> $rows
	 * @return PlanFixed
	 */
	public static function fixedOf(array $fix, array $rows): array
	{
		return [
			'start' => $fix['start'],
			'dayTo' => $fix['dayTo'] ?? null,
			'end' => $fix['end'],
			'travelSeconds' => $fix['travelSeconds'],
			'meters' => $fix['meters'],
			'bases' => array_map(
				static fn (array $row): array => [
					'kind' => $row['kind'],
					'base' => self::snapshotBase($row),
					'beforeStopId' => $row['beforeStopId'],
					'at' => $row['planAt'],
				],
				$rows,
			),
		];
	}

	/**
	 * A base of the snapshot of an issued route at the place it was issued with.
	 *
	 * @param RouteBaseRow $row
	 * @return PlanBase
	 */
	public static function snapshotBase(array $row): array
	{
		return [
			'id' => $row['baseId'],
			'key' => PlaceKey::of($row['latitude'], $row['longitude']),
			'finish' => $row['mode']->isFinish(),
		];
	}

	/**
	 * @param list<StoredStop> $stops in the order of the group of the driver
	 * @param RouteFix|null $fix
	 * @param list<RouteBaseRow> $rows
	 * @param array<int, PlanTimes> $planTimes
	 * @param array<int, ?int> $starts
	 * @return PlanDriver
	 */
	private function driver(
		int $driverId,
		array $stops,
		Date $date,
		int $offset,
		DayBaseFacts $facts,
		?array $fix,
		array $rows,
		array $planTimes,
		array $starts,
		?\DateTimeZone $routeZone,
	): array
	{
		$fixed = $fix === null ? null : self::fixedOf($fix, $rows);
		if ($fixed !== null)
		{
			$start = null;
			foreach ($fixed['bases'] as $row)
			{
				$start = $row['kind'] === BasePlan::KIND_START ? $row['base'] : $start;
			}
		}
		elseif (array_key_exists($driverId, $starts))
		{
			$baseId = $starts[$driverId];
			$base = $baseId === null ? null : ($facts->bases()[$baseId] ?? null);
			$start = $baseId === null ? $facts->start($driverId) : ($base === null ? null : BaseRules::planBase($base));
		}
		else
		{
			$hasUnissued = in_array(null, array_column($stops, 'issueId'), true);
			$start = $hasUnissued ? $facts->start($driverId) : null;
		}

		$planStops = [];
		foreach ($stops as $index => $stop)
		{
			$planStops[] = $this->stop(
				$stop,
				$index + 1,
				$date,
				$offset,
				$fixed !== null ? ($planTimes[$stop['id']] ?? null) : null,
				$facts->stopBases($stop['id'], $driverId),
				$routeZone,
			);
		}

		return ['driverId' => $driverId, 'start' => $start, 'fixed' => $fixed, 'stops' => $planStops];
	}

	/**
	 * @param StoredStop $stop
	 * @param int $number the number of the stop in the group of its driver
	 * @param PlanTimes|null $times the times its issue fixed
	 * @param list<?PlanBase> $bases
	 * @return PlanStop
	 */
	private function stop(
		array $stop,
		int $number,
		Date $date,
		int $offset,
		?array $times,
		array $bases,
		?\DateTimeZone $routeZone,
	): array
	{
		$key = $stop['latitude'] === null || $stop['longitude'] === null
			? null
			: PlaceKey::of($stop['latitude'], $stop['longitude'])
		;
		$isIssued = $stop['issueId'] !== null;
		// A stop moved since its issue plans anew, and every one after it with it (Р40)
		$isKept = $isIssued && $times !== null && $stop['issuedNumber'] === $number;

		return [
			'id' => $stop['id'],
			'key' => $key,
			'from' => $stop['windowFrom'] === null ? null : $stop['windowFrom'] * self::SECONDS_IN_MINUTE,
			'to' => $stop['windowTo'] === null ? null : $stop['windowTo'] * self::SECONDS_IN_MINUTE,
			'serviceSeconds' => $stop['serviceMinutes'] === null
				? null
				: $stop['serviceMinutes'] * self::SECONDS_IN_MINUTE
			,
			'issued' => $isIssued,
			'issuing' => $stop['issueId'] === self::CURRENT_ISSUE_ID,
			'issuedNumber' => $stop['issuedNumber'],
			'issuedAt' => $isIssued && $stop['issuedAt'] !== null
				? ($routeZone === null
					? $stop['issuedAt']->getTimestamp() + $offset - $date->getTimestamp()
					: RouteClock::secondsInZone($date, $stop['issuedAt'], $routeZone))
				: null
			,
			'fixedArrival' => $isKept ? $times['arrival'] : null,
			'fixedDeparture' => $isKept ? $times['departure'] : null,
			'untimed' => false,
			'bases' => $bases,
		];
	}
}
