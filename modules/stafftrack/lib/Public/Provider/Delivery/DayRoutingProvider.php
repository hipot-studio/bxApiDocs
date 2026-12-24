<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Crm\ClientReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Integration\Location\RoutingGateway;
use Bitrix\StaffTrack\Internal\Integration\Timeman\ExecutorScheduleService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\BaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteBaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteFixRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\OptimizationRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverGroupOrder;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\BaseMode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\BasePlan;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayBaseFacts;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanData;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanInputReader;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanner;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DriverPlan;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\FixedStopTimes;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\LegGeometryService;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\MatrixService;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\PlaceKey;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\PlanInput;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RouteStopAccess;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\StopPlan;

/**
 * The routes of a date for the page (design 5.6, 10.5): the mode, the parameters of the routes, the bases of the
 * portal and the plan of each driver of the date.
 *
 * - Today and later the plan is counted on each reading. The day asks OSRM nothing: a date whose matrix lacks a place
 *   is pending, and the page asks the plan with the deadline of a logist (PRD Д-18).
 * - A past date is not counted (Д-12, Р39): its issued stops show the times their issue fixed, the others none, and
 *   its legs are only the stored ones.
 * - A stop without a visit is included in the plan and geometry only with read access to its deal and its client.
 *
 * Times are seconds from the midnight of the date, the parameters of the routes are minutes and percent.
 *
 * @phpstan-import-type BaseItem from BaseProvider
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type PlanTimes from StopRepository
 * @phpstan-import-type RouteBaseRow from RouteBaseRepository
 * @phpstan-import-type RouteFix from RouteFixRepository
 * @phpstan-import-type StoredBase from BaseRepository
 * @phpstan-import-type FixedTimes from FixedStopTimes
 * @phpstan-type BaseRow array{
 *     kind: string,
 *     baseId: int,
 *     title: string,
 *     address: ?string,
 *     latitude: float,
 *     longitude: float,
 *     key: string,
 *     beforeStopId: ?int,
 *     at: ?int,
 *     reachable?: bool,
 * }
 * @phpstan-type RouteStop array{
 *     id: int,
 *     key: ?string,
 *     baseId: ?int,
 *     arrival: ?int,
 *     waitSeconds: int,
 *     departure: ?int,
 *     lateMinutes: int,
 *     afterDayEnd: bool,
 *     state: string,
 *     fixed: bool,
 *     serviceMinutes: ?int,
 * }
 * @phpstan-type IssuedPrint array{start: ?int, end: ?int, meters: ?int, travelSeconds: ?int, stops: list<RouteStop>}
 * @phpstan-type RouteDriver array{
 *     issuedPrint?: IssuedPrint,
 *     travelMode: string,
 *     source: ?string,
 *     straightReason: ?string,
 *     dayTo: ?int,
 *     serviceMinutes: ?int,
 *     startBaseId: ?int,
 *     startDefault: ?int,
 *     startFixed: bool,
 *     startOptions: list<int>,
 *     start: ?int,
 *     end: ?int,
 *     meters: ?int,
 *     travelSeconds: ?int,
 *     fits: bool,
 *     lateCount: int,
 *     incomplete: bool,
 *     fixedSource: ?string,
 *     bases: list<BaseRow>,
 *     issuedBases: list<BaseRow>|null,
 *     lostBases: list<array{baseId: int, title: string}>,
 *     stops: list<RouteStop>,
 *     optimizationId: ?int,
 * }
 * @phpstan-type DayRouting array{
 *     mode: string,
 *     source: string,
 *     optimizationAvailable: bool,
 *     straightReason: ?string,
 *     params: array{dayFrom: int, dayTo: int, serviceMinutes: int, reserve: int},
 *     serviceMinutesByDriver?: array<int, int>,
 *     bases: list<BaseItem>,
 *     drivers: array<int, RouteDriver>,
 * }
 */
class DayRoutingProvider
{
	public const MODE_ROADS = 'roads';
	public const MODE_STRAIGHT = 'straight';
	public const SOURCE_PENDING = DayPlanData::SOURCE_PENDING;
	public const STRAIGHT_OUTAGE = DayPlanData::STRAIGHT_OUTAGE;
	public const STRAIGHT_LIMIT = DayPlanData::STRAIGHT_LIMIT;
	/** How long the plan the page asks waits for the roads of its date (PRD Д-18). */
	public const DEADLINE_SECONDS = MatrixService::DEADLINE_SECONDS;

	private const DATE_FORMAT = 'Y-m-d';
	private const SECONDS_IN_MINUTE = 60;
	private const LATE_STEP_SECONDS = 300;
	private const LATE_STEP_MINUTES = 5;
	private const FIXED_SOURCES = [
		StopRepository::PLAN_SOURCE_ROADS => self::MODE_ROADS,
		StopRepository::PLAN_SOURCE_STRAIGHT => self::MODE_STRAIGHT,
	];

	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @param int $deadlineSeconds how long OSRM may be waited for: 0 for the day, which asks nothing,
	 *     {@see self::DEADLINE_SECONDS} for the plan the page asks
	 * @return DayRouting `source` — the way the plan is counted:
	 *     `roads`, `straight` or {@see self::SOURCE_PENDING}, when the drivers wait for the roads of the date.
	 *     `straightReason` — why a date by roads goes by the straight line: {@see self::STRAIGHT_LIMIT} for more
	 *     places than the roads count, {@see self::STRAIGHT_OUTAGE} for any other; null for another source
	 */
	public function forDay(Date $date, int $deadlineSeconds, bool $retryRoads = false): array
	{
		$mode = $this->routingMode();

		$params = $this->settings()->routeParams();
		$routing = [
			'mode' => $mode === RoutingMode::Roads ? self::MODE_ROADS : self::MODE_STRAIGHT,
			'source' => $mode === RoutingMode::Roads ? self::MODE_ROADS : self::MODE_STRAIGHT,
			'optimizationAvailable' => $mode === RoutingMode::Roads && $this->canOptimize(),
			'straightReason' => null,
			'params' => $params,
			'bases' => $this->baseProvider()->list(),
			'drivers' => [],
		];

		$run = $this->runRepository()->findShared($date);
		if ($run === null)
		{
			return $routing;
		}

		$showHours = $this->canViewPlannedHours();
		if ($this->isPast($date))
		{
			$routing['drivers'] = $this->pastDrivers($run['id'], $params['dayTo'] * self::SECONDS_IN_MINUTE, $showHours);

			return $routing;
		}

		$data = $this->read($run['id'], $date, $mode, $deadlineSeconds, retryRoads: $retryRoads);
		$routing['source'] = $data->source;
		$routing['straightReason'] = $data->source === self::MODE_STRAIGHT ? $data->straightReason : null;
		if ($data->source === self::SOURCE_PENDING)
		{
			$overrides = $this->settings()->executorSettings()['executors'];
			foreach ($data->stops as $stop)
			{
				$driverId = $stop['driverId'];
				if ($driverId !== null && isset($overrides[$driverId]['serviceMinutes']))
				{
					$routing['serviceMinutesByDriver'][$driverId] = $overrides[$driverId]['serviceMinutes'];
				}
			}
		}
		if ($data->input === null && $data->readyPlans === null && $data->fixes === [])
		{
			return $routing;
		}

		$stopsById = array_column($data->stops, null, 'id');
		$hiddenIds = $this->hiddenPlaceIds($data->stops);
		$driverInputs = array_column($data->input->drivers ?? $data->plannedDriverInputs, null, 'driverId');
		$plans = $data->readyPlans ?? ($data->input === null ? [] : (new DayPlanner())->plan($data->input));
		foreach ($plans as $driverId => $plan)
		{
			$driverInput = $driverInputs[$driverId];
			$routing['drivers'][$driverId] = $this->driverOf(
				$driverId, $plan, $data, $stopsById, $hiddenIds, $showHours,
				!$showHours && isset($driverInput['scheduleFrom']),
				!$showHours && isset($driverInput['scheduleTo']),
			);
		}

		foreach (array_diff_key($data->fixes, $plans) as $driverId => $fix)
		{
			$stops = (new DriverGroupOrder())->current($data->stops, $driverId);
			$driver = $this->snapshotDriver(
				$stops, $data->planTimes, $fix, $data->snapshots[$driverId] ?? [], $data->facts->bases(),
				$hiddenIds, $params['dayTo'] * self::SECONDS_IN_MINUTE, $showHours,
			);
			$driver['source'] = self::SOURCE_PENDING;
			$routing['drivers'][$driverId] = $driver;
		}

		// «Вернуть прежний» undoes the last optimized order of a driver while his stops are as it left them (AC-19)
		$optimizations = array_intersect_key($this->optimizationRepository()->lastAppliedByDriver($date), $plans);
		$fingerprints = $this->stopRepository()->driverFingerprints($run['id'], array_keys($optimizations));
		foreach ($optimizations as $driverId => $optimization)
		{
			if (isset($routing['drivers'][$driverId]) && $fingerprints[$driverId] === $optimization['appliedFingerprint'])
			{
				$routing['drivers'][$driverId]['optimizationId'] = $optimization['id'];
			}
		}

		return $routing;
	}

	/**
	 * The road geometry of the legs of the route of a driver (PRD Р31): the legs the date keeps, the missing ones
	 * asked of OSRM once for the request. A past date gives only the stored legs and asks nothing (Д-12).
	 *
	 * @return array<string, ?string> the encoded polyline by the key of the leg, null — none yet; nothing by the
	 *     straight line
	 */
	public function legsOf(Date $date, int $driverId, ?string $expectedTravelMode = null): array
	{
		$byDriver = $this->legsForDrivers($date, [$driverId => $expectedTravelMode]);

		return $byDriver[$driverId] ?? [];
	}

	/**
	 * @param array<int, ?string> $expectedModes expected travel mode by driver, null for a caller without a profile
	 * @return array<int, array<string, ?string>>
	 */
	public function legsForDrivers(Date $date, array $expectedModes): array
	{
		return $this->legsForDriversWithDeferred($date, $expectedModes)['legsByDriver'];
	}

	/**
	 * @param array<int, ?string> $expectedModes expected travel mode by driver, null for a caller without a profile
	 * @param array<int, list<string>>|null $missingLegKeys missing leg keys by driver, preferred keys first
	 * @return array{legsByDriver: array<int, array<string, ?string>>, deferredDriverIds: list<int>,
	 *     resumeLegKeys?: array<int, string>}
	 */
	public function legsForDriversWithDeferred(Date $date, array $expectedModes, ?array $missingLegKeys = null): array
	{
		$mode = $this->routingMode();
		$result = ['legsByDriver' => array_fill_keys(array_keys($expectedModes), []), 'deferredDriverIds' => []];
		$isPast = $this->isPast($date);
		if ($expectedModes === [] || (!$isPast && $mode !== RoutingMode::Roads))
		{
			return $result;
		}
		$run = $this->runRepository()->findShared($date);
		if ($run === null)
		{
			return $result;
		}

		if ($isPast)
		{
			$chains = $this->historicalChains($run['id'], $mode, $expectedModes);
		}
		else
		{
			$data = $this->read($run['id'], $date, $mode, 0, array_keys($expectedModes), storedGeometry: true);
			if (!$data->readyPlans)
			{
				return $result;
			}
			$stopsById = array_column($data->stops, null, 'id');
			$hiddenIds = $this->hiddenPlaceIds($data->stops);
			$cancelledIds = $this->cancelledStopIds($data->stops);
			$chains = [];
			foreach ($data->readyPlans as $driverId => $plan)
			{
				$expected = $expectedModes[$driverId] ?? null;
				if ($expected === null || $expected === $plan->travelMode)
				{
					$chains[$plan->travelMode][$driverId] = $this->planChain($plan, $stopsById, $hiddenIds, $cancelledIds);
				}
			}
		}

		$geometry = $this->legGeometryService()->legsForDriversWithDeferred($date, $chains, $isPast, $missingLegKeys);
		$geometry['legsByDriver'] += $result['legsByDriver'];

		return $geometry;
	}

	protected function canViewPlannedHours(): bool
	{
		return (new ExecutorScheduleService())->canViewPlannedHours();
	}

	protected function routingMode(): RoutingMode
	{
		return (new RoutingModeProvider())->mode();
	}

	protected function canOptimize(): bool
	{
		return (new RoutingGateway())->canOptimize();
	}

	/**
	 * Only with the routing on.
	 */
	protected function inputReader(): DayPlanInputReader
	{
		return new DayPlanInputReader(dispatcherId: $this->userId);
	}

	/**
	 * Only with the routing on.
	 */
	protected function legGeometryService(): LegGeometryService
	{
		return new LegGeometryService();
	}

	protected function baseProvider(): BaseProvider
	{
		return new BaseProvider($this->userId);
	}

	protected function settings(): DistributionSettingsRepository
	{
		return new DistributionSettingsRepository();
	}

	protected function runRepository(): RunRepository
	{
		return new RunRepository();
	}

	protected function optimizationRepository(): OptimizationRepository
	{
		return new OptimizationRepository();
	}

	protected function stopRepository(): StopRepository
	{
		return new StopRepository();
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function clientReader(): ClientReader
	{
		return new ClientReader();
	}

	/**
	 * Now in the time zone of the user.
	 */
	protected function now(): DateTime
	{
		return DateTime::createFromTimestamp(time() + $this->offset());
	}

	protected function offset(): int
	{
		return (int)\CTimeZone::GetOffset($this->userId);
	}

	/**
	 * @param list<int>|null $driverIds
	 */
	private function read(
		int $runId,
		Date $date,
		RoutingMode $mode,
		int $deadlineSeconds,
		?array $driverIds = null,
		bool $retryRoads = false,
		bool $storedGeometry = false,
	): DayPlanData
	{
		return $this->inputReader()->read(
			$runId,
			$date,
			$mode === RoutingMode::Roads,
			$deadlineSeconds,
			DayPlanInputReader::notBefore($date, $this->now()),
			$this->offset(),
			storedRowsOnly: $storedGeometry,
			driverIds: $driverIds,
			straightWithoutMatrix: $storedGeometry,
			useCachedSettings: true,
			retryRoads: $retryRoads,
			onlyGeometry: $storedGeometry,
			reuseReadyPlans: !$storedGeometry,
		);
	}

	private function isPast(Date $date): bool
	{
		return $date->format(self::DATE_FORMAT) < $this->now()->format(self::DATE_FORMAT);
	}

	/**
	 * @param array<int, StoredStop> $stopsById
	 * @param array<int, true> $hiddenIds the stops whose place the user may not see
	 * @return RouteDriver
	 */
	private function driverOf(
		int $driverId,
		DriverPlan $plan,
		DayPlanData $data,
		array $stopsById,
		array $hiddenIds,
		bool $showHours,
		bool $privateStart,
		bool $privateEnd,
	): array
	{
		$fix = $data->fixes[$driverId] ?? null;
		$rows = $this->visibleBaseRows($data->snapshots[$driverId] ?? [], $hiddenIds);
		$hasHiddenIssued = false;
		$stops = [];
		$lateCount = 0;
		foreach ($plan->stops as $stop)
		{
			$stored = $stopsById[$stop->id] ?? null;
			$serviceMinutes = $stored['serviceMinutes'] ?? null;
			$row = $this->planStop($stop, $stored === null ? null : $this->placeKey($stored), $serviceMinutes);
			if (isset($hiddenIds[$stop->id]))
			{
				$hasHiddenIssued = $hasHiddenIssued || isset($stored['issueId']);
				continue;
			}
			if ($privateEnd)
			{
				$row['afterDayEnd'] = false;
			}
			$stops[] = $row;
			$lateCount += ($stored['issueId'] ?? null) === null && $row['lateMinutes'] > 0 ? 1 : 0;
		}

		$hasHiddenStops = count($stops) !== count($plan->stops);
		// The fixation does not retain whether the issued clocks were derived from a private shift.
		$privateFixedClocks = $fix !== null && !$showHours;
		// A stop window may shift the computed departure past the private start without making it public.
		$hideClocks = $hasHiddenStops || $privateFixedClocks || $privateStart;
		if ($hideClocks)
		{
			$stops = array_map($this->withoutStopClocks(...), $stops);
		}

		$startBaseId = null;
		$baseRows = [];
		foreach ($this->visibleBaseRows($plan->bases, $hiddenIds) as $base)
		{
			if ($base->kind === BasePlan::KIND_START)
			{
				$startBaseId = $base->base['id'];
			}
			$baseRow = $this->planBaseRow($base, $data->facts, $rows);
			if ($hideClocks)
			{
				$baseRow['at'] = null;
			}
			$baseRows[] = $baseRow;
		}

		$driver = [
			'travelMode' => $plan->travelMode,
			'source' => $plan->source,
			'straightReason' => $plan->straightReason,
			'dayTo' => $showHours ? intdiv((int)$plan->dayTo, self::SECONDS_IN_MINUTE) : null,
			'serviceMinutes' => intdiv((int)$plan->serviceSeconds, self::SECONDS_IN_MINUTE),
			'startBaseId' => $startBaseId,
			'startDefault' => $data->facts->start($driverId)['id'] ?? null,
			'startFixed' => $fix !== null,
			'startOptions' => $data->facts->startOptions($driverId),
			'start' => $hideClocks ? null : $plan->start,
			'end' => $hideClocks ? null : $plan->end,
			'meters' => $hasHiddenStops ? null : $plan->meters,
			'travelSeconds' => $hasHiddenStops ? null : $plan->travelSeconds,
			'fits' => $hideClocks || $privateEnd || $plan->fits,
			'lateCount' => $hideClocks ? 0 : $lateCount,
			'incomplete' => $hasHiddenStops || $plan->incomplete,
			'fixedSource' => $fix === null ? null : (self::FIXED_SOURCES[$fix['source']] ?? null),
			'bases' => $baseRows,
			'issuedBases' => $fix === null ? null : $this->snapshotBases($rows, $hasHiddenIssued || $privateFixedClocks),
			'lostBases' => $this->lostBases($rows, $data->facts->bases()),
			'stops' => $stops,
			'optimizationId' => null,
		];
		if ($fix !== null)
		{
			$ordered = array_map(static fn (StopPlan $stop): array => $stopsById[$stop->id], $plan->stops);
			$driver['issuedPrint'] = $this->issuedPrint(
				$ordered, $data->planTimes, $fix, $hiddenIds, $fix['dayTo'] ?? (int)$plan->dayTo, $showHours,
			);
		}

		return $driver;
	}

	/**
	 * A row of the plan with the base as its route has it ({@see DayBaseFacts::routedBase()}).
	 *
	 * @param list<RouteBaseRow> $snapshot
	 * @return BaseRow
	 */
	private function planBaseRow(BasePlan $row, DayBaseFacts $facts, array $snapshot): array
	{
		$base = $facts->routedBase($row->base, $snapshot);

		return [
			'kind' => $row->kind,
			'baseId' => $row->base['id'],
			'title' => $base['title'],
			'address' => $base['address'],
			'latitude' => $base['latitude'],
			'longitude' => $base['longitude'],
			'key' => $row->base['key'],
			'beforeStopId' => $row->beforeStopId,
			'at' => $row->at,
		] + ($row->kind !== BasePlan::KIND_START && $row->at === null ? ['reachable' => false] : []);
	}

	/**
	 * A row of the snapshot of an issued route: the base as it was at the issue.
	 *
	 * @param RouteBaseRow $row
	 * @return BaseRow
	 */
	public static function issuedBaseRow(array $row): array
	{
		return [
			'kind' => $row['kind'],
			'baseId' => $row['baseId'],
			'title' => $row['title'],
			'address' => $row['address'],
			'latitude' => $row['latitude'],
			'longitude' => $row['longitude'],
			'key' => PlaceKey::of($row['latitude'], $row['longitude']),
			'beforeStopId' => $row['beforeStopId'],
			'at' => $row['planAt'],
		] + ($row['kind'] !== BasePlan::KIND_START && $row['planAt'] === null ? ['reachable' => false] : []);
	}

	/**
	 * @param list<RouteBaseRow> $rows
	 * @return list<BaseRow>
	 */
	private function snapshotBases(array $rows, bool $hideClocks): array
	{
		$bases = [];
		foreach ($rows as $row)
		{
			$base = self::issuedBaseRow($row);
			if ($hideClocks)
			{
				$base['at'] = null;
			}
			$bases[] = $base;
		}

		return $bases;
	}

	/**
	 * The bases of an issued route deleted since or no longer taking part in the routes.
	 *
	 * @param list<RouteBaseRow> $rows
	 * @param array<int, StoredBase> $bases
	 * @return list<array{baseId: int, title: string}>
	 */
	private function lostBases(array $rows, array $bases): array
	{
		$lost = [];
		foreach ($rows as $row)
		{
			$base = $bases[$row['baseId']] ?? null;
			if ($base === null || $base['mode'] === BaseMode::Ignored)
			{
				$lost[$row['baseId']] ??= ['baseId' => $row['baseId'], 'title' => $row['title']];
			}
		}

		return array_values($lost);
	}

	/**
	 * @param string|null $key the key of the place of the stop the user sees
	 * @param int|null $serviceMinutes the own time at the stop, null for the one of the date
	 * @return RouteStop
	 */
	private function planStop(StopPlan $stop, ?string $key, ?int $serviceMinutes): array
	{
		return [
			'id' => $stop->id,
			'key' => $key,
			'baseId' => $stop->baseId,
			'arrival' => $stop->arrival,
			'waitSeconds' => $stop->waitSeconds,
			'departure' => $stop->departure,
			'lateMinutes' => $stop->lateMinutes,
			'afterDayEnd' => $stop->afterDayEnd,
			'state' => $stop->state,
			'fixed' => $stop->fixed,
			'serviceMinutes' => $serviceMinutes,
		];
	}

	/**
	 * The key of the place of a stop the user sees.
	 *
	 * @param StoredStop $stop
		 */
	private function placeKey(array $stop): ?string
	{
		if ($stop['latitude'] === null || $stop['longitude'] === null)
		{
			return null;
		}

		return PlaceKey::of($stop['latitude'], $stop['longitude']);
	}

	/**
	 * The stops whose place the user may not see (Д-19): a stop without a visit keeps the place the registry of the
	 * clients gave it and shows it only when the user can read both its deal and its client, as {@see RunProvider}
	 * does.
	 *
	 * @param list<StoredStop> $stops
	 * @return array<int, true> by stop id
	 */
	private function hiddenPlaceIds(array $stops): array
	{
		return (new RouteStopAccess($this->dealReader(), $this->clientReader()))->hiddenIds($this->userId, $stops);
	}

	/**
	 * A finish at the loading base of a hidden stop can disclose its zone even after its gate is removed.
	 *
	 * @template T of BasePlan|RouteBaseRow
	 * @param list<T> $rows
	 * @param array<int, true> $hiddenIds
	 * @return list<T>
	 */
	private function visibleBaseRows(array $rows, array $hiddenIds): array
	{
		if ($hiddenIds === [])
		{
			return $rows;
		}

		$visible = [];
		$finishes = [];
		$hiddenBases = [];
		$visibleBases = [];
		foreach ($rows as $index => $row)
		{
			[$kind, $baseId, $beforeStopId] = $row instanceof BasePlan
				? [$row->kind, $row->base['id'], $row->beforeStopId]
				: [$row['kind'], $row['baseId'], $row['beforeStopId']]
			;
			if (isset($hiddenIds[$beforeStopId]))
			{
				$hiddenBases[$baseId] = true;
				continue;
			}
			if ($kind === BasePlan::KIND_FINISH)
			{
				$finishes[$index] = $baseId;
			}
			else
			{
				$visibleBases[$baseId] = true;
			}
			$visible[$index] = $row;
		}
		foreach ($finishes as $index => $baseId)
		{
			if (isset($hiddenBases[$baseId]) && !isset($visibleBases[$baseId]))
			{
				unset($visible[$index]);
			}
		}

		return array_values($visible);
	}

	/**
	 * The drivers of a past date as their issues fixed them: the times of the issued stops, nothing for the others.
	 *
	 * @param int $dayTo the end of the working day in seconds
	 * @return array<int, RouteDriver>
	 */
	private function pastDrivers(int $runId, int $dayTo, bool $showHours): array
	{
		$stopRepository = $this->stopRepository();
		$stops = $stopRepository->listByRun($runId);
		$fixes = (new RouteFixRepository())->listByRun($runId);
		$snapshots = (new RouteBaseRepository())->listByRuns([$runId])[$runId] ?? [];
		$planTimes = $stopRepository->listPlanTimesByRun($runId);
		$bases = (new BaseRepository())->listAll();

		$hiddenIds = $this->hiddenPlaceIds($stops);
		$order = new DriverGroupOrder();
		$drivers = [];
		foreach ($order->driverIds($stops) as $driverId)
		{
			$drivers[$driverId] = $this->snapshotDriver(
				$order->current($stops, $driverId), $planTimes, $fixes[$driverId] ?? null, $snapshots[$driverId] ?? [],
				$bases, $hiddenIds, $dayTo, $showHours,
			);
		}

		return $drivers;
	}

	/**
	 * @param list<StoredStop> $stops
	 * @param array<int, PlanTimes> $planTimes
	 * @param RouteFix|null $fix
	 * @param list<RouteBaseRow> $snapshot
	 * @param array<int, StoredBase> $bases
	 * @param array<int, true> $hiddenIds
	 * @return RouteDriver
	 */
	private function snapshotDriver(
		array $stops,
		array $planTimes,
		?array $fix,
		array $snapshot,
		array $bases,
		array $hiddenIds,
		int $dayTo,
		bool $showHours,
	): array
	{
		$rows = $this->visibleBaseRows($snapshot, $hiddenIds);
		$driverDayTo = $fix['dayTo'] ?? $dayTo;
		$routeStops = [];
		$hasHiddenIssued = false;
		foreach ($stops as $stop)
		{
			if (isset($hiddenIds[$stop['id']]))
			{
				$hasHiddenIssued = $hasHiddenIssued || $stop['issueId'] !== null;
				continue;
			}

			$routeStops[] = $this->pastStop(
				$stop,
				$this->placeKey($stop),
				FixedStopTimes::of($stop, $planTimes, $driverDayTo),
				$fix !== null,
			);
		}

		$hideClocks = $hasHiddenIssued || ($fix !== null && !$showHours);
		if ($hideClocks)
		{
			$routeStops = array_map($this->withoutStopClocks(...), $routeStops);
		}

		$snapshotBases = $this->snapshotBases($rows, $hideClocks);
		$driver = [
			'travelMode' => $fix['mode'] ?? 'car',
			'source' => $fix === null ? null : (self::FIXED_SOURCES[$fix['source']] ?? null),
			'straightReason' => null,
			'dayTo' => $showHours ? intdiv($driverDayTo, self::SECONDS_IN_MINUTE) : null,
			'serviceMinutes' => null,
			'startBaseId' => $fix['baseId'] ?? null,
			'startDefault' => null,
			'startFixed' => $fix !== null,
			'startOptions' => [],
			'start' => $hideClocks ? null : ($fix['start'] ?? null),
			'end' => $hideClocks ? null : ($fix['end'] ?? null),
			'meters' => $hasHiddenIssued ? null : ($fix['meters'] ?? null),
			'travelSeconds' => $hasHiddenIssued ? null : ($fix['travelSeconds'] ?? 0),
			'fits' => $hideClocks || $fix === null || $fix['end'] <= $driverDayTo,
			'lateCount' => 0,
			'incomplete' => $hasHiddenIssued,
			'fixedSource' => $fix === null ? null : (self::FIXED_SOURCES[$fix['source']] ?? null),
			'bases' => $snapshotBases,
			'issuedBases' => $fix === null ? null : $snapshotBases,
			'lostBases' => $this->lostBases($rows, $bases),
			'stops' => $routeStops,
			'optimizationId' => null,
		];
		if ($fix !== null)
		{
			$driver['issuedPrint'] = $this->issuedPrint($stops, $planTimes, $fix, $hiddenIds, $driverDayTo, $showHours);
		}

		return $driver;
	}

	/**
	 * @param list<StoredStop> $stops
	 * @param array<int, PlanTimes> $planTimes
	 * @param RouteFix $fix
	 * @param array<int, true> $hiddenIds
	 * @return IssuedPrint
	 */
	private function issuedPrint(
		array $stops,
		array $planTimes,
		array $fix,
		array $hiddenIds,
		int $dayTo,
		bool $showHours,
	): array
	{
		$issued = array_filter($stops, static fn (array $stop): bool => $stop['issueId'] !== null);
		usort($issued, static fn (array $a, array $b): int =>
			[$a['issuedNumber'] ?? PHP_INT_MAX, $a['id']] <=> [$b['issuedNumber'] ?? PHP_INT_MAX, $b['id']]
		);
		$rows = [];
		foreach ($issued as $stop)
		{
			if (!isset($hiddenIds[$stop['id']]))
			{
				$rows[] = $this->pastStop($stop, $this->placeKey($stop), FixedStopTimes::of($stop, $planTimes, $dayTo), true);
			}
		}

		$hasHiddenIssued = count($rows) !== count($issued);
		$hideClocks = $hasHiddenIssued || !$showHours;

		return [
			'start' => $hideClocks ? null : $fix['start'],
			'end' => $hideClocks ? null : $fix['end'],
			'meters' => $hasHiddenIssued ? null : $fix['meters'],
			'travelSeconds' => $hasHiddenIssued ? null : $fix['travelSeconds'],
			'stops' => $hideClocks ? array_map($this->withoutStopClocks(...), $rows) : $rows,
		];
	}

	/**
	 * @param RouteStop $stop
	 * @return RouteStop
	 */
	private function withoutStopClocks(array $stop): array
	{
		$stop['arrival'] = null;
		$stop['departure'] = null;
		$stop['waitSeconds'] = 0;
		$stop['lateMinutes'] = 0;
		$stop['afterDayEnd'] = false;

		return $stop;
	}

	/**
	 * @param StoredStop $stop
	 * @param string|null $key the key of the place of the stop the user sees
	 * @param FixedTimes $times the times its issue fixed
	 * @return RouteStop
	 */
	private function pastStop(array $stop, ?string $key, array $times, bool $hasSnapshot): array
	{
		$state = match (true) {
			$key === null => StopPlan::STATE_NO_COORDS,
			$hasSnapshot && $stop['issueId'] !== null && $times['arrival'] === null => StopPlan::STATE_FAR,
			default => StopPlan::STATE_OK,
		};

		return [
			'id' => $stop['id'],
			'key' => $key,
			'baseId' => null,
			'arrival' => $times['arrival'],
			'waitSeconds' => $times['waitSeconds'],
			'departure' => $times['departure'],
			'lateMinutes' => intdiv($times['lateSeconds'] + self::LATE_STEP_SECONDS - 1, self::LATE_STEP_SECONDS)
				* self::LATE_STEP_MINUTES,
			'afterDayEnd' => $times['afterDayEnd'],
			'state' => $state,
			'fixed' => $times['fixed'],
			'serviceMinutes' => $stop['serviceMinutes'],
		];
	}

	/**
	 * The places of the plan of a driver. The line passes over a cancelled stop and a stop without road time (Д-8).
	 * It goes from the place before the stop to the next one and keeps the gate before it (PRD И-11, Д1-05).
	 *
	 * @param array<int, StoredStop> $stopsById
	 * @param array<int, true> $hiddenIds
	 * @param array<int, true> $cancelledIds
	 * @return list<string>
	 */
	private function planChain(DriverPlan $plan, array $stopsById, array $hiddenIds, array $cancelledIds): array
	{
		$bases = array_map(
			static fn (BasePlan $row): array => [$row->kind, $row->base['key'], $row->beforeStopId],
			array_filter($this->visibleBaseRows($plan->bases, $hiddenIds), static fn (BasePlan $row): bool =>
				$row->kind === BasePlan::KIND_START || $row->at !== null
			),
		);
		$stops = [];
		$passedIds = $cancelledIds;
		foreach ($plan->stops as $stop)
		{
			if (!isset($stopsById[$stop->id]))
			{
				continue;
			}

			$stops[] = $stopsById[$stop->id];
			if ($stop->state !== StopPlan::STATE_OK)
			{
				$passedIds[$stop->id] = true;
			}
		}

		return $this->chainOf($bases, $stops, $hiddenIds, $passedIds);
	}

	/**
	 * @param array<int, ?string> $expectedModes
	 * @return array<string, array<int, list<string>>> visible chains by profile and driver
	 */
	private function historicalChains(int $runId, RoutingMode $mode, array $expectedModes): array
	{
		$fixes = (new RouteFixRepository())->listByRun($runId);
		$snapshots = (new RouteBaseRepository())->listByRuns([$runId])[$runId] ?? [];
		$stopsByDriver = [];
		$stops = [];
		foreach ($this->stopRepository()->listByRun($runId) as $stop)
		{
			if ($stop['driverId'] !== null && array_key_exists($stop['driverId'], $expectedModes))
			{
				$stopsByDriver[$stop['driverId']][] = $stop;
				$stops[] = $stop;
			}
		}

		$hiddenIds = $this->hiddenPlaceIds($stops);
		$cancelledIds = $this->cancelledStopIds($stops);
		$untimedIds = $fixes === []
			? []
			: FixedStopTimes::untimedIds($stops, $this->stopRepository()->listPlanTimesByRun($runId))
		;
		$chains = [];
		foreach ($expectedModes as $driverId => $expected)
		{
			$fix = $fixes[$driverId] ?? null;
			$travelMode = $fix['mode'] ?? 'car';
			if (
				($fix['source'] ?? null) === StopRepository::PLAN_SOURCE_STRAIGHT
				|| ($mode !== RoutingMode::Roads && $fix === null)
				|| ($expected !== null && $expected !== $travelMode)
			)
			{
				continue;
			}
			$visibleBases = $this->visibleBaseRows($snapshots[$driverId] ?? [], $hiddenIds);
			$bases = array_map(static fn (array $row): array => [
				$row['kind'], PlaceKey::of($row['latitude'], $row['longitude']), $row['beforeStopId'],
			], array_filter($visibleBases, static fn (array $row): bool =>
				$fix === null || $row['kind'] === BasePlan::KIND_START || $row['planAt'] !== null
			));
			$ordered = (new DriverGroupOrder())->current($stopsByDriver[$driverId] ?? [], $driverId);
			$passedIds = $fix === null ? $cancelledIds : $cancelledIds + $untimedIds;
			$chains[$travelMode][$driverId] = $this->chainOf($bases, $ordered, $hiddenIds, $passedIds);
		}

		return $chains;
	}

	/**
	 * @param list<StoredStop> $stops
	 * @return array<int, true>
	 */
	private function cancelledStopIds(array $stops): array
	{
		$visitIdsByStop = array_filter(array_column($stops, 'visitId', 'id'), 'is_int');
		$states = (new VisitRepository())->listActiveStatesByIds(array_values($visitIdsByStop));
		$cancelledIds = [];
		foreach ($visitIdsByStop as $stopId => $visitId)
		{
			if ($states[$visitId]['isCancelled'] ?? false)
			{
				$cancelledIds[$stopId] = true;
			}
		}

		return $cancelledIds;
	}

	/**
	 * The places of a route one after another (Р31): the start, the gate before a stop, the stop, the finishes. A stop
	 * without a place shown to the user is passed over (Д-19), and so is a passed one.
	 *
	 * @param array<int, array{string, string, ?int}> $bases the kind, the key of the place and the stop of a gate of each
	 *     row of the bases in the order of the route
	 * @param list<StoredStop> $stops in the order of the route
	 * @param array<int, true> $hiddenIds the stops hidden by CRM permissions
	 * @param array<int, true> $passedIds the stops the route passes over
	 * @return list<string>
	 */
	private function chainOf(array $bases, array $stops, array $hiddenIds, array $passedIds): array
	{
		$chain = [];
		$gates = [];
		$finishes = [];
		foreach ($bases as [$kind, $key, $beforeStopId])
		{
			if ($kind === BasePlan::KIND_START)
			{
				$chain[] = $key;
			}
			elseif ($kind === BasePlan::KIND_GATE)
			{
				$gates[(int)$beforeStopId][] = $key;
			}
			else
			{
				$finishes[] = $key;
			}
		}

		foreach ($stops as $stop)
		{
			if (isset($hiddenIds[$stop['id']]))
			{
				continue;
			}

			array_push($chain, ...($gates[$stop['id']] ?? []));
			$key = isset($passedIds[$stop['id']]) ? null : $this->placeKey($stop);
			if ($key !== null)
			{
				$chain[] = $key;
			}
		}

		return [...$chain, ...$finishes];
	}

}
