<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Crm\ActivityWriter;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\BaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\IssueRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteBaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteFixRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopExclusionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ActivityDeadline;
use Bitrix\StaffTrack\Internal\Service\Delivery\ActivitySync;
use Bitrix\StaffTrack\Internal\Service\Delivery\ActivitySyncPlan;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\ExecutorPlanPublisher;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\BasePlan;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayBaseFacts;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanData;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanInputReader;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanner;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DriverPlan;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\PlanInput;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RouteBaseFacts;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\SheetNumbers;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingMode;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingModeProvider;

/**
 * Issues a set of runs to the drivers, whoever their author is (AC-025): to one, selected or all drivers, while the
 * date is not over in the time zone of the caller. The stops of the driver, or of every driver, that are not issued yet
 * are fixed by one issue in a transaction. The runs become issued once no live stop is left to issue, including
 * stops without a driver. A sheet whose order changed since it was issued is issued again.
 * Only the sheets that get new stops or are issued again are numbered and marked anew, for any set of
 * drivers; the numbers and the marks of the other sheets stay. With no such stop and no such sheet nothing is issued.
 * After the issue the visit of each stop issued by this call gets the status planned and the event `issued`
 * with the driver for the history of the deal (CRM gets it after the lock is released). The activity of the visit
 * exists already: no activity is created for it, and its stop keeps no activity and no CRM mark but failed. Only an
 * issued legacy stop with a deal and without a visit gets the activity of the manager of the deal in CRM
 * ({@see ActivityWriter}). A stop whose visit is gone or whose activity is deleted in CRM is skipped. A visit or an
 * activity that fails does not undo the issue (ERR-007): the stop is marked as failed, and the same call writes it
 * again, with the stops added since. Eligible mobile plans are recorded in the issue transaction.
 *
 * The issue holds the lock of the runs ({@see RunRepository::lock()}) from the reading of the runs to the last
 * activity, so two issues of the same runs go one after another. Each stop is claimed before its activity is asked
 * of CRM ({@see StopRepository::claimForActivity()}), and the activity keeps the mark of its stop. A claim seen under
 * the lock was left by an issue that broke ({@see StopRepository::claimedIds()}): such a stop and a failed one are
 * looked up in CRM by the mark first, among the activities of the deal of the stop that the caller may read
 * ({@see ActivityWriter::findByStops()}), as CRM may have the activity already. A deal the caller cannot read or that
 * is gone has no activities, and no manager to give one to either, so its stop fails without an activity.
 * The activity found is bound to the stop and counted as created; a stop CRM has no activity of gets one, the claim
 * left behind taken over as it is and a failed stop claimed anew. When CRM cannot be asked, those stops fail without
 * an activity and the next issue looks them up again. A stop another call claimed is skipped and counted nowhere, so
 * a stop gets one activity at most.
 *
 * With the routing on the issue fixes the plan of each sheet it issues (PRD Д-11), in the same transaction: the
 * times of its stops, the departure, end, way and km of its route and the bases of the route as they are (Б5), with
 * the way they were counted, by roads or by the straight line (Р33). The plan waits for the roads of the date as long
 * as a request of a logist does and goes with what came. A route issued with the routing on starts from the base of
 * its snapshot; another one from the base chosen for its driver, the default one without a choice. The stops that
 * keep the times of an earlier issue (Р40) keep them and the way they were counted. A stop without road time is not
 * timed. The following stops keep their recorded times while their positions on the issued sheet match.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type SheetStop from StopRepository
 * @phpstan-import-type DeliveryActivity from DeliveryActivitySource
 * @phpstan-import-type SelectedMove from ActivitySync
 * @phpstan-import-type RouteBaseRow from RouteBaseRepository
 * @phpstan-import-type RouteFix from RouteFixRepository
 * @phpstan-import-type RoadInputs from DayPlanData
 * @phpstan-type IssuePreview array{stops?: mixed, reorderedDriverIds?: mixed}
 * @phpstan-type IssueRoute array{
 *     fix: array{
 *         baseId: ?int, start: ?int, end: int, meters: ?int, travelSeconds: int,
 *         source: string, mode: string, dayTo: int, timeZone: ?string
 *     }|null,
 *     rows: list<RouteBaseRow>,
 * }
 * @phpstan-type IssueRouting array{
 *     times: array<string, array<int, array{arrival: int, departure: int}>>,
 *     unfixedIds: list<int>,
 *     routes: array<int, IssueRoute>,
 *     startBaseIds: list<int>,
 *     settingsVersion: string,
 *     baseStamp: string,
 * }
 */
class IssueRun
{
	private const VISIT_READ_BATCH = 1000;
	private const ISSUE_PREPARATION_ATTEMPTS = 2;

	private readonly RunRepository $runRepository;
	private readonly StopRepository $stopRepository;
	private readonly IssueRepository $issueRepository;
	private readonly VisitRepository $visitRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->runRepository = new RunRepository();
		$this->stopRepository = new StopRepository();
		$this->issueRepository = new IssueRepository();
		$this->visitRepository = new VisitRepository();
	}

	/**
	 * @param int|null $driverId the driver whose stops are issued
	 * @param IssuePreview|null $expected maps stop IDs to their confirmed drivers in `stops` and
	 *     lists confirmed reissues in `reorderedDriverIds`
	 * @param array<mixed> $driverIds the selected drivers; empty with no single driver issues the whole date
	 * @param array<mixed> $bases with the routing on, the base the route of a driver without a snapshot starts from
	 *     by driver id, 0 — «Без базы»; a driver not given starts from his default one, a driver with a snapshot
	 *     from the base of the snapshot
	 * @return Result data `runId`, `activitiesCreated` (the activities of the legacy stops created or found in CRM),
	 *     `activitiesFailed` (those stops and the visits whose issue is not written) and `skippedDeleted`; errors
	 *     {@see DeliveryErrorCode::DRIVER_INVALID}, {@see DeliveryErrorCode::RUN_NOT_FOUND},
	 *     {@see DeliveryErrorCode::FIELD_INVALID}, {@see DeliveryErrorCode::DATE_PAST},
	 *     {@see DeliveryErrorCode::BUSY}, {@see DeliveryErrorCode::ISSUE_CHANGED},
	 *     {@see DeliveryErrorCode::BASE_NOT_FOUND} when a start base is gone or the drivers do not start from it
	 */
	public function execute(
		int $runId,
		?int $driverId = null,
		?array $expected = null,
		array $driverIds = [],
		array $bases = [],
	): Result
	{
		$selectedDrivers = $this->selectedDrivers($driverIds);
		if ($driverIds !== [] && ($driverId !== null || $selectedDrivers === []))
		{
			return (new Result())->addError(
				new Error('The selected drivers are not valid', DeliveryErrorCode::FIELD_INVALID, ['field' => 'driverIds']),
			);
		}

		if ($driverId !== null && $driverId <= 0)
		{
			return (new Result())->addError(new Error('The driver is not valid', DeliveryErrorCode::DRIVER_INVALID));
		}

		if ($selectedDrivers === [] && !$this->syncActivities($runId))
		{
			return $this->busy();
		}

		$moves = [];
		$this->useMasterOnly(true);
		try
		{
			$result = $this->issueWithPreparedDrivers($runId, $driverId, $expected, $selectedDrivers, $bases, $moves);
		}
		finally
		{
			$this->useMasterOnly(false);
		}

		try
		{
			if ($moves !== [] && !$this->activitySync()->moveSelectedStops($runId, $moves) && !$result->isSuccess())
			{
				return $this->busy();
			}
		}
		catch (\Throwable $error)
		{
			if (!$result->isSuccess())
			{
				throw $error;
			}

			try
			{
				AddMessage2Log('IssueRun: selected stop reconciliation failed for run ' . $runId, 'stafftrack', 0);
			}
			catch (\Throwable)
			{
				// Logging must not mask a completed issue.
			}
		}

		return $result;
	}

	/**
	 * @param IssuePreview|null $expected
	 * @param array<int, true> $selectedDrivers
	 * @param array<mixed> $bases
	 * @param list<SelectedMove> $moves
	 */
	private function issueWithPreparedDrivers(
		int $runId,
		?int $driverId,
		?array $expected,
		array $selectedDrivers,
		array $bases,
		array &$moves,
	): Result
	{
		$publisher = $this->executorPlanPublisher();
		$preparedDrivers = $publisher->isMobilePlanAvailableOnPortal() ? [] : null;
		$missingDrivers = [];
		$scope = $driverId === null ? $selectedDrivers : [$driverId => true];
		for ($attempt = 0; $attempt < self::ISSUE_PREPARATION_ATTEMPTS; $attempt++)
		{
			$preparedRoads = null;
			if ($this->routingMode() === RoutingMode::Roads && $this->chosenBases($bases) !== null)
			{
				$preparedRoads = $this->prepareRoads($runId, $driverId, $selectedDrivers, $expected);
				if ($preparedRoads === null)
				{
					return $this->busy();
				}
			}

			if ($preparedDrivers !== null)
			{
				$candidates = $this->issueDriverCandidates($runId, $scope, $selectedDrivers !== []);
				$uncheckedDrivers = array_values(array_diff(
					array_unique([...$candidates, ...$missingDrivers]),
					array_keys($preparedDrivers),
				));
				$preparedDrivers += $publisher->prepareDrivers($uncheckedDrivers);
			}

			if (!$this->lockRuns($runId))
			{
				return $this->busy();
			}

			try
			{
				$result = $this->issueHeld(
					$runId, $driverId, $expected, $selectedDrivers, $bases,
					$moves, $preparedRoads, $publisher, $preparedDrivers,
				);
			}
			finally
			{
				$this->runRepository->unlock($runId);
			}

			if ($result instanceof Result)
			{
				return $result;
			}

			$missingDrivers = $result;
			$moves = [];
		}

		return $this->busy();
	}

	/**
	 * @param array<int, true> $scope
	 * @return list<int>
	 */
	private function issueDriverCandidates(int $runId, array $scope, bool $isSelectedIssue): array
	{
		$run = $this->runRepository->get($runId);
		if ($run === null || $run['date']->format('Y-m-d') < $this->today()->format('Y-m-d'))
		{
			return [];
		}

		$selectedDate = $isSelectedIssue && $run['authorId'] === RunRepository::SHARED_AUTHOR_ID
			? $run['date']->format('Y-m-d')
			: null;
		$stops = $this->stopsOfDrivers($this->stopRepository->listSheetByRuns([$runId])[$runId] ?? [], $scope);
		$visitIds = [];
		foreach ($stops as $stop)
		{
			if ($stop['issueId'] === null && $stop['driverId'] !== null && $stop['visitId'] !== null)
			{
				$visitIds[$stop['visitId']] = $stop['visitId'];
			}
		}

		if ($visitIds !== [])
		{
			try
			{
				$source = $this->activitySource();
				$states = [];
				foreach (array_chunk($visitIds, self::VISIT_READ_BATCH) as $batch)
				{
					$states += $source->activityStatesByIds($batch);
				}

				$stops = array_values(array_filter($stops, static function (array $stop) use ($states, $selectedDate): bool {
					if ($stop['issueId'] !== null || $stop['visitId'] === null || $stop['driverId'] === null)
					{
						return true;
					}

					$visit = $states[$stop['visitId']] ?? null;

					return $visit !== null && !$visit['isActivityDeleted']
						&& ($selectedDate === null || $visit['date'] === $selectedDate);
				}));
			}
			catch (\Throwable)
			{
				// The locked read decides when the preliminary visit states are unavailable.
			}
		}

		return array_values(array_unique([
			...$this->unissuedStops($stops),
			...(new SheetNumbers())->changedDriverIds($stops),
		]));
	}

	protected function executorPlanPublisher(): ExecutorPlanPublisher
	{
		return new ExecutorPlanPublisher();
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function activityWriter(): ActivityWriter
	{
		return new ActivityWriter();
	}

	/**
	 * Today in the time zone of the caller.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	/**
	 * The offset of the time zone of the caller to the time zone of the server at the moment, in seconds: the summer
	 * time of the deadline counts, not the one of today. A main without the date argument gives the offset of now.
	 */
	protected function issuerOffset(DateTime $at): int
	{
		return (int)\CTimeZone::GetOffset($this->userId, false, $at);
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runRepository->lock($runId);
	}

	protected function activitySource(): DeliveryActivitySource
	{
		return DeliveryActivitySourceFactory::create();
	}

	protected function activitySync(): ActivitySync
	{
		return new ActivitySync(
			$this->activitySource(),
			$this->runRepository,
			$this->stopRepository,
			new StopExclusionRepository(),
		);
	}

	protected function routingMode(): RoutingMode
	{
		return (new RoutingModeProvider())->mode();
	}

	/**
	 * Only with the routing on.
	 */
	protected function planInputReader(): DayPlanInputReader
	{
		return new DayPlanInputReader(dispatcherId: $this->userId);
	}

	/**
	 * Now in the time zone of the caller.
	 */
	protected function now(): DateTime
	{
		return DateTime::createFromTimestamp(time() + $this->issuerOffset(new DateTime()));
	}

	private function syncActivities(int $runId): bool
	{
		$run = $this->runRepository->get($runId);
		if (
			$run === null
			|| $run['authorId'] !== RunRepository::SHARED_AUTHOR_ID
			|| $run['date']->format('Y-m-d') < $this->today()->format('Y-m-d')
		)
		{
			return true;
		}

		return $this->activitySync()->sync($runId, $run['date']);
	}

	/**
	 * @param array<mixed> $values
	 * @return array<int, true>
	 */
	private function selectedDrivers(array $values): array
	{
		$drivers = [];
		foreach ($values as $value)
		{
			if (!is_int($value) && !is_string($value))
			{
				continue;
			}

			$id = (int)$value;
			if ($id > 0 && (is_int($value) || (string)$id === ltrim($value, '0')))
			{
				$drivers[$id] = true;
			}
		}

		return $drivers;
	}

	/**
	 * The issue reads the run, selected visits and preview again under its lock.
	 *
	 * @param array<int, true> $selectedDrivers
	 * @param IssuePreview|null $expected
	 * @return RoadInputs|null null while another request is calculating a required matrix
	 */
	private function prepareRoads(int $runId, ?int $driverId, array $selectedDrivers, ?array $expected): ?array
	{
		$run = $this->runRepository->get($runId);
		if ($run === null || $run['date']->format('Y-m-d') < $this->today()->format('Y-m-d'))
		{
			return ['placeKeys' => [], 'modes' => []];
		}

		$stored = $this->stopRepository->listByRun($runId);
		$scope = $this->stopsOfDrivers($stored, $driverId === null ? $selectedDrivers : [$driverId => true]);
		$selectedDate = $selectedDrivers !== [] && $run['authorId'] === RunRepository::SHARED_AUTHOR_ID
			? $run['date']
			: null;
		$moves = [];
		[$stops] = $this->readIssueStops($scope, $selectedDate, $moves);
		$newStops = $this->unissuedStops($stops);
		$reordered = (new SheetNumbers())->changedDriverIds($stops);
		$drivers = array_values(array_unique([...$newStops, ...$reordered]));
		if ($drivers !== [] && ($expected === null || $this->matchesExpectedIssue($expected, $newStops, $reordered)))
		{
			return $this->planInputReader()->prepareIssueMatrices($runId, $run['date'], [...$stored, ...$stops], $drivers);
		}

		return ['placeKeys' => [], 'modes' => []];
	}

	/**
	 * @template T of SheetStop
	 * @param list<T> $stops
	 * @param array<int, true> $drivers
	 * @return list<T>
	 */
	private function stopsOfDrivers(array $stops, array $drivers): array
	{
		return $drivers === [] ? $stops : array_values(array_filter(
			$stops,
			static fn (array $stop): bool => isset($drivers[$stop['driverId']]),
		));
	}

	/**
	 * @param list<SheetStop> $stops
	 * @return array<int, int> driver id by stop id
	 */
	private function unissuedStops(array $stops): array
	{
		$newStops = [];
		foreach ($stops as $stop)
		{
			if ($stop['issueId'] === null && $stop['driverId'] !== null)
			{
				$newStops[$stop['id']] = $stop['driverId'];
			}
		}

		return $newStops;
	}

	/**
	 * @param IssuePreview|null $expected
	 * @param array<int, true> $selectedDrivers
	 * @param array<mixed> $bases
	 * @param list<SelectedMove> $moves
	 * @param RoadInputs|null $preparedRoads
	 * @param array<int, bool>|null $preparedDrivers null if mobile plans are unavailable on the portal
	 * @return Result|list<int> IDs of drivers that still need to be checked outside the lock, or the issue result
	 */
	private function issueHeld(
		int $runId,
		?int $driverId,
		?array $expected,
		array $selectedDrivers,
		array $bases,
		array &$moves,
		?array $preparedRoads,
		ExecutorPlanPublisher $publisher,
		?array $preparedDrivers,
	): Result|array
	{
		$result = new Result();

		$run = $this->runRepository->get($runId);
		if ($run === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		$allStops = $this->stopRepository->listByRun($runId);
		$scopeDrivers = $driverId === null ? $selectedDrivers : [$driverId => true];
		$scopeStops = $this->stopsOfDrivers($allStops, $scopeDrivers);

		if (
			$selectedDrivers !== []
			&& count(array_unique(array_column($scopeStops, 'driverId'))) !== count($selectedDrivers)
		)
		{
			return $result->addError(new Error('The driver is not valid', DeliveryErrorCode::DRIVER_INVALID));
		}

		if ($run['date']->format('Y-m-d') < $this->today()->format('Y-m-d'))
		{
			return $result->addError(new Error('The date is past', DeliveryErrorCode::DATE_PAST));
		}

		$sharedDate = $run['authorId'] === RunRepository::SHARED_AUTHOR_ID ? $run['date'] : null;
		$selectedDate = $selectedDrivers !== [] ? $sharedDate : null;
		[$stops, $skippedDeleted, $snapshots, $inactiveStops] = $this->readIssueStops(
			$scopeStops,
			$selectedDate,
			$moves,
		);

		$newStops = $this->unissuedStops($stops);

		$reorderedDriverIds = (new SheetNumbers())->changedDriverIds($stops);
		if ($expected !== null && !$this->matchesExpectedIssue($expected, $newStops, $reorderedDriverIds))
		{
			return $result->addError(new Error('The confirmed issue has changed', DeliveryErrorCode::ISSUE_CHANGED));
		}

		$mobileDrivers = [];
		if ($preparedDrivers !== null)
		{
			$issueDrivers = array_values(array_unique([...$newStops, ...$reorderedDriverIds]));
			$missingDrivers = array_values(array_diff($issueDrivers, array_keys($preparedDrivers)));
			if ($missingDrivers !== [])
			{
				return $missingDrivers;
			}

			$mobileDrivers = array_values(array_filter(
				$issueDrivers,
				static fn (int $id): bool => $preparedDrivers[$id],
			));
		}

		$issueErrors = $publisher->validateSheets($stops, $mobileDrivers, $run['date']);
		if ($issueErrors !== [])
		{
			$newStops = array_filter($newStops, static fn (int $id): bool => !isset($issueErrors[$id]));
			$reorderedDriverIds = array_values(array_diff($reorderedDriverIds, array_keys($issueErrors)));
			if ($newStops === [] && $reorderedDriverIds === [])
			{
				return $result->addErrors(array_values($issueErrors));
			}
			$stops = array_values(array_filter(
				$stops,
				static fn (array $stop): bool => !isset($issueErrors[$stop['driverId']]),
			));
			$snapshots = array_intersect_key($snapshots, $newStops);
		}

		$newStopIds = array_keys($newStops);
		// A repeat that only retries the activities keeps the time of the issue the sheets were printed with.
		$sheetDriverIds = array_values(array_unique([...$newStops, ...$reorderedDriverIds]));
		$isIssuing = $sheetDriverIds !== [];
		$planEffects = [];
		if ($isIssuing)
		{
			$shouldCheckCompletion = false;
			if ($run['status'] !== RunRepository::STATUS_ISSUED)
			{
				$canComplete = $this->checkCompletenessBeforeIssue(
					$runId,
					$allStops,
					$scopeDrivers,
					$newStops,
					$sharedDate,
					$inactiveStops,
				);
				if ($canComplete === null)
				{
					return $this->busy();
				}

				// A visit of the shared date can become live or deleted without taking the run lock.
				$shouldCheckCompletion = $sharedDate !== null || $canComplete;
			}

			$mode = $this->routingMode();
			$routing = $this->planIssue(
				$runId,
				$run['date'],
				$mode,
				$stops,
				$newStopIds,
				$sheetDriverIds,
				$bases,
				$preparedRoads,
			);
			if ($routing instanceof Error)
			{
				return $result->addError($routing);
			}

			$settings = new DistributionSettingsRepository();
			if (!$settings->lock())
			{
				return $this->busy();
			}
			try
			{
				if (
					$routing['settingsVersion'] !== hash('sha256', $settings->settingsStamp())
					|| $routing['baseStamp'] !== (new RouteBaseFacts())->stamp()
				)
				{
					return $result->addError(new Error('The routing input has changed', DeliveryErrorCode::BUSY));
				}

				$planEffects = $this->issue(
					$runId,
					$newStopIds,
					$stops,
					$sheetDriverIds,
					$snapshots,
					$reorderedDriverIds !== [],
					$sharedDate,
					$shouldCheckCompletion ? $inactiveStops : null,
					$routing,
					$run['date'],
					$publisher,
					array_values(array_intersect($sheetDriverIds, $mobileDrivers)),
				);
			}
			finally
			{
				$settings->unlock();
			}
			if ($planEffects instanceof Error)
			{
				return $result->addError($planEffects);
			}
		}

		[$plannedVisits, $failedVisits] = $this->planVisits($runId, $stops, $newStopIds);
		[$created, $failed] = $this->createActivities($runId, $run['date'], $stops, $newStopIds);

		// Nothing issued and nothing written again leaves the date as it was: no one is told of a change.
		if ($isIssuing || $plannedVisits + $failedVisits + $created + $failed > 0)
		{
			RunChangeNotifier::getInstance()->addIssuedPlanEffects($run['date'], ...$planEffects);
		}

		$skippedSheets = [];
		foreach ($issueErrors as $driverId => $error)
		{
			$skippedSheets[] = ['driverId' => $driverId, 'code' => (string)$error->getCode()];
		}

		return $result->setData([
			...($issueErrors === [] ? [] : [
				'skippedDriverIds' => array_keys($issueErrors),
				'skippedSheets' => $skippedSheets,
			]),
			'runId' => $runId,
			'activitiesCreated' => $created,
			'activitiesFailed' => $failed + $failedVisits,
			'skippedDeleted' => $skippedDeleted,
		]);
	}

	/**
	 * @param IssuePreview $expected
	 * @param array<int, int> $stops
	 * @param list<int> $reorderedDriverIds
	 */
	private function matchesExpectedIssue(array $expected, array $stops, array $reorderedDriverIds): bool
	{
		$expectedStops = $expected['stops'] ?? null;
		$expectedReorderedDriverIds = $expected['reorderedDriverIds'] ?? null;
		if (!is_array($expectedStops) || !is_array($expectedReorderedDriverIds))
		{
			return false;
		}

		ksort($stops);
		ksort($expectedStops);
		sort($expectedReorderedDriverIds);

		return $stops === $expectedStops && $reorderedDriverIds === $expectedReorderedDriverIds;
	}

	/**
	 * @param list<StoredStop> $scopeStops
	 * @param list<SelectedMove> $moves
	 * @return array{list<StoredStop>, int, array<int, DeliveryActivity>, array<int, int>}
	 */
	private function readIssueStops(array $scopeStops, ?Date $selectedDate, array &$moves): array
	{
		$visitIds = [];
		foreach ($scopeStops as $stop)
		{
			if ($stop['issueId'] === null && $stop['visitId'] !== null)
			{
				$visitIds[$stop['visitId']] = $stop['visitId'];
			}
		}

		if ($visitIds === [])
		{
			return [$scopeStops, 0, [], []];
		}

		try
		{
			$source = $this->activitySource();
			$activities = [];
			foreach (array_chunk($visitIds, self::VISIT_READ_BATCH) as $batch)
			{
				$activities += $source->getByIds($batch);
			}
		}
		catch (\Throwable $error)
		{
			if ($selectedDate !== null)
			{
				throw $error;
			}

			return [$scopeStops, 0, [], []];
		}

		$date = $selectedDate?->format('Y-m-d');
		$syncPlan = new ActivitySyncPlan();
		$stops = [];
		$skippedDeleted = 0;
		$snapshots = [];
		$inactiveStops = [];
		foreach ($scopeStops as $stop)
		{
			if ($stop['issueId'] !== null || $stop['visitId'] === null)
			{
				$stops[] = $stop;

				continue;
			}

			$activity = $activities[$stop['visitId']] ?? null;
			if ($activity === null || $activity['isActivityDeleted'])
			{
				$skippedDeleted++;
				$inactiveStops[$stop['id']] = $stop['visitId'];

				continue;
			}

			if ($selectedDate !== null && $activity['date']->format('Y-m-d') !== $date)
			{
				$inactiveStops[$stop['id']] = $stop['visitId'];
				if ($stop['driverId'] !== null)
				{
					$moves[] = [
						'stopId' => $stop['id'],
						'driverId' => $stop['driverId'],
						'fromDate' => $selectedDate,
						'activity' => $activity,
					];
				}

				continue;
			}

			if ($selectedDate !== null && !$syncPlan->isSameSnapshot($stop, $activity))
			{
				$snapshots[$stop['id']] = $activity;
				// Compare sheet order against the values the issue will freeze.
				$stop['windowFrom'] = $activity['windowFrom'];
				$stop['windowTo'] = $activity['windowTo'];
				$stop['latitude'] = $activity['latitude'];
				$stop['longitude'] = $activity['longitude'];
			}

			$stops[] = $stop;
		}

		return [$stops, $skippedDeleted, $snapshots, $inactiveStops];
	}

	/**
	 * @param list<StoredStop> $allStops
	 * @param array<int, true> $scopeDrivers
	 * @param array<int, int> $newStops by stop id
	 * @param array<int, int> $inactiveStops stop id => visit id
	 * @return bool|null null when completeness cannot be determined
	 */
	private function checkCompletenessBeforeIssue(
		int $runId,
		array $allStops,
		array $scopeDrivers,
		array $newStops,
		?Date $sharedDate,
		array &$inactiveStops,
	): ?bool
	{
		$visitIdsByStop = [];
		foreach ($allStops as $stop)
		{
			$stopId = $stop['id'];
			if ($stop['issueId'] !== null || isset($newStops[$stopId]) || isset($inactiveStops[$stopId]))
			{
				continue;
			}

			if (
				$stop['visitId'] === null
				|| $scopeDrivers === []
				|| ($stop['driverId'] !== null && isset($scopeDrivers[$stop['driverId']]))
			)
			{
				return false;
			}

			$visitIdsByStop[$stopId] = $stop['visitId'];
		}

		$date = $sharedDate?->format('Y-m-d');
		$unreadVisits = [];
		$source = $this->activitySource();
		foreach (array_chunk($visitIdsByStop, self::VISIT_READ_BATCH, true) as $batch)
		{
			try
			{
				$states = $source->activityStatesByIds(array_values($batch));
			}
			catch (\Throwable)
			{
				$unreadVisits += array_fill_keys($batch, true);

				continue;
			}

			foreach ($batch as $stopId => $visitId)
			{
				$state = $states[$visitId] ?? null;
				if ($state !== null && !$state['isActivityDeleted'] && ($date === null || $state['date'] === $date))
				{
					return false;
				}

				$inactiveStops[$stopId] = $visitId;
			}
		}

		if ($unreadVisits === [])
		{
			return true;
		}

		if ($sharedDate !== null)
		{
			try
			{
				if ($this->visitRepository->hasUnrepresentedLiveVisit($runId, $sharedDate))
				{
					return false;
				}
				foreach (array_chunk(array_keys($unreadVisits), self::VISIT_READ_BATCH) as $ids)
				{
					if ($this->visitRepository->hasLiveVisitOnDate($sharedDate, $ids))
					{
						return false;
					}
				}
			}
			catch (\Throwable)
			{
				return null;
			}
		}

		return null;
	}

	/**
	 * @param array<int, int> $inactiveStops stop id => visit id
	 * @return list<int>
	 */
	private function inactiveStopIdsForUpdate(array $inactiveStops): array
	{
		$inactiveStopIds = [];
		// RestoreVisit can relink an activity without holding the run lock.
		asort($inactiveStops);
		foreach (array_chunk($inactiveStops, self::VISIT_READ_BATCH, true) as $batch)
		{
			$states = $this->visitRepository->lockActiveStatesByIds(array_values($batch));
			foreach ($batch as $stopId => $visitId)
			{
				$state = $states[$visitId] ?? null;
				if (
					$state === null
					|| $state['activityId'] === null
					|| $state['isActivityDeleted']
				)
				{
					$inactiveStopIds[] = $stopId;
				}
			}
		}

		return $inactiveStopIds;
	}

	private function busy(): Result
	{
		return (new Result())->addError(new Error('The runs are held by another operation', DeliveryErrorCode::BUSY));
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}

	/**
	 * The plan the issue fixes: the routes of the sheets it issues as they are going to be, every stop of them issued,
	 * the new ones now.
	 *
	 * @param list<StoredStop> $stops the stops of the issue as they were before it
	 * @param list<int> $newStopIds
	 * @param list<int> $sheetDriverIds
	 * @param array<mixed> $bases {@see self::execute()}
	 * @param RoadInputs|null $preparedRoads
	 * @return IssueRouting|Error
	 */
	private function planIssue(
		int $runId,
		Date $date,
		RoutingMode $mode,
		array $stops,
		array $newStopIds,
		array $sheetDriverIds,
		array $bases,
		?array $preparedRoads,
	): array|Error
	{
		$chosen = $this->chosenBases($bases);
		if ($chosen === null)
		{
			return new Error('The start bases are not valid', DeliveryErrorCode::FIELD_INVALID, ['field' => 'bases']);
		}

		$now = $this->now();
		$offset = $this->issuerOffset(new DateTime());
		$issuedAt = DateTime::createFromTimestamp($now->getTimestamp() - $offset);
		$newIds = array_fill_keys($newStopIds, true);
		$sheetDrivers = array_fill_keys($sheetDriverIds, true);
		$routeStops = [];
		foreach ($stops as $stop)
		{
			if ($stop['driverId'] === null || !isset($sheetDrivers[$stop['driverId']]))
			{
				continue;
			}

			if (isset($newIds[$stop['id']]))
			{
				// The issue of this call comes after every earlier one in the order of the group
				$stop['issueId'] = DayPlanInputReader::CURRENT_ISSUE_ID;
				$stop['issuedAt'] = $issuedAt;
			}
			$routeStops[] = $stop;
		}

		$starts = [];
		foreach ($sheetDriverIds as $driverId)
		{
			$starts[$driverId] = $chosen[$driverId] ?? null;
		}

		$data = $this->planInputReader()->read(
			$runId,
			$date,
			$mode === RoutingMode::Roads,
			0,
			DayPlanInputReader::notBefore($date, $now),
			$offset,
			$routeStops,
			$starts,
			storedRowsOnly: true,
			straightWithoutMatrix: true,
			currentInstant: $issuedAt,
		);

		foreach ($starts as $driverId => $baseId)
		{
			$base = $baseId === null ? null : ($data->facts->bases()[$baseId] ?? null);
			if (
				$baseId !== null
				&& $baseId !== 0
				&& !isset($data->fixes[$driverId])
				&& ($base === null || !$base['mode']->isStart())
			)
			{
				return $this->baseNotFound();
			}
		}

		$roadInputs = $data->roadInputs;
		if (
			$roadInputs !== null
			&& ($preparedRoads === null
				|| array_diff($roadInputs['placeKeys'], $preparedRoads['placeKeys']) !== []
				|| array_diff($roadInputs['modes'], $preparedRoads['modes']) !== [])
		)
		{
			return new Error('The routing input has changed', DeliveryErrorCode::BUSY);
		}

		return $this->routingOf($data);
	}

	/**
	 * @return IssueRouting
	 */
	private function routingOf(DayPlanData $data): array
	{
		$routing = [
			'times' => [],
			'unfixedIds' => [],
			'routes' => [],
			'startBaseIds' => [],
			'settingsVersion' => $data->settingsVersion,
			'baseStamp' => $data->facts->stamp,
		];
		if ($data->input === null)
		{
			return $routing;
		}

		$timeZones = array_column($data->input->drivers, 'timeZone', 'driverId');
		foreach ((new DayPlanner())->plan($data->input) as $driverId => $plan)
		{
			$source = $plan->source === PlanInput::SOURCE_STRAIGHT
				? StopRepository::PLAN_SOURCE_STRAIGHT
				: StopRepository::PLAN_SOURCE_ROADS
			;
			$routeSource = $source;
			foreach ($plan->stops as $stopPlan)
			{
				if ($stopPlan->fixed)
				{
					// The stops that keep the times of an earlier issue keep the way they were counted too (Р33, Р40)
					$keptSource = $data->planTimes[$stopPlan->id]['source'] ?? null;
					$routeSource = $keptSource === StopRepository::PLAN_SOURCE_STRAIGHT ? $keptSource : $routeSource;
				}
				elseif ($stopPlan->arrival === null || $stopPlan->departure === null)
				{
					$routing['unfixedIds'][] = $stopPlan->id;
				}
				else
				{
					$routing['times'][$source][$stopPlan->id] = [
						'arrival' => $stopPlan->arrival,
						'departure' => $stopPlan->departure,
					];
				}
			}

			$startBaseId = null;
			foreach ($plan->bases as $row)
			{
				$startBaseId = $row->kind === BasePlan::KIND_START ? $row->base['id'] : $startBaseId;
			}

			$isFixed = $plan->end !== null;
			$routing['routes'][$driverId] = [
				'fix' => !$isFixed ? null : [
					'baseId' => $startBaseId,
					'start' => $plan->start,
					'end' => (int)$plan->end,
					'meters' => $plan->meters,
					'travelSeconds' => $plan->travelSeconds,
					'source' => $routeSource,
					'mode' => $plan->travelMode,
					'dayTo' => $plan->dayTo ?? $data->input->dayTo,
					'timeZone' => $timeZones[$driverId] ?? null,
				],
				'rows' => $isFixed ? $this->routeRows($plan, $data->snapshots[$driverId] ?? [], $data->facts) : [],
			];
			if ($isFixed && $startBaseId !== null && !isset($data->fixes[$driverId]))
			{
				$routing['startBaseIds'][] = $startBaseId;
			}
		}

		return $routing;
	}

	/**
	 * The rows of the bases of a route as the issue keeps them: a base the route was issued with as it was then,
	 * another one as it is now.
	 *
	 * @param list<RouteBaseRow> $snapshot
	 * @return list<RouteBaseRow>
	 */
	private function routeRows(DriverPlan $plan, array $snapshot, DayBaseFacts $facts): array
	{
		$rows = [];
		foreach ($plan->bases as $sort => $row)
		{
			$base = $facts->routedBase($row->base, $snapshot);
			$rows[] = [
				'kind' => match ($row->kind)
				{
					BasePlan::KIND_GATE => 'gate',
					BasePlan::KIND_FINISH => 'finish',
					default => 'start',
				},
				'sort' => $sort,
				'beforeStopId' => $row->beforeStopId,
				'baseId' => $row->base['id'],
				'mode' => $base['mode'],
				'title' => $base['title'],
				'address' => $base['address'],
				'latitude' => $base['latitude'],
				'longitude' => $base['longitude'],
				'planAt' => $row->at,
			];
		}

		return $rows;
	}

	/**
	 * @param array<mixed> $bases {@see self::execute()}
	 * @return array<int, int>|null the base by driver id, 0 — «Без базы»; null when a pair is not valid
	 */
	private function chosenBases(array $bases): ?array
	{
		$chosen = [];
		foreach ($bases as $driverId => $baseId)
		{
			$driver = $this->idOf($driverId);
			$base = $this->idOf($baseId);
			if ($driver === null || $driver === 0 || $base === null)
			{
				return null;
			}

			$chosen[$driver] = $base;
		}

		return $chosen;
	}

	/**
	 * @return int|null a whole number not below zero, null for anything else
	 */
	private function idOf(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value >= 0 ? $value : null;
		}

		return is_string($value) && preg_match('/^\d{1,10}$/', $value) ? (int)$value : null;
	}

	/**
	 * @param list<int> $stopIds the stops that are not issued yet
	 * @param list<StoredStop> $stops the stops of the issue as they were before it
	 * @param list<int> $sheetDriverIds the drivers whose sheets are issued: those with new stops or a changed order
	 * @param array<int, DeliveryActivity> $snapshots by stop id
	 * @param array<int, int>|null $inactiveStops stop id => visit id when completion should be checked
	 * @param IssueRouting $routing the plan the issue fixes
	 * @param list<int> $mobileDrivers
	 * @return list<int>|Error the effects due today or a refusal when a start base is no longer available
	 */
	private function issue(
		int $runId,
		array $stopIds,
		array $stops,
		array $sheetDriverIds,
		array $snapshots,
		bool $hasReissue,
		?Date $sharedDate,
		?array $inactiveStops,
		array $routing,
		Date $date,
		ExecutorPlanPublisher $publisher,
		array $mobileDrivers,
	): array|Error
	{
		$sheetDrivers = array_fill_keys($sheetDriverIds, true);
		$sheetStops = array_values(array_filter(
			$stops,
			static fn (array $stop): bool => $stop['driverId'] !== null && isset($sheetDrivers[$stop['driverId']]),
		));

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			if (!$this->lockStartBases($routing['startBaseIds']))
			{
				$connection->rollbackTransaction();

				return $this->baseNotFound();
			}

			foreach ($snapshots as $stopId => $activity)
			{
				$this->stopRepository->refreshSnapshot($stopId, $activity, $runId);
			}
			$issueId = $this->issueRepository->create($runId, $this->userId);
			$markedCount = $this->stopRepository->markIssued($stopIds, $issueId, $runId);
			if (
				$inactiveStops !== null
				&& ($markedCount > 0 || $hasReissue)
				&& !$this->hasPendingStopsAfterIssue($runId, $sharedDate, $inactiveStops)
			)
			{
				$this->runRepository->setStatus($runId, RunRepository::STATUS_ISSUED);
			}
			$this->stopRepository->clearSheetMarks($runId, $sheetDriverIds);
			$this->stopRepository->setSheetNumbers(
				$runId,
				(new SheetNumbers())->sheetAfterIssue($this->withIssue($sheetStops, $stopIds, $issueId), $stopIds),
			);
			$this->fixRoutes($runId, $issueId, $routing);
			$planEffects = $publisher->recordIssue($date, $this->userId, $sheetStops, $stopIds, $mobileDrivers);
			$connection->commitTransaction();

			return $planEffects;
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	/**
	 * @param IssueRouting $routing
	 */
	private function fixRoutes(int $runId, int $issueId, array $routing): void
	{
		foreach ($routing['times'] as $source => $times)
		{
			$this->stopRepository->setPlanTimes($times, $source);
		}
		$this->stopRepository->clearPlanTimes($routing['unfixedIds']);
		(new RouteFixRepository())->replaceMany($runId, array_map(
			static fn (array $route): ?array => $route['fix'] === null ? null : $route['fix'] + ['issueId' => $issueId],
			$routing['routes'],
		));
		(new RouteBaseRepository())->replaceMany($runId, $issueId, array_map(
			static fn (array $route): array => $route['rows'],
			$routing['routes'],
		));
	}

	/**
	 * @param list<int> $baseIds
	 */
	private function lockStartBases(array $baseIds): bool
	{
		$modes = (new BaseRepository())->lockModes($baseIds);
		foreach ($baseIds as $baseId)
		{
			if (!isset($modes[$baseId]) || !$modes[$baseId]->isStart())
			{
				return false;
			}
		}

		return true;
	}

	private function baseNotFound(): Error
	{
		return new Error('The start base is not found', DeliveryErrorCode::BASE_NOT_FOUND);
	}

	/**
	 * @param array<int, int> $inactiveStops stop id => visit id
	 */
	private function hasPendingStopsAfterIssue(int $runId, ?Date $sharedDate, array $inactiveStops): bool
	{
		if ($sharedDate === null)
		{
			return $this->stopRepository->hasUnissuedStops($runId, $this->inactiveStopIdsForUpdate($inactiveStops));
		}

		return $this->stopRepository->hasUnissuedLegacyStops($runId)
			|| $this->visitRepository->hasPendingLiveVisitForUpdate($runId, $sharedDate)
		;
	}

	/**
	 * @param list<StoredStop> $stops
	 * @param list<int> $stopIds
	 * @return list<StoredStop>
	 */
	private function withIssue(array $stops, array $stopIds, int $issueId): array
	{
		$stopIds = array_fill_keys($stopIds, true);
		foreach ($stops as &$stop)
		{
			if (isset($stopIds[$stop['id']]))
			{
				$stop['issueId'] = $issueId;
			}
		}
		unset($stop);

		return $stops;
	}

	/**
	 * A deal the caller cannot read or that is gone has no manager to give the activity to: its stop fails. A claim
	 * left behind and a failed stop are looked up in CRM by the mark of the stop, among the activities of its deal the
	 * caller may read, before anything is created for them. A stop that is not claimed is skipped, and a stop that is
	 * not issued gets nothing.
	 *
	 * @param list<StoredStop> $stops the stops of the issue as they were before it
	 * @param list<int> $newStopIds the stops issued by this call
	 * @return array{int, int} the numbers of the activities created, those found included, and failed
	 */
	private function createActivities(int $runId, Date $date, array $stops, array $newStopIds): array
	{
		$newIds = array_fill_keys($newStopIds, true);
		$pendingStops = array_values(array_filter(
			$stops,
			static fn (array $stop): bool => ($stop['issueId'] !== null || isset($newIds[$stop['id']]))
				&& $stop['visitId'] === null
				&& $stop['activityId'] === null
				&& $stop['dealId'] > 0,
		));
		if ($pendingStops === [])
		{
			return [0, 0];
		}

		$created = 0;
		$failed = 0;

		$deals = $this->dealReader()->byIds($this->userId, array_column($pendingStops, 'dealId'));
		$writer = $this->activityWriter();

		$claimed = array_fill_keys($this->stopRepository->claimedIds($runId), true);
		$dealIdsByStop = [];
		foreach ($pendingStops as $stop)
		{
			if (isset($claimed[$stop['id']]) || $stop['crmMark'] === StopRepository::CRM_MARK_FAILED)
			{
				$dealIdsByStop[$stop['id']] = $stop['dealId'];
			}
		}

		$foundActivityIds = $dealIdsByStop === [] ? [] : $writer->findByStops($this->userId, $dealIdsByStop);
		$checked = array_fill_keys(array_keys($dealIdsByStop), true);

		foreach ($pendingStops as $stop)
		{
			if (isset($checked[$stop['id']]))
			{
				if ($foundActivityIds === null)
				{
					$this->stopRepository->setCrmMark($stop['id'], null, StopRepository::CRM_MARK_FAILED);
					$failed++;

					continue;
				}

				$foundActivityId = $foundActivityIds[$stop['id']] ?? null;
				if ($foundActivityId !== null)
				{
					$this->stopRepository->setCrmMark($stop['id'], $foundActivityId, StopRepository::CRM_MARK_CREATED);
					$created++;

					continue;
				}
			}

			// A claim left behind is taken over as it is: claiming it again would fail.
			if (!isset($claimed[$stop['id']]) && !$this->stopRepository->claimForActivity($stop['id'], $runId))
			{
				continue;
			}

			$responsibleId = $deals[$stop['dealId']]['assignedById'] ?? null;
			$activityId = $responsibleId === null
				? null
				: $writer->create(
					$stop['dealId'],
					$responsibleId,
					$this->userId,
					$this->deadline($date, $stop['windowTo']),
					$stop['id'],
				)
			;

			if ($activityId === null)
			{
				$this->stopRepository->setCrmMark($stop['id'], null, StopRepository::CRM_MARK_FAILED);
				$failed++;
			}
			else
			{
				$this->stopRepository->setCrmMark($stop['id'], $activityId, StopRepository::CRM_MARK_CREATED);
				$created++;
			}
		}

		return [$created, $failed];
	}

	/**
	 * Writes the issue to the visits of the stops issued by this call, of the failed ones and of those a broken issue
	 * left claimed: the initial status planned and the event `issued`. Claiming the stop first gives the visit one event
	 * of the issue at most; the visits of the claimed stops are written in one batch
	 * ({@see DeliveryActivitySource::issue()}), then the claim is cleared on each stop whose visit is written, and a
	 * visit that is not written leaves its stop failed for the next issue.
	 *
	 * @param list<StoredStop> $stops the stops of the issue as they were before it
	 * @param list<int> $newStopIds the stops issued by this call
	 * @return array{int, int} the numbers of the visits whose issue is written and is not
	 */
	private function planVisits(int $runId, array $stops, array $newStopIds): array
	{
		$claimed = array_fill_keys($this->stopRepository->claimedIds($runId), true);
		$newIds = array_fill_keys($newStopIds, true);
		$visitStops = array_values(array_filter(
			$stops,
			static fn (array $stop): bool => $stop['visitId'] !== null
				&& $stop['activityId'] === null
				&& (
					isset($newIds[$stop['id']])
					|| isset($claimed[$stop['id']])
					|| $stop['crmMark'] === StopRepository::CRM_MARK_FAILED
				),
		));
		if ($visitStops === [])
		{
			return [0, 0];
		}

		$driverIds = [];
		$claimedStops = [];
		foreach ($visitStops as $stop)
		{
			if (!isset($claimed[$stop['id']]) && !$this->stopRepository->claimForActivity($stop['id'], $runId))
			{
				continue;
			}

			$driverIds[(int)$stop['visitId']] = (int)$stop['driverId'];
			$claimedStops[] = $stop;
		}

		if ($driverIds === [])
		{
			return [0, 0];
		}

		// Commit the visit issue and the release of the claims together to avoid recording the issue twice.
		$source = $this->activitySource();
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			// Executor marks lock the stop before the visit.
			$this->stopRepository->listForUpdate($runId, array_column($claimedStops, 'id'));
			$failedVisitIds = array_flip($source->issue($driverIds, $this->userId));
			$failed = 0;
			foreach ($claimedStops as $stop)
			{
				$isPlanned = !isset($failedVisitIds[(int)$stop['visitId']]);
				$this->stopRepository->setCrmMark(
					$stop['id'],
					null,
					$isPlanned ? StopRepository::CRM_MARK_NONE : StopRepository::CRM_MARK_FAILED,
				);
				if (!$isPlanned)
				{
					$failed++;
				}
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return [count($claimedStops) - $failed, $failed];
	}

	/**
	 * The deadline in the time of the server: the offset of the caller is taken at the deadline read by the clock of
	 * the server, so the summer time of the date of the runs counts.
	 */
	private function deadline(Date $date, ?int $windowTo): DateTime
	{
		$deadline = new ActivityDeadline();

		return $deadline->compute($date, $windowTo, $this->issuerOffset($deadline->compute($date, $windowTo, 0)));
	}
}
