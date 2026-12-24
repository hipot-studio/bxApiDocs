<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Timeman\ExecutorScheduleService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteBaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteFixRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopExclusionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ActivitySync;
use Bitrix\StaffTrack\Internal\Service\Delivery\ActivitySyncPlan;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryAnalytics;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\DayParams;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\DistributionGoal;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\DistributionInputReader;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\DistributionPlan;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\DistributionScope;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\DriverDays;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\EvenGoal;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\FewerCarsGoal;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\OnTimeGoal;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\RouteTimeline;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\TimingReason;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverColors;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayBaseFacts;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanInputReader;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\MatrixService;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\PlaceKey;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RoadTravelTimes;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RouteBaseFacts;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RouteClock;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\StraightTravelTimes;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\TravelTimes;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingMode;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingModeProvider;

/**
 * "Distribute" of the shared runs of a date: the stops of the scope get the drivers the goal chooses among the
 * candidates of their points. The activities of the date are synced first, so the stops match the count of the head
 * of the runs. The plan is calculated without the lock of the runs on the stops and the zones read on the master; under
 * the lock the stops, zones, driver availability and cancelled visits are checked against the plan's inputs
 * and the plan is written in one transaction. Changed inputs make the plan be calculated once more; changed again,
 * the runs are busy. A stop of a visit the manager cancelled stays with its
 * driver, as a pinned one: a cancel takes the lock of the runs but changes no stop, so it is read again under the
 * lock. A zone is saved and deleted without the lock of the runs, so a deletion between the check and the commit is not
 * seen: when {@see DeleteZone} reads the stops of the zone before the commit, the stops keep the driver, as on a date
 * it skips as held, and are unsuitable for the next distribution.
 *
 * The goals that build routes drive every driver in his working day, today from now on, and write the
 * order of the visits of every candidate of the scope; "even" takes an order by route of its candidates back to the
 * rule of the list and keeps a manual one. The goal of a written distribution becomes the last goal of the user.
 *
 * With the routing on (design 10.3, PRD П-1, Р27) a goal by roads drives every candidate by the time of the way of
 * the date from his start base through the gates of the bases of his stops to a finish: by roads every goal is «on
 * time» or «fewer cars». The travel matrix of the date is read after the sync, so the stops the sync added get their
 * rows within the deadline of the request; the roads of the date not ready, the distribution is refused until the
 * user asks for {@see self::GOAL_STRAIGHT}. Without roads the time goals use the straight line without reserve and «even» balances the stop counts.
 *
 * Nothing is written to CRM in the request: a visit whose stop gets another driver records the event
 * `driver_assigned` of its journal in the transaction of the plan, so its copy in CRM shows the new driver and the
 * deal gets the entry of the history; a visit whose stop is left without a driver records `copy`. The user who
 * distributes is the one who gave the drivers the plan writes.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type PlanTimes from StopRepository
 * @phpstan-import-type StoredZone from ZoneRepository
 * @phpstan-import-type DistributionInput from DistributionInputReader
 * @phpstan-import-type Placement from DistributionPlan
 * @phpstan-import-type RouteBaseRow from RouteBaseRepository
 * @phpstan-import-type ExecutorOverride from DistributionSettingsRepository
 * @phpstan-import-type RouteParams from DistributionSettingsRepository
 * @phpstan-import-type RouteFix from RouteFixRepository
 * @phpstan-type Settings array{mode: string, executors: array<int, ExecutorOverride>, params: RouteParams, version: string}
 * @phpstan-type DistributionSummary array{
 *     total: int, assigned: int, unassigned: int, freeDriverIds: list<int>, unassignedReason?: string,
 * }
 * @phpstan-type DriverChange array{stopId: int, previousDriverId: int|null}
 * @phpstan-type Distribution array{
 *     summary: DistributionSummary,
 *     changes: list<DriverChange>,
 *     optimizationCandidates?: array<int, string>,
 * }
 * @phpstan-type WrittenDistribution array{distribution: Distribution, isWritten: bool}
 * @phpstan-type Place array{sort: int|null, sortSource: string|null}
 */
class Distribute
{
	public const GOAL_EVEN = 'even';
	public const GOAL_ON_TIME = 'on_time';
	public const GOAL_FEWER_CARS = 'fewer_cars';
	public const GOALS = [self::GOAL_EVEN, self::GOAL_ON_TIME, self::GOAL_FEWER_CARS];
	/**
	 * «Распределить по прямой» with the routing on (PRD Р27): «on time» by the straight line with the reserve. No goal
	 * of the window, so it is not kept as the last one.
	 */
	public const GOAL_STRAIGHT = 'straight';
	/** The stops of a date a distribution calculates in the time it is given. */
	public const MAX_STOPS = 500;

	private const CALCULATIONS = 2;
	private const DATE_FORMAT = 'Y-m-d';
	private const MINUTES_IN_HOUR = 60;
	private const PERCENT = 100;

	private readonly StopRepository $stopRepository;
	private readonly RunRepository $runRepository;
	private readonly ZoneRepository $zoneRepository;
	private ?ExecutorScheduleService $scheduleService = null;

	public function __construct(
		protected readonly int $userId,
		private readonly bool $collectOptimizationCandidates = false,
	)
	{
		$this->stopRepository = new StopRepository();
		$this->runRepository = new RunRepository();
		$this->zoneRepository = new ZoneRepository();
	}

	/**
	 * Distributes the stops of the scope of the shared runs among the drivers of the zones of their points.
	 *
	 * @param string $goal one of {@see self::GOALS}; with the routing on also {@see self::GOAL_STRAIGHT}
	 * @param string $scope {@see DistributionScope::NEW} or {@see DistributionScope::ALL}
	 * @param array<mixed> $stopIds the selected stops without a driver; empty distributes the scope of the whole date
	 * @return Result data `runId`; `summary` — the stops of the scope, those given a driver and those left without
	 *     one, and the candidates of the scope left without stops; `changes` — the stops of the scope given another
	 *     driver, with the driver they had
	 */
	public function execute(int $runId, string $goal, string $scope, array $stopIds = []): Result
	{
		$result = new Result();

		$mode = $this->routingMode();
		$isStraight = $goal === self::GOAL_STRAIGHT;
		if (!in_array($goal, self::GOALS, true) && !$isStraight)
		{
			return $result->addError($this->fieldError('goal'));
		}

		if ($scope !== DistributionScope::NEW && $scope !== DistributionScope::ALL)
		{
			return $result->addError($this->fieldError('scope'));
		}

		$selectedStopIds = $this->positiveIds($stopIds);
		if ($stopIds !== [] && $selectedStopIds === [])
		{
			return $result->addError($this->fieldError('stopIds'));
		}

		$run = $this->runRepository->get($runId);
		if ($run === null || $run['authorId'] !== RunRepository::SHARED_AUTHOR_ID)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		if ($run['date']->format(self::DATE_FORMAT) < $this->today()->format(self::DATE_FORMAT))
		{
			return $result->addError(new Error('The date is past', DeliveryErrorCode::DATE_PAST));
		}

		if ($this->stopRepository->countByRun($runId) > self::MAX_STOPS)
		{
			return $result->addError($this->tooManyStops());
		}

		$synced = $selectedStopIds === []
			? $this->syncActivities($runId, $run['date'])
			: $this->activitySync()->syncSelectedStops($runId, $run['date'], $selectedStopIds)
		;
		if ($synced === null)
		{
			return $result->addError($this->fieldError('stopIds'));
		}

		if (!$synced)
		{
			return $result->addError($this->busy());
		}

		$settings = $this->settings();
		$snapshot = $settings->executorSettingsSnapshot();
		$deadline = microtime(true) + MatrixService::DEADLINE_SECONDS;
		$isSelection = $selectedStopIds !== [];
		$routeBases = $goal === self::GOAL_EVEN && $mode !== RoutingMode::Roads ? null : $this->routeBaseFacts();
		$written = $this->distributeSynced(
			$runId,
			$run['date'],
			fn (array $input, array $scopeStops, ?DayBaseFacts $facts): DistributionGoal|Error => $this->goalOf(
				$goal, $mode, $runId, $run['date'], $input, $scopeStops, $snapshot, $isSelection, $deadline, $facts,
			),
			$scope,
			$selectedStopIds,
			$settings,
			$snapshot['version'],
			$routeBases,
			$this->collectOptimizationCandidates && $scope === DistributionScope::NEW && !$isSelection
				&& $mode === RoutingMode::Roads && !$isStraight,
		);
		if ($written instanceof Error)
		{
			return $result->addError($written);
		}

		if ($written['isWritten'])
		{
			RunChangeNotifier::getInstance()->addDates($run['date']);
		}

		$distribution = $written['distribution'];

		if (!$isStraight)
		{
			$this->settings()->saveLastGoal($this->userId, $goal);
		}
		$this->analytics()->distributed(
			$this->userId,
			$goal,
			$scope,
			$distribution['summary']['total'],
			$distribution['summary']['assigned'],
		);

		if (isset($distribution['summary']['unassignedReason']) && !$this->executorSchedules()->canViewPlannedHours())
		{
			unset($distribution['summary']['unassignedReason']);
		}

		if (!empty($distribution['optimizationCandidates']))
		{
			$distribution['date'] = $run['date'];
		}

		return $result->setData(['runId' => $runId] + $distribution);
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runRepository->lock($runId);
	}

	protected function unlockRuns(int $runId): void
	{
		$this->runRepository->unlock($runId);
	}

	/**
	 * @return bool false when another operation held the runs of the date and the activities were not synced
	 */
	protected function syncActivities(int $runId, Date $date): bool
	{
		return $this->activitySync()->sync($runId, $date);
	}

	private function activitySync(): ActivitySync
	{
		return new ActivitySync(
			$this->activitySource(),
			$this->runRepository,
			$this->stopRepository,
			new StopExclusionRepository(),
		);
	}

	/**
	 * @return DistributionInput
	 */
	protected function readInput(int $runId, Date $date): array
	{
		return $this->distributionInputReader($this->executorSchedules())->read($runId, $date);
	}

	protected function distributionInputReader(ExecutorScheduleService $schedules): DistributionInputReader
	{
		return new DistributionInputReader(
			$this->activitySource(),
			schedules: $schedules,
			dispatcherId: $this->userId,
		);
	}

	protected function executorSchedules(): ExecutorScheduleService
	{
		return $this->scheduleService ??= $this->newExecutorSchedules();
	}

	protected function newExecutorSchedules(): ExecutorScheduleService
	{
		return new ExecutorScheduleService(useCachedSchedules: false);
	}

	protected function activitySource(): DeliveryActivitySource
	{
		return DeliveryActivitySourceFactory::create();
	}

	protected function visitJournal(): VisitJournal
	{
		return new VisitJournal();
	}

	protected function analytics(): DeliveryAnalytics
	{
		return new DeliveryAnalytics();
	}

	protected function settings(): DistributionSettingsRepository
	{
		return new DistributionSettingsRepository();
	}

	protected function routingMode(): RoutingMode
	{
		return (new RoutingModeProvider())->mode();
	}

	protected function isTimemanInstalled(): bool
	{
		return ModuleManager::isModuleInstalled('timeman');
	}

	/**
	 * The time of the way by roads of the date: its stored matrix, the rows of the places it does not have yet asked
	 * within the deadline of the request (PRD Д-8).
	 *
	 * @param array<string, array{float, float}> $places [latitude, longitude] by the key of the place
	 * @param list<string> $modes
	 * @return array<string, TravelTimes>|null null while a required profile lacks road times
	 */
	protected function travelTimes(
		Date $date,
		array $places,
		array $modes,
		float $reserve,
		int $deadlineSeconds,
	): ?array
	{
		$travels = [];
		foreach ($this->matrixService()->ensureForModes($date, $places, $modes, $deadlineSeconds) as $mode => $result)
		{
			if ($result['straight'] || $result['pendingKeys'] !== [] || $result['matrix'] === null)
			{
				return null;
			}
			$travels[$mode] = new RoadTravelTimes($result['matrix'], $reserve);
		}

		return $travels;
	}

	/**
	 * Only with the routing on.
	 */
	protected function matrixService(): MatrixService
	{
		return new MatrixService();
	}

	/**
	 * Only with the routing on.
	 */
	protected function routeBaseFacts(): RouteBaseFacts
	{
		return new RouteBaseFacts();
	}

	/**
	 * Now in the time zone of the user.
	 */
	protected function now(): DateTime
	{
		return DateTime::createFromTimestamp(time() + $this->clockOffset());
	}

	protected function clockOffset(): int
	{
		return (int)\CTimeZone::GetOffset($this->userId);
	}

	/**
	 * Today in the time zone of the user.
	 */
	protected function today(): Date
	{
		return new Date($this->now()->format(self::DATE_FORMAT), self::DATE_FORMAT);
	}

	/**
	 * @param \Closure(DistributionInput, list<StoredStop>, ?DayBaseFacts): (DistributionGoal|Error) $goalOf
	 * @param list<int> $selectedStopIds
	 * @return WrittenDistribution|Error
	 */
	private function distributeSynced(
		int $runId,
		Date $date,
		\Closure $goalOf,
		string $scope,
		array $selectedStopIds,
		DistributionSettingsRepository $settings,
		string $version,
		?RouteBaseFacts $routeBases,
		bool $collectOptimizationCandidates,
	): array|Error
	{
		for ($calculation = 0; $calculation < self::CALCULATIONS; $calculation++)
		{
			$this->scheduleService = null;
			$this->useMasterOnly(true);
			try
			{
				$fingerprint = $this->stopRepository->fingerprint($runId);
				$input = $this->readInput($runId, $date);
				if (count($input['stops']) > self::MAX_STOPS)
				{
					return $this->tooManyStops();
				}
				if (
					$selectedStopIds !== []
					&& array_intersect($selectedStopIds, array_column($input['stops'], 'id')) === []
				)
				{
					return $this->fieldError('stopIds');
				}

				$eligibleStops = DayPlanInputReader::withoutUnavailableUnassignedStops(
					$input['stops'],
					$input['inactiveActivityIds'],
				);
				$facts = $routeBases?->ofDay($eligibleStops, $input['zones']);
			}
			finally
			{
				$this->useMasterOnly(false);
			}
			$unavailableActivityIds = $selectedStopIds === []
				? $input['deletedActivityIds']
				: $input['unavailableOnDateActivityIds']
			;
			$split = (new DistributionScope())->split(
				$eligibleStops,
				$unavailableActivityIds,
				$input['pool'],
				$scope,
				$selectedStopIds,
			);
			$goal = $goalOf(['stops' => $eligibleStops] + $input, $split['scope'], $facts);
			if ($goal instanceof Error)
			{
				return $goal;
			}

			$plan = $goal->place($split['scope'], $split['fixed'], $input['pool']);

			if (!$this->lockRuns($runId))
			{
				return $this->busy();
			}

			$this->useMasterOnly(true);
			try
			{
				if (
					$this->stopRepository->fingerprint($runId) === $fingerprint
					&& ($selectedStopIds === []
						? $this->wholeActivityScopeIsCurrent($input, $eligibleStops)
						: $this->selectionIsCurrent($date, $input, $split['scope']))
				)
				{
					$drivers = $this->distributionInputReader($this->newExecutorSchedules());
					if ($drivers->readDriverFacts($input['zones'], $date) !== $input['driverFacts'])
					{
						continue;
					}
					$usesOnlyPortalHours = $this->usesOnlyPortalHours($runId, $input);

					if (!$settings->lock())
					{
						return $this->busy();
					}

					try
					{
						if (hash('sha256', $settings->settingsStamp()) !== $version)
						{
							return $this->busy();
						}
						$inputsMatch = $facts === null
							? $this->zonesOfPlan($this->zoneRepository->listAll()) === $this->zonesOfPlan($input['zones'])
							: $routeBases?->stamp() === $facts->stamp
						;
						if (!$inputsMatch)
						{
							continue;
						}

						return $this->write(
							$runId,
							$date,
							$input['stops'],
							$split['scope'],
							$plan,
							$selectedStopIds !== [],
							$usesOnlyPortalHours,
							$collectOptimizationCandidates,
						);
					}
					finally
					{
						$settings->unlock();
					}
				}
			}
			finally
			{
				$this->useMasterOnly(false);
				$this->unlockRuns($runId);
			}
		}

		return $this->busy();
	}

	/** @param DistributionInput $input */
	private function usesOnlyPortalHours(int $runId, array $input): bool
	{
		if (
			$this->isTimemanInstalled()
			|| $input['driverFacts']['windows'] !== []
			|| $input['driverFacts']['scheduleUnavailable'] !== []
		)
		{
			return false;
		}

		// An issued route can still contain times calculated from a schedule before Timeman was removed.
		foreach ($input['stops'] as $stop)
		{
			if ($stop['issueId'] !== null)
			{
				return false;
			}
		}

		return (new RouteFixRepository())->listByRun($runId) === [];
	}

	/**
	 * @param array<mixed> $ids
	 * @return list<int>
	 */
	private function positiveIds(array $ids): array
	{
		$positive = [];
		foreach ($ids as $value)
		{
			if (!is_int($value) && !is_string($value))
			{
				continue;
			}

			$id = (int)$value;
			if ($id > 0 && (is_int($value) || (string)$id === $value))
			{
				$positive[$id] = true;
			}
		}

		return array_keys($positive);
	}

	/**
	 * @param DistributionInput $input
	 * @param list<StoredStop> $scope
	 */
	private function selectionIsCurrent(Date $date, array $input, array $scope): bool
	{
		$activityIds = DistributionInputReader::activityIdsOf($input['stops']);
		if ($activityIds === [])
		{
			return true;
		}

		$activities = $this->activitySource()->getByIds(array_keys($activityIds));
		$activityScope = DistributionInputReader::activityScope($date, $activityIds, $activities);
		if (
			$activityScope['cancelledActivityIds'] !== $input['cancelledActivityIds']
			|| $activityScope['unavailableOnDateActivityIds'] !== $input['unavailableOnDateActivityIds']
			|| $activityScope['inactiveActivityIds'] !== $input['inactiveActivityIds']
		)
		{
			return false;
		}

		$plan = new ActivitySyncPlan();
		foreach ($scope as $stop)
		{
			$visitId = $stop['visitId'];
			if (
				$visitId !== null
				&& (!isset($activities[$visitId]) || !$plan->isSameSnapshot($stop, $activities[$visitId]))
			)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * What of the zones the candidates of the points depend on: the zones with their parts and their drivers in
	 * order. A zone renamed or recolored gives the same plan.
	 *
	 * @param list<StoredZone> $zones
	 * @return list<array{int, array, array<string, float>, list<int>}>
	 */
	private function zonesOfPlan(array $zones): array
	{
		return array_map(
			static fn (array $zone): array => [$zone['id'], $zone['parts'], $zone['bbox'], $zone['driverIds']],
			$zones,
		);
	}

	/**
	 * @param DistributionInput $input
	 * @param list<StoredStop> $eligibleStops
	 */
	private function wholeActivityScopeIsCurrent(array $input, array $eligibleStops): bool
	{
		$activityIds = DistributionInputReader::activityIdsOf($input['stops']);
		if ($activityIds === [])
		{
			return true;
		}

		$cancelledIds = [];
		$inactiveIds = $activityIds;
		foreach ($this->activitySource()->activityStatesByIds(array_keys($activityIds)) as $activityId => $state)
		{
			if ($state['isCancelled'] ?? false)
			{
				$cancelledIds[$activityId] = true;
			}
			elseif (!$state['isActivityDeleted'])
			{
				unset($inactiveIds[$activityId]);
			}
		}

		ksort($cancelledIds);

		return $cancelledIds === $input['cancelledActivityIds']
			&& $eligibleStops === DayPlanInputReader::withoutUnavailableUnassignedStops($input['stops'], $inactiveIds);
	}

	/**
	 * Writes the placements that differ from the stops and the orders of the visits that differ from the ones the
	 * drivers have, in one transaction.
	 *
	 * @param list<StoredStop> $stops every stop of the runs, as the plan was calculated on them
	 * @param list<StoredStop> $scope
	 * @return WrittenDistribution
	 */
	private function write(
		int $runId,
		Date $date,
		array $stops,
		array $scope,
		DistributionPlan $plan,
		bool $isSelection,
		bool $usesOnlyPortalHours,
		bool $collectOptimizationCandidates,
	): array
	{
		$changed = [];
		$changes = [];
		$copiedVisitIds = [];
		$assignedVisitIds = [];
		$assigned = 0;
		foreach ($scope as $stop)
		{
			$placement = $plan->placements[$stop['id']];
			if ($usesOnlyPortalHours)
			{
				$placement['reasonCode'] = TimingReason::fromPortalHours($placement['reasonCode']);
			}
			if ($placement['driverId'] !== null)
			{
				$assigned++;
			}

			if (!$this->differs($stop, $placement))
			{
				continue;
			}

			$changed[$stop['id']] = $placement;
			if ($stop['driverId'] !== $placement['driverId'])
			{
				$changes[] = ['stopId' => $stop['id'], 'previousDriverId' => $stop['driverId']];
				if ($stop['visitId'] !== null && $placement['driverId'] !== null)
				{
					$assignedVisitIds[$placement['driverId']][] = $stop['visitId'];
				}
				elseif ($stop['visitId'] !== null)
				{
					$copiedVisitIds[] = $stop['visitId'];
				}
			}
		}

		$placesByDriver = $this->placesByDriverAfter($stops, $changed);
		$routes = $plan->routes;
		$routeOffsets = $plan->routeOffsets;
		$resetDriverIds = $plan->resetRouteDriverIds;
		if ($isSelection)
		{
			$routes = array_filter($routes);
			$resetDriverIds = [];
			foreach (array_keys($routes) as $driverId)
			{
				// Keep positions even for stops that the distribution input excluded.
				$routeOffsets[$driverId] = (int)max([
					$routeOffsets[$driverId] ?? 0,
					...array_column($placesByDriver[$driverId] ?? [], 'sort'),
				]);
			}
		}

		$routes = array_filter(
			$routes,
			fn (array $stopIds, int $driverId): bool => $this->routeDiffers(
				$stopIds,
				$placesByDriver[$driverId] ?? [],
				$routeOffsets[$driverId] ?? 0,
			),
			ARRAY_FILTER_USE_BOTH,
		);
		$resetDriverIds = array_values(array_filter(
			$resetDriverIds,
			fn (int $driverId): bool => $this->hasRouteOrder($placesByDriver[$driverId] ?? []),
		));

		$isWritten = $changed !== [] || $routes !== [] || $resetDriverIds !== [];
		if ($isWritten)
		{
			$this->writeChanged(
				$runId,
				$date,
				$changed,
				$routes,
				$resetDriverIds,
				$routeOffsets,
				$copiedVisitIds,
				$assignedVisitIds,
			);
		}

		$unassigned = count($scope) - $assigned;
		$summary = [
			'total' => count($scope),
			'assigned' => $assigned,
			'unassigned' => $unassigned,
			'freeDriverIds' => $plan->freeDriverIds,
		];
		if ($unassigned > 0 && count($plan->shiftOverflowStopIds) === $unassigned)
		{
			$summary['unassignedReason'] = OnTimeGoal::REASON_DAY_OVERFLOW;
		}

		$distribution = ['summary' => $summary, 'changes' => $changes];
		if ($collectOptimizationCandidates && $isWritten)
		{
			$drivers = array_fill_keys(array_keys($routes), true);
			foreach ($changes as $change)
			{
				$previous = $change['previousDriverId'];
				$assigned = $changed[$change['stopId']]['driverId'];
				if ($previous !== null)
				{
					$drivers[$previous] = true;
				}
				if ($assigned !== null)
				{
					$drivers[$assigned] = true;
				}
			}
			try
			{
				$distribution['optimizationCandidates'] = $this->stopRepository->optimizationCandidateFingerprints(
					$runId,
					array_keys($drivers),
				);
			}
			catch (\Throwable $exception)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			}
		}

		return [
			'distribution' => $distribution,
			'isWritten' => $isWritten,
		];
	}

	/**
	 * @param array<int, Placement> $placements
	 * @param array<int, list<int>> $routes the stops that are not issued in the order of the visits, by driver
	 * @param list<int> $resetDriverIds the drivers whose order by route goes back to the rule of the list
	 * @param array<int, int> $routeOffsets
	 * @param list<int> $copiedVisitIds the visits whose stops are left without a driver
	 * @param array<int, list<int>> $assignedVisitIds the visits whose stops get another driver, by the driver
	 */
	private function writeChanged(
		int $runId,
		Date $date,
		array $placements,
		array $routes,
		array $resetDriverIds,
		array $routeOffsets,
		array $copiedVisitIds,
		array $assignedVisitIds,
	): void
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			if ($placements !== [])
			{
				$this->stopRepository->applyPlacements($runId, $placements, $this->userId);
			}

			// The copy of the visit in CRM shows no driver; a driver taken off is not an entry of the history.
			$this->visitJournal()->recordMany($copiedVisitIds, VisitJournal::TYPE_COPY, [], $this->userId);
			// The stops are read under the lock of the runs and checked by the fingerprint: every placement is written.
			foreach ($assignedVisitIds as $driverId => $visitIds)
			{
				$this->visitJournal()->recordMany(
					$visitIds,
					VisitJournal::TYPE_DRIVER_ASSIGNED,
					['driverId' => $driverId],
					$this->userId,
				);
			}

			foreach ($routes as $driverId => $stopIds)
			{
				$this->stopRepository->setRouteOrder($runId, $driverId, $stopIds, $routeOffsets[$driverId] ?? 0);
			}

			if ($resetDriverIds !== [])
			{
				$this->stopRepository->clearRouteOrder($runId, $resetDriverIds);
			}

			$isColorGiven = (new DriverColors())->keepFor($date, array_column($placements, 'driverId'));
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		// The new color of a driver shows on the other dates of the driver too
		if ($isColorGiven)
		{
			RunChangeNotifier::getInstance()->addAllDates();
		}
	}

	/**
	 * The places of the stops that are not issued once the placements are written: a stop that goes to another driver
	 * loses its place, as {@see StopRepository::applyPlacements()} writes it.
	 *
	 * @param list<StoredStop> $stops
	 * @param array<int, Placement> $placements the placements to write, by stop
	 * @return array<int, array<int, Place>> by driver and stop
	 */
	private function placesByDriverAfter(array $stops, array $placements): array
	{
		$placesByDriver = [];
		foreach ($stops as $stop)
		{
			if ($stop['issueId'] !== null)
			{
				continue;
			}

			$place = ['sort' => $stop['sort'], 'sortSource' => $stop['sortSource']];
			$driverId = isset($placements[$stop['id']]) ? $placements[$stop['id']]['driverId'] : $stop['driverId'];
			if ($driverId !== $stop['driverId'])
			{
				$place = ['sort' => null, 'sortSource' => null];
			}

			if ($driverId !== null)
			{
				$placesByDriver[$driverId][$stop['id']] = $place;
			}
		}

		return $placesByDriver;
	}

	/**
	 * Whether the route differs from the places the stops of the driver that are not issued have: the stops of the
	 * route go 1…k by route, the other ones have no place.
	 *
	 * @param list<int> $stopIds
	 * @param array<int, Place> $places the places of the stops of the driver, by stop
	 */
	private function routeDiffers(array $stopIds, array $places, int $offset): bool
	{
		$listed = [];
		foreach ($stopIds as $index => $stopId)
		{
			$listed[$stopId] = true;
			$place = $places[$stopId] ?? null;
			if (
				$place === null
				|| $place['sort'] !== $offset + $index + 1
				|| $place['sortSource'] !== StopRepository::SORT_SOURCE_ROUTE
			)
			{
				return true;
			}
		}

		foreach ($places as $stopId => $place)
		{
			if (!isset($listed[$stopId]) && $place['sort'] !== null && ($offset === 0 || $place['sort'] > $offset))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<int, Place> $places the places of the stops of the driver, by stop
	 */
	private function hasRouteOrder(array $places): bool
	{
		foreach ($places as $place)
		{
			if ($place['sortSource'] === StopRepository::SORT_SOURCE_ROUTE)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param StoredStop $stop
	 * @param Placement $placement
	 */
	private function differs(array $stop, array $placement): bool
	{
		return
			$stop['driverId'] !== $placement['driverId']
			|| $stop['reasonCode'] !== $placement['reasonCode']
			|| $stop['reasonZoneId'] !== $placement['reasonZoneId']
			|| $stop['reasonValue'] !== $placement['reasonValue']
		;
	}

	/**
	 * @param DistributionInput $input
	 * @param list<StoredStop> $scopeStops
	 * @param Settings $settings
	 */
	private function goalOf(
		string $goal,
		RoutingMode $routing,
		int $runId,
		Date $date,
		array $input,
		array $scopeStops,
		array $settings,
		bool $isSelection,
		float $deadline,
		?DayBaseFacts $facts,
	): DistributionGoal|Error
	{
		if ($facts === null)
		{
			return new EvenGoal($input['driverFacts']['windows'], DayPlanInputReader::notBefore($date, $this->now()));
		}

		$params = $settings['params'];
		$now = $this->now();
		$notBefore = $date->format(self::DATE_FORMAT) === $now->format(self::DATE_FORMAT)
			? $this->minutesUpOf($now)
			: null
		;
		$day = new DayParams($params['dayFrom'], $params['dayTo'], $params['serviceMinutes'], $notBefore);
		$fixes = (new RouteFixRepository())->listByRun($runId);
		$modes = [];
		$candidateIds = [];
		foreach ($scopeStops as $stop)
		{
			$candidates = $input['pool']->forPoint($stop['latitude'], $stop['longitude']);
			$candidateIds += array_fill_keys($candidates['driverIds'], true);
		}
		foreach (array_keys($candidateIds) as $driverId)
		{
			$modes[$driverId] = $fixes[$driverId]['mode']
				?? $settings['executors'][$driverId]['mode']
				?? $settings['mode']
			;
		}
		$activeModes = array_values(array_unique($modes));
		$snapshots = (new RouteBaseRepository())->listByRuns([$runId])[$runId] ?? [];
		$places = MatrixService::placesOf($input['stops'], $facts->bases(), $snapshots);
		$reserve = $routing === RoutingMode::Roads ? $params['reserve'] / self::PERCENT : 0.0;
		$timelines = [];
		if ($routing === RoutingMode::Roads && $goal !== self::GOAL_STRAIGHT && $activeModes !== [])
		{
			$remaining = max(0, (int)ceil($deadline - microtime(true)));
			$travels = $this->travelTimes($date, $places, $activeModes, $reserve, $remaining);
			foreach ($activeModes as $mode)
			{
				if (!isset($travels[$mode]) || !$this->roadsCover($travels[$mode], $input['stops'], $facts))
				{
					return $this->roadsNotReady();
				}
				$timelines[$mode] = new RouteTimeline($travels[$mode]);
			}
		}
		else
		{
			foreach ($activeModes as $mode)
			{
				$timelines[$mode] = new RouteTimeline(new StraightTravelTimes($places, $reserve, $mode));
			}
		}

		$planTimes = $fixes === [] ? [] : $this->stopRepository->listPlanTimesByRun($runId);
		$days = $this->routedDays(
			$date, $day, $input, $facts, $snapshots, $fixes, $settings['executors'], $planTimes, $now,
		);
		$byDriver = array_map(static fn (string $mode): RouteTimeline => $timelines[$mode], $modes);
		$timeline = new RouteTimeline();

		return $goal === self::GOAL_FEWER_CARS
			? new FewerCarsGoal($timeline, $days, $isSelection, $byDriver)
			: new OnTimeGoal($timeline, $days, $isSelection, $byDriver)
		;
	}

	/**
	 * @param list<StoredStop> $stops
	 */
	private function roadsCover(TravelTimes $roads, array $stops, DayBaseFacts $facts): bool
	{
		foreach ($stops as $stop)
		{
			if (
				$stop['latitude'] !== null
				&& $stop['longitude'] !== null
				&& !$roads->has(PlaceKey::of($stop['latitude'], $stop['longitude']))
			)
			{
				return false;
			}
		}

		foreach ($facts->bases() as $base)
		{
			if ($base['mode']->isStart() && !$roads->has(PlaceKey::of($base['latitude'], $base['longitude'])))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * Every candidate works his schedule with the bases of his route (design 10.3): an issued route starts
	 * from the base it was issued with and finishes at the ones it was issued with, another one starts from the
	 * default base of the driver; the goods of a stop come from the bases of the zones of its point the candidate
	 * serves.
	 *
	 * @param DistributionInput $input
	 * @param array<int, list<RouteBaseRow>> $snapshots the bases of the issued routes as they were issued, by driver
	 * @param array<int, RouteFix> $fixes
	 * @param array<int, ExecutorOverride> $executors
	 * @param array<int, PlanTimes> $planTimes
	 */
	private function routedDays(
		Date $date,
		DayParams $day,
		array $input,
		DayBaseFacts $facts,
		array $snapshots,
		array $fixes,
		array $executors,
		array $planTimes,
		DateTime $now,
	): DriverDays
	{
		$routeZones = [];
		foreach ($fixes as $driverId => $fix)
		{
			if (isset($fix['timeZone']))
			{
				$routeZones[$driverId] = new \DateTimeZone($fix['timeZone']);
			}
		}
		$currentInstant = null;
		$issuedAt = $this->issuedAtOf($date, $input['stops'], $routeZones);
		$issuedDriverIds = [];
		foreach ($input['stops'] as $stop)
		{
			if ($stop['issueId'] !== null && $stop['driverId'] !== null)
			{
				$issuedDriverIds[$stop['driverId']] = true;
			}
		}

		$byDriver = [];
		foreach ($input['pool']->orderedDriverIds() as $driverId)
		{
			$snapshot = $snapshots[$driverId] ?? [];
			$fix = $fixes[$driverId] ?? null;
			$start = $facts->start($driverId);
			$finishes = null;
			if (isset($issuedDriverIds[$driverId]))
			{
				$start = null;
				$finishes = [];
				foreach ($snapshot as $row)
				{
					$base = DayPlanInputReader::snapshotBase($row);
					if ($row['kind'] === 'start')
					{
						$start = $base;
					}
					elseif ($row['kind'] === 'finish')
					{
						$finishes[] = $base;
					}
				}
			}

			$window = $input['driverFacts']['windows'][$driverId] ?? null;
			$notBefore = $day->notBefore;
			$routeZone = $routeZones[$driverId] ?? null;
			if ($routeZone !== null)
			{
				$currentInstant ??= new \DateTimeImmutable('@' . ($now->getTimestamp() - $this->clockOffset()));
				$seconds = DayPlanInputReader::notBefore($date, $currentInstant->setTimezone($routeZone));
				$notBefore = $seconds === null ? null : (int)ceil($seconds / 60);
				if ($window !== null)
				{
					$window = $this->executorSchedules()->forPlanner($driverId, $date, 0, routeZone: $routeZone);
				}
			}
			$from = $window['from'] ?? null;
			$to = $window['to'] ?? $fix['dayTo'] ?? null;
			$byDriver[$driverId] = new DayParams(
				$from === null ? $day->dayFrom : (int)ceil($from / 60),
				$to === null ? $day->dayTo : (int)floor($to / 60),
				$executors[$driverId]['serviceMinutes'] ?? $day->serviceMinutes,
				$notBefore,
				start: $start,
				finishes: $finishes,
				stopBases: static fn (int $stopId): array => $facts->stopBases($stopId, $driverId),
				issuedAt: $issuedAt,
				fixed: $fix === null ? null : DayPlanInputReader::fixedOf($fix, $snapshot),
				planTimes: $planTimes,
			);
		}

		return new DriverDays(
			new DayParams($day->dayFrom, $day->dayTo, $day->serviceMinutes, $day->notBefore, issuedAt: $issuedAt),
			$byDriver,
		);
	}

	/**
	 * @param list<StoredStop> $stops
	 * @param array<int, \DateTimeZone> $routeZones by driver id
	 * @return array<int, int> when an issued stop was issued, in seconds from the midnight of the date in the time
	 *     zone of its route (or the current dispatcher for a legacy route), by stop
	 */
	private function issuedAtOf(Date $date, array $stops, array $routeZones): array
	{
		$issuedAt = [];
		foreach ($stops as $stop)
		{
			if ($stop['issueId'] !== null && $stop['issuedAt'] !== null)
			{
				$routeZone = $routeZones[$stop['driverId'] ?? 0] ?? null;
				$issuedAt[$stop['id']] = $routeZone === null
					? RouteClock::seconds($date, $stop['issuedAt'], $this->userId)
					: RouteClock::secondsInZone($date, $stop['issuedAt'], $routeZone)
				;
			}
		}

		return $issuedAt;
	}

	/**
	 * The time of the day in minutes from midnight, a started minute counts whole.
	 */
	private function minutesUpOf(DateTime $time): int
	{
		$minutes = (int)$time->format('G') * self::MINUTES_IN_HOUR + (int)$time->format('i');

		return (int)$time->format('s') > 0 ? $minutes + 1 : $minutes;
	}

	private function fieldError(string $field): Error
	{
		return new Error('The field of the distribution is invalid', DeliveryErrorCode::FIELD_INVALID, [
			'field' => $field,
		]);
	}

	private function roadsNotReady(): Error
	{
		return new Error('The time of the way by roads of the date is not ready', DeliveryErrorCode::ROADS_NOT_READY);
	}

	private function tooManyStops(): Error
	{
		return new Error('The date has too many stops to distribute', DeliveryErrorCode::TOO_MANY_STOPS);
	}

	private function busy(): Error
	{
		return new Error('The runs are held or changed by another operation', DeliveryErrorCode::BUSY);
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
