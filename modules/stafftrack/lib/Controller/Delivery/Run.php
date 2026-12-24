<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\ContentType;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\DisablePrefilters;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Web\Json;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\DeliveriesUnavailableFilter;
use Bitrix\StaffTrack\Internal\Integration\Crm\VisitActivityCompletionUnavailable;
use Bitrix\StaffTrack\Internal\Integration\UI\DeliveriesGrid\DayGrid;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Filter\FilterCriteria;
use Bitrix\StaffTrack\Internal\Service\Delivery\UserCards;
use Bitrix\StaffTrack\Public\Command\Delivery\AssignDriver;
use Bitrix\StaffTrack\Public\Command\Delivery\Distribute;
use Bitrix\StaffTrack\Public\Command\Delivery\MarkSheetsPrinted;
use Bitrix\StaffTrack\Public\Command\Delivery\MarkStops;
use Bitrix\StaffTrack\Public\Command\Delivery\MoveStop;
use Bitrix\StaffTrack\Public\Command\Delivery\MoveVisitDate;
use Bitrix\StaffTrack\Public\Command\Delivery\OpenRun;
use Bitrix\StaffTrack\Public\Command\Delivery\PinStop;
use Bitrix\StaffTrack\Public\Command\Delivery\QueuedRouteOptimization;
use Bitrix\StaffTrack\Public\Command\Delivery\ReorderStops;
use Bitrix\StaffTrack\Public\Command\Delivery\ReturnStops;
use Bitrix\StaffTrack\Public\Command\Delivery\SaveDistributionParams;
use Bitrix\StaffTrack\Public\Command\Delivery\SaveExecutorRouteSettings;
use Bitrix\StaffTrack\Public\Command\Delivery\SaveRouteParams;
use Bitrix\StaffTrack\Public\Command\Delivery\SetDriverColor;
use Bitrix\StaffTrack\Public\Command\Delivery\SetDriverDayOff;
use Bitrix\StaffTrack\Public\Command\Delivery\UnassignDriver;
use Bitrix\StaffTrack\Public\Command\Delivery\UpdateStop;
use Bitrix\StaffTrack\Public\Command\Delivery\WatchRunChanges;
use Bitrix\StaffTrack\Public\Provider\Delivery\DayProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\DayRoutingProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\DeliveryCountersProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\DistributionPreviewProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\DriverDayOffProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\ExecutorProofContext;
use Bitrix\StaffTrack\Public\Provider\Delivery\ExecutorProofProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\RouteSettingsProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\RunProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\StopCandidatesProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\VisitSearchProvider;

/**
 * Runs of the deliveries section: stafftrack.Delivery.Run.*. The defaults of the base controller (Authentication,
 * Csrf) stay, the section filter is appended to them, and the actions that change state are bound to POST.
 *
 * Dates come as `YYYY-MM-DD`; a date in any other form is refused as a missing parameter.
 *
 * The runs send the edit of a stop as a JSON body: the engine binds such a body to the arguments of an action only
 * through the content type filter, which keeps the form data as well. A JSON body keeps an empty list, which the form
 * data drops (an edit that removes every product).
 */
class Run extends Controller
{
	private const CONTENT_TYPES = [
		ActionFilter\ContentType::JSON,
		'application/x-www-form-urlencoded',
		'multipart/form-data',
	];
	private const MOVE_VISIT_BATCH_SIZE = 50;
	private const DAY_OFF_BATCH_SIZE = 50;
	private const MOVE_VISIT_BATCH_BUDGET = 10;

	private int $userId;

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new DeliveriesUnavailableFilter(),
		];
	}

	protected function init(): void
	{
		parent::init();

		$this->userId = (int)CurrentUser::get()->getId();
	}

	/**
	 * @param string $from `YYYY-MM-DD`; today in the time zone of the user when empty
	 * @return array{runs: array}|null
	 */
	#[CloseSession]
	public function listAction(string $from = '', string $to = ''): ?array
	{
		$fromDate = null;
		if ($from !== '')
		{
			$fromDate = $this->readDate($from);
			if ($fromDate === null)
			{
				return null;
			}
		}

		$toDate = null;
		if ($to !== '')
		{
			$toDate = $this->readDate($to);
			if ($toDate === null)
			{
				return null;
			}
		}

		return ['runs' => $this->provider()->list($fromDate, $toDate)];
	}

	/**
	 * The steps of the process over every date, whatever the date the user looks at.
	 *
	 * @return array{
	 *     counters: array{unassigned: int, awaitingIssue: int, awaitingMarks: int},
	 *     windows: array<string, array{from: string, to: string}>,
	 * }
	 */
	#[CloseSession]
	public function countersAction(): array
	{
		return $this->countersProvider()->getWithWindows();
	}

	/**
	 * The points of every date the search, the drivers, the step and the zones of the page pick, by date: the dates of
	 * the calendar to go to.
	 *
	 * @param string $step one of {@see VisitSearchProvider::STEPS}; empty — every point; another step is refused
	 * @return array{count: int, dates: list<array{date: string, count: int}>}|null
	 */
	#[CloseSession]
	#[ContentType([null, ...self::CONTENT_TYPES])]
	public function findAction(
		string $query = '',
		array $driverIds = [],
		string $step = '',
		array $zoneIds = [],
		?array $criteria = null,
	): ?array
	{
		if ($criteria !== null)
		{
			$filter = $this->readFilter($query, $criteria);

			try
			{
				return $filter === null ? null : $this->visitSearchProvider()->findWithCriteria($filter);
			}
			catch (VisitActivityCompletionUnavailable $error)
			{
				$this->addError(new Error($error->getMessage(), DeliveryErrorCode::CRM_READ_FAILED));

				return null;
			}
		}

		if ($step !== '' && !in_array($step, VisitSearchProvider::STEPS, true))
		{
			$this->addError(new Error('The step is unknown', self::ERROR_REQUIRED_PARAMETER));

			return null;
		}

		return $this->visitSearchProvider()->find(
			$query,
			$this->readIds($driverIds),
			$step === '' ? null : $step,
			$this->readIds($zoneIds),
		);
	}

	/**
	 * @return array{run: array}|null
	 */
	#[CloseSession]
	public function getAction(int $runId, bool $isChanged = false): ?array
	{
		return $this->answerWithRun($runId, $isChanged);
	}

	/**
	 * The day of any date, past ones included, read without a sync. A day read again because its change came by pull
	 * is read on the master: the change is written just before, and a replica may lag behind it.
	 *
	 * @param string $date `YYYY-MM-DD`
	 * @param int $fresh 1 — the day is read again after its change
	 * @return array|null {date, run, looseVisits, passedStopIds, drivers} as {@see DayProvider::get()} gives them;
	 *     `run` is null when the date has no runs. With the routes on, `routing` — the routes of the date as
	 *     {@see DayRoutingProvider::forDay()} gives them without waiting for the roads
	 */
	#[CloseSession]
	#[ContentType([null, ...self::CONTENT_TYPES])]
	public function getDayAction(string $date, int $fresh = 0, ?array $criteria = null, string $query = ''): ?array
	{
		$dayDate = $this->readDate($date);
		if ($dayDate === null)
		{
			return null;
		}

		if ($fresh === 1)
		{
			return $this->readFromMaster(fn (): ?array => $this->readDay($dayDate, $criteria, $query));
		}

		return $this->readDay($dayDate, $criteria, $query);
	}

	/**
	 * The plan of the routes of a date with the deadline of a logist for the roads (PRD Д-18): the page asks it when
	 * the day came with the plan pending.
	 *
	 * @param string $date `YYYY-MM-DD`
	 * @param int $fresh 1 — the plan is read again after a change to the day
	 * @return array{routing: array}|null as {@see DayRoutingProvider::forDay()} gives it
	 */
	#[CloseSession]
	public function getPlanAction(string $date, int $fresh = 0): ?array
	{
		$planDate = $this->readDate($date);
		if ($planDate === null)
		{
			return null;
		}

		$read = fn (): array => $this->dayRoutingProvider()->forDay($planDate, DayRoutingProvider::DEADLINE_SECONDS);

		return ['routing' => $fresh === 1 ? $this->readFromMaster($read) : $read()];
	}

	/**
	 * «Пересчитать по дорогам» of the menu of a day: the roads of the date are asked again with the deadline of a
	 * logist.
	 *
	 * @param string $date `YYYY-MM-DD`
	 * @return array{routing: array}|null as {@see self::getPlanAction()}
	 */
	#[CloseSession]
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function recalcRoadsAction(string $date): ?array
	{
		$planDate = $this->readDate($date);
		if ($planDate === null)
		{
			return null;
		}

		return ['routing' => $this->dayRoutingProvider()->forDay(
			$planDate,
			DayRoutingProvider::DEADLINE_SECONDS,
			retryRoads: true,
		)];
	}

	/**
	 * The road geometry of the legs of the route of a driver (PRD Р31): one request of the missing ones per call.
	 *
	 * @param string $date `YYYY-MM-DD`
	 * @return array{legs: array<string, ?string>}|null as {@see DayRoutingProvider::legsOf()} gives them
	 */
	#[CloseSession]
	public function routeLegsAction(string $date, int $driverId, ?string $expectedTravelMode = null): ?array
	{
		$legsDate = $this->readDate($date);
		if ($legsDate === null)
		{
			return null;
		}

		return ['legs' => $this->dayRoutingProvider()->legsOf($legsDate, $driverId, $expectedTravelMode)];
	}

	/**
	 * @param array<array-key, mixed> $expectedModes visible drivers and their travel profiles on the map
	 * @param array<array-key, mixed>|null $missingLegKeys missing leg keys by driver, preferred keys first
	 * @return array{legsByDriver: array<int, array<string, ?string>>, deferredDriverIds: list<int>,
	 *     resumeLegKeys?: array<int, string>}|null
	 */
	#[CloseSession]
	#[ContentType([null, ...self::CONTENT_TYPES])]
	public function routeLegsForDriversAction(string $date, array $expectedModes, ?array $missingLegKeys = null): ?array
	{
		$legsDate = $this->readDate($date);
		if ($legsDate === null)
		{
			return null;
		}
		foreach ($expectedModes as $driverId => $mode)
		{
			if (!is_int($driverId) || $driverId <= 0 || !DistributionSettingsRepository::isMode($mode))
			{
				$this->addError(new Error('Invalid driver or travel mode', self::ERROR_REQUIRED_PARAMETER));

				return null;
			}
		}
		foreach ($missingLegKeys ?? [] as $driverId => $keys)
		{
			if (
				!isset($expectedModes[$driverId])
				|| !is_array($keys)
				|| !array_is_list($keys)
				|| count(array_filter($keys, 'is_string')) !== count($keys)
			)
			{
				$this->addError(new Error('Invalid route leg keys', self::ERROR_REQUIRED_PARAMETER));

				return null;
			}
		}

		return $this->dayRoutingProvider()->legsForDriversWithDeferred($legsDate, $expectedModes, $missingLegKeys);
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function setListGroupsCollapsedAction(array $groupIds, int $collapsed): ?array
	{
		if (
			!in_array($collapsed, [0, 1], true)
			|| !(new DayGrid())->setGroupsCollapsed($groupIds, $collapsed === 1)
		)
		{
			$this->addError(new Error('Invalid list group state', 'INVALID_LIST_GROUP_STATE'));

			return null;
		}

		return ['saved' => true];
	}

	/**
	 * Syncs the runs of a date that is not past and answers its day read on the master; a date without visits gets
	 * no runs, and its `run` is null.
	 *
	 * @param string $date `YYYY-MM-DD`
	 * @return array|null {date, run, looseVisits, passedStopIds, synced} and `routing`; error
	 *     {@see DeliveryErrorCode::DATE_PAST}
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function openAction(string $date): ?array
	{
		$runDate = $this->readDate($date);
		if ($runDate === null)
		{
			return null;
		}

		$result = $this->openRunCommand()->execute($runDate);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->readFromMaster(fn (): ?array => $this->withRouting(
			$this->dayProvider()->get($runDate) + ['synced' => (bool)$result->getData()['synced']],
			$runDate,
		));
	}

	/**
	 * "Move to another date and time" of an unissued visit, with a stop or without one: the one edit of a past date
	 * besides the marks. The window comes as a JSON body, which keeps its end without a time.
	 *
	 * @param string $date `YYYY-MM-DD`, today of the user or later
	 * @param string $expectedDate the date of the visit the logist saw
	 * @param array|null $window `{from, to}` as in the edit of a visit; none keeps the window of the visit
	 * @param array|null $expectedWindow the window of the visit the logist saw: a window without it is refused as
	 *     {@see DeliveryErrorCode::FIELD_INVALID} with `customData.field` `window`
	 * @return array{visitId: int, date: string}|null errors of {@see MoveVisitDate::execute()}
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	#[ContentType(self::CONTENT_TYPES)]
	public function moveVisitAction(
		int $visitId,
		string $date,
		string $expectedDate,
		?array $window = null,
		?array $expectedWindow = null,
		bool $returnIssued = false,
	): ?array
	{
		$result = $this->moveVisitDateCommand()->execute(
			$visitId,
			$date,
			$expectedDate,
			$window,
			$expectedWindow,
			returnIssued: $returnIssued,
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return [
			'visitId' => (int)$result->getData()['visitId'],
			'date' => (string)$result->getData()['date'],
		];
	}

	/**
	 * @param array<mixed> $visitIds
	 * @return array{movedIds: list<int>, failedIds: list<int>, unconfirmedIds: list<int>, deferredIds: list<int>}|null
	 */
	#[CloseSession]
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	#[ContentType(self::CONTENT_TYPES)]
	public function moveVisitsAction(
		array $visitIds,
		string $date,
		string $expectedDate,
		bool $onlyUnassigned = false,
		bool $returnIssued = false,
	): ?array
	{
		if (!array_is_list($visitIds) || $visitIds === [] || count($visitIds) > self::MOVE_VISIT_BATCH_SIZE)
		{
			$this->addError(new Error('Invalid visit batch size', self::ERROR_REQUIRED_PARAMETER));

			return null;
		}

		$ids = [];
		foreach ($visitIds as $value)
		{
			$id = is_int($value) || is_string($value) ? (int)$value : 0;
			if ($id <= 0 || (is_string($value) && (string)$id !== $value))
			{
				$this->addError(new Error('Invalid visit ID', self::ERROR_REQUIRED_PARAMETER));

				return null;
			}
			$ids[$id] = true;
		}

		$movedIds = [];
		$failedIds = [];
		$unconfirmedIds = [];
		$deferredIds = [];
		$command = $this->moveVisitDateCommand();
		$deadline = microtime(true) + self::MOVE_VISIT_BATCH_BUDGET;
		$ids = array_keys($ids);
		foreach ($ids as $index => $visitId)
		{
			if ($index > 0 && microtime(true) >= $deadline)
			{
				$deferredIds = array_slice($ids, $index);

				break;
			}

			try
			{
				$moved = $command->execute(
					$visitId,
					$date,
					$expectedDate,
					onlyUnassigned: $onlyUnassigned,
					returnIssued: $returnIssued,
				);
				if ($moved->isSuccess())
				{
					$movedIds[] = $visitId;
				}
				else
				{
					$failedIds[] = $visitId;
				}
			}
			catch (\Exception $error)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($error);
				$unconfirmedIds[] = $visitId;
			}
		}

		return [
			'movedIds' => $movedIds,
			'failedIds' => $failedIds,
			'unconfirmedIds' => $unconfirmedIds,
			'deferredIds' => $deferredIds,
		];
	}

	/**
	 * The date and the stop a link to the visit opens.
	 *
	 * @return array{date: string, stopId: int|null}|null as {@see DayProvider::locate()} gives it; error
	 *     {@see DeliveryErrorCode::VISIT_NOT_FOUND} when the visit is not active or is removed from its date
	 */
	#[CloseSession]
	public function locateVisitAction(int $visitId): ?array
	{
		$place = $this->dayProvider()->locate($visitId);
		if ($place === null)
		{
			$this->addError(new Error('The visit is not found', DeliveryErrorCode::VISIT_NOT_FOUND));

			return null;
		}

		return $place;
	}

	#[CloseSession]
	public function getExecutorProofAction(int $visitId): ?array
	{
		$context = ExecutorProofContext::forDeliveries($this->userId, $visitId);
		$proof = (new ExecutorProofProvider())->get($context);
		if ($proof === null)
		{
			$this->addError(new Error('The executor proof is not found', DeliveryErrorCode::VISIT_NOT_FOUND));
		}

		return $proof;
	}

	#[CloseSession]
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_GET])]
	#[DisablePrefilters([ActionFilter\Csrf::class])]
	public function getExecutorProofFileAction(int $visitId, int $fileId, string $disposition): ?HttpResponse
	{
		$context = ExecutorProofContext::forDeliveries($this->userId, $visitId);
		$file = (new ExecutorProofProvider())->getFile($context, $fileId, $disposition);
		if ($file === null)
		{
			$this->addError(new Error('The executor proof file is not found', DeliveryErrorCode::VISIT_NOT_FOUND));
		}

		return $file;
	}

	/**
	 * The driver of a stop from the choice of the driver or the drag onto his row. The place of the stop is protected
	 * as the order of the logist (PRD Р23): the one of the choice, or by Д-10 for the drag ({@see AssignDriver}).
	 *
	 * @param int|null $position the place from the choice of the driver: `route.position` of the candidate; null —
	 *     the drag onto the row of the driver
	 * @param int|null $expectedRunId the run the stop was selected on
	 * @return array{run: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function assignDriverAction(
		int $stopId,
		int $driverId,
		int $expectedDriverId = 0,
		?int $position = null,
		bool $returnIssued = false,
		?int $expectedRunId = null,
	): ?array
	{
		return $this->answerWithRunOf(
			(new AssignDriver($this->userId))
				->execute($stopId, $driverId, $expectedDriverId, $position, $returnIssued, $expectedRunId),
		);
	}

	/**
	 * @return array{run: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function setDriverColorAction(int $runId, int $driverId, string $color): ?array
	{
		return $this->answerWithRunOf((new SetDriverColor($this->userId))->execute($runId, $driverId, $color));
	}

	/**
	 * @param array $marks stop id => `{status, reason?, expectedIssueId}` with the issue the user saw
	 * @param string|null $markPayload JSON list of marks grouped by status and reason for the page-leave beacon
	 * @return array{failedStopIds: list<int>, skippedStopIds: list<int>, stops: list<array>}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function markStopsAction(int $runId, array $marks = [], ?string $markPayload = null): ?array
	{
		if ($marks !== [] && $markPayload !== null)
		{
			$this->addError(new Error('Conflicting mark formats', DeliveryErrorCode::FIELD_INVALID));

			return null;
		}

		$markGroups = [];
		if ($markPayload !== null)
		{
			try
			{
				$markGroups = Json::decode($markPayload);
			}
			catch (ArgumentException)
			{
				$markGroups = null;
			}

			if (!is_array($markGroups) || !array_is_list($markGroups) || $markGroups === [])
			{
				$this->addError(new Error('The mark payload is invalid', DeliveryErrorCode::FIELD_INVALID));

				return null;
			}
		}

		foreach ($markGroups as $group)
		{
			if (!is_array($group) || !is_array($group['issues'] ?? null) || $group['issues'] === [])
			{
				$this->addError(new Error('The mark group is invalid', DeliveryErrorCode::FIELD_INVALID));

				return null;
			}

			foreach ($group['issues'] as $stopId => $issueId)
			{
				if (isset($marks[$stopId]))
				{
					$this->addError(new Error('A stop has multiple marks', DeliveryErrorCode::FIELD_INVALID));

					return null;
				}

				$marks[$stopId] = [
					'status' => $group['status'] ?? null,
					'reason' => $group['reason'] ?? null,
					'expectedIssueId' => $issueId,
				];
			}
		}

		$normalizedMarks = [];
		foreach ($marks as $stopId => $mark)
		{
			if (is_string($mark) || (is_array($mark) && !array_key_exists('expectedIssueId', $mark)))
			{
				$this->addError(new Error('The mark must identify the issue', DeliveryErrorCode::STOP_CHANGED));

				return null;
			}

			$status = $mark['status'] ?? null;
			$reason = $mark['reason'] ?? null;
			$issueId = $mark['expectedIssueId'] ?? null;
			$validIssue = is_int($issueId) && $issueId > 0
				|| is_string($issueId) && preg_match('/^[1-9][0-9]{0,9}$/D', $issueId) === 1;
			if (
				!is_int($stopId) || $stopId <= 0
				|| !is_string($status)
				|| ($reason !== null && !is_string($reason))
				|| !$validIssue
			)
			{
				$this->addError(new Error('The mark is invalid', DeliveryErrorCode::FIELD_INVALID));

				return null;
			}

			$normalizedMarks[$stopId] = ['status' => $status, 'reason' => $reason, 'expectedIssueId' => (int)$issueId];
		}

		$result = (new MarkStops($this->userId))->execute($runId, $normalizedMarks);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return [
			'failedStopIds' => $result->getData()['failedStopIds'],
			'skippedStopIds' => $result->getData()['skippedStopIds'],
			'stops' => $result->getData()['stops'],
		];
	}

	/**
	 * "Print the sheet" and "Print the sheets": the fact of the print, which puts out "The sheet changed" of the
	 * printed drivers.
	 *
	 * @param array $sheets list of `{driverId, stopIds, expectedIssues}`; expectedIssues maps each printed stop ID
	 *     to the issue ID the user saw
	 * @return array{run: array}|null errors of {@see MarkSheetsPrinted::execute()}
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function markPrintedAction(int $runId, array $sheets = []): ?array
	{
		foreach ($sheets as $sheet)
		{
			if (!empty($sheet['stopIds']) && !isset($sheet['expectedIssues']))
			{
				$this->addError(new Error('The print must identify the issued stops', DeliveryErrorCode::STOP_CHANGED));

				return null;
			}
		}

		return $this->answerWithRunOf($this->markSheetsPrintedCommand()->execute($runId, $sheets));
	}

	/**
	 * @return array{run: array}|null the refusal {@see DeliveryErrorCode::STOP_CHANGED} carries the stop as its runs
	 *     show it now in `customData.stop` (null when the stop is gone) and the current visit in `customData.visit`
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	#[ContentType(self::CONTENT_TYPES)]
	public function updateStopAction(int $stopId, array $changes = [], array $expected = []): ?array
	{
		$result = $this->updateStopCommand()->execute($stopId, $changes, $expected);
		if (!$result->isSuccess())
		{
			foreach ($result->getErrors() as $error)
			{
				$this->addError($this->withCurrentStop($error, $stopId));
			}

			return null;
		}

		return $this->answerWithRunOf($result);
	}

	/**
	 * @return array{run: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function reorderStopsAction(
		int $runId,
		int $driverId,
		array $stopIds = [],
		array $expectedStopIds = [],
	): ?array
	{
		return $this->answerWithRunOf(
			(new ReorderStops($this->userId))->execute(
				$runId,
				$driverId,
				$this->readIds($stopIds),
				$this->readIds($expectedStopIds),
			),
		);
	}

	/**
	 * @return array{run: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function unassignDriverAction(int $runId, int $driverId, array $expectedStopIds = []): ?array
	{
		return $this->answerWithRunOf(
			(new UnassignDriver($this->userId))->execute($runId, $driverId, $this->readIds($expectedStopIds)),
		);
	}

	/**
	 * "Return to the plan" of the stops the manager saw with their drivers.
	 *
	 * @param list<array{stopId: int|string, driverId: int|string, expectedIssueId: int|string|null}> $stops
	 * @return array{run: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function returnStopsAction(int $runId, array $stops = []): ?array
	{
		[$drivers, $issues] = $this->readReturnStops($stops);

		return $this->answerWithRunOf(
			(new ReturnStops($this->userId))->execute($runId, $drivers, $issues),
		);
	}

	/**
	 * "Does not work on this day" of the driver, or "back to work": the stops the logist saw with the driver that are
	 * not marked go back to the plan.
	 *
	 * @return array{run: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function setDriverDayOffAction(
		int $runId,
		int $driverId,
		bool $isOff,
		array $expectedStopIds = [],
		?string $expectedVersion = null,
	): ?array
	{
		return $this->answerWithRunOf(
			(new SetDriverDayOff($this->userId))->execute(
				$runId,
				$driverId,
				$isOff,
				$this->readIds($expectedStopIds),
				$expectedVersion,
			),
		);
	}

	/**
	 * What «does not work» on the dates would do to the stops of the driver, read before the settings of the routes
	 * save his dates.
	 *
	 * @param array<mixed> $dates `YYYY-MM-DD`, today of the user or later
	 * @return array{dates: array}|null as {@see DriverDayOffProvider::impact()} gives it; error
	 *     {@see DeliveryErrorCode::DATE_PAST}
	 */
	#[CloseSession]
	public function getDriverDayOffImpactAction(int $driverId, array $dates): ?array
	{
		if (count($dates) > self::DAY_OFF_BATCH_SIZE)
		{
			$this->addError(new Error('Invalid day off batch size', self::ERROR_REQUIRED_PARAMETER));

			return null;
		}

		$days = [];
		foreach ($dates as $date)
		{
			$day = $this->readDate(is_string($date) ? $date : '');
			if ($day === null)
			{
				return null;
			}

			$days[] = $day;
		}

		$result = (new DriverDayOffProvider($this->userId))->impact($driverId, $days);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['dates' => $result->getData()['dates']];
	}

	/**
	 * "Does not work on this day" of the driver, or "back to work", by the date from the settings of the routes:
	 * a date with runs goes the way of {@see self::setDriverDayOffAction()}, a date without them only keeps the mark.
	 *
	 * @param string $date `YYYY-MM-DD`
	 * @return array|null `{runId, driverId, isOff, returnedStopIds, unassignedStopIds}` of
	 *     {@see SetDriverDayOff::executeOn()}, `runId` is null on a date without runs
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function setDriverDayOffOnAction(
		int $driverId,
		string $date,
		bool $isOff,
		array $expectedStopIds = [],
		?string $expectedVersion = null,
	): ?array
	{
		$day = $this->readDate($date);
		if ($day === null)
		{
			return null;
		}

		$result = (new SetDriverDayOff($this->userId))->executeOn(
			$day,
			$driverId,
			$isOff,
			$this->readIds($expectedStopIds),
			$expectedVersion,
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	/**
	 * @return array{run: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function moveStopAction(
		int $stopId,
		int $driverId,
		int $expectedDriverId = 0,
		array $stopIds = [],
		array $expectedStopIds = [],
	): ?array
	{
		return $this->answerWithRunOf(
			$this->moveStopCommand()->execute(
				$stopId,
				$driverId,
				$expectedDriverId,
				$this->readIds($stopIds),
				$this->readIds($expectedStopIds),
			),
		);
	}

	/**
	 * "Pin" and "Back to auto" of a stop.
	 *
	 * @param int $pinned 1 pins the stop to the driver the user saw, 0 unpins it
	 * @return array{run: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function pinStopAction(int $stopId, int $expectedDriverId, int $pinned): ?array
	{
		return $this->answerWithRunOf(
			(new PinStop($this->userId))->execute($stopId, $expectedDriverId, $pinned === 1),
		);
	}

	/**
	 * The counts of the dialog of a distribution of the runs.
	 *
	 * @return array|null {scopes, kept, params, lastGoal} as {@see DistributionPreviewProvider::get()} gives them
	 */
	#[CloseSession]
	public function distributionPreviewAction(int $runId): ?array
	{
		$result = $this->distributionPreviewProvider()->get($runId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	/**
	 * "Distribute" of the stops of the runs.
	 *
	 * @param string $goal one of {@see Distribute::GOALS}; with the routing on also {@see Distribute::GOAL_STRAIGHT}
	 * @param string $scope `new` or `all`
	 * @return array{
	 *     run: array,
	 *     summary: array{
	 *         total: int,
	 *         assigned: int,
	 *         unassigned: int,
	 *         freeDrivers: list<array{id: int, name: string}>,
	 *         unassignedReason?: string,
	 *     },
	 *     changes: list<array{stopId: int, previousDriverId: int|null, previousDriverName: string|null}>,
	 *     queuedRouteOptimizations?: list<array{id: int, driverId: int}>,
	 * }|null
	 */
	#[CloseSession]
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function distributeAction(int $runId, string $goal, string $scope, array $stopIds = []): ?array
	{
		$result = $this->distributeCommand()->execute($runId, $goal, $scope, $stopIds);
		$answer = $this->answerWithRunOf($result);
		if ($answer === null)
		{
			return null;
		}

		$data = $result->getData();
		if (!empty($data['optimizationCandidates']))
		{
			$answer['queuedRouteOptimizations'] = (new QueuedRouteOptimization())->enqueue(
				$data['date'],
				$this->userId,
				$data['optimizationCandidates'],
			);
		}

		return $answer + $this->presentDistribution($data);
	}

	/**
	 * The working day of the drivers and the time at a stop of the distributions of the portal.
	 *
	 * @param int $dayFrom minutes from midnight
	 * @param int $dayTo minutes from midnight
	 * @return array{params: array{dayFrom: int, dayTo: int, serviceMinutes: int}}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function saveDistributionParamsAction(int $dayFrom, int $dayTo, int $serviceMinutes): ?array
	{
		$result = (new SaveDistributionParams($this->userId))->execute($dayFrom, $dayTo, $serviceMinutes);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['params' => $result->getData()['params']];
	}

	/**
	 * The parameters of the routes of the portal: the working day, the time at a stop and the reserve for the road.
	 *
	 * @param int $dayFrom minutes from midnight
	 * @param int $dayTo minutes from midnight
	 * @param int $reserve percent: 0…100 by 5
	 * @return array{params: array{dayFrom: int, dayTo: int, serviceMinutes: int, reserve: int}}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function saveRouteParamsAction(int $dayFrom, int $dayTo, int $serviceMinutes, int $reserve): ?array
	{
		$result = (new SaveRouteParams($this->userId))->execute($dayFrom, $dayTo, $serviceMinutes, $reserve);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['params' => $result->getData()['params']];
	}

	#[CloseSession]
	public function getRouteSettingsAction(string $date): ?array
	{
		$day = $this->readDate($date);

		return $day === null ? null : (new RouteSettingsProvider())->get($day);
	}

	#[CloseSession]
	public function getExecutorRouteScheduleAction(int $driverId, string $date): ?array
	{
		$day = $this->readDate($date);

		return $day === null ? null : (new RouteSettingsProvider())->executorSchedule($driverId, $day);
	}

	/** @param array<mixed> $executors */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	#[ContentType(self::CONTENT_TYPES)]
	public function saveExecutorRouteSettingsAction(
		int $serviceMinutes,
		int $reserve,
		string $mode,
		array $executors,
		string $version,
	): ?array
	{
		$result = (new SaveExecutorRouteSettings())->execute($serviceMinutes, $reserve, $mode, $executors, $version);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return [];
	}

	/**
	 * The drivers the manual choice offers for a stop, in the order of the menu.
	 *
	 * @return array|null {drivers} as {@see StopCandidatesProvider::get()} gives them
	 */
	#[CloseSession]
	public function stopCandidatesAction(int $stopId): ?array
	{
		$result = $this->stopCandidatesProvider()->get($stopId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	/**
	 * @return array|null {summary, stages, deals} as {@see RunProvider::candidates()} gives them
	 */
	#[CloseSession]
	public function getCandidatesAction(int $runId): ?array
	{
		$result = $this->provider()->candidates($runId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	/**
	 * @return array{name: string|null, phone: string|null}|null
	 */
	#[CloseSession]
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function visitClientDetailsAction(int $visitId): ?array
	{
		$result = $this->provider()->visitClientDetails($visitId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['name' => $result->getData()['name'], 'phone' => $result->getData()['phone']];
	}

	/**
	 * @param array<mixed> $stopIds
	 * @return array{phones: list<array{stopId: int, phone: string}>}|null
	 */
	#[CloseSession]
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function sheetPhonesAction(int $runId, array $stopIds = []): ?array
	{
		$result = $this->provider()->sheetPhones($runId, $stopIds);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['phones' => $result->getData()['phones']];
	}

	/**
	 * @return array{pullTag: string}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function watchAction(): ?array
	{
		$result = (new WatchRunChanges($this->userId))->execute();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['pullTag' => (string)$result->getData()['pullTag']];
	}

	protected function provider(): RunProvider
	{
		return new RunProvider($this->userId);
	}

	protected function dayProvider(): DayProvider
	{
		return new DayProvider($this->userId);
	}

	protected function dayRoutingProvider(): DayRoutingProvider
	{
		return new DayRoutingProvider($this->userId);
	}

	protected function countersProvider(): DeliveryCountersProvider
	{
		return new DeliveryCountersProvider($this->userId);
	}

	protected function visitSearchProvider(): VisitSearchProvider
	{
		return new VisitSearchProvider($this->userId);
	}

	protected function openRunCommand(): OpenRun
	{
		return new OpenRun($this->userId);
	}

	protected function moveVisitDateCommand(): MoveVisitDate
	{
		return new MoveVisitDate($this->userId);
	}

	protected function markSheetsPrintedCommand(): MarkSheetsPrinted
	{
		return new MarkSheetsPrinted($this->userId);
	}

	protected function updateStopCommand(): UpdateStop
	{
		return new UpdateStop($this->userId);
	}

	protected function moveStopCommand(): MoveStop
	{
		return new MoveStop($this->userId);
	}

	protected function distributeCommand(): Distribute
	{
		return new Distribute($this->userId, collectOptimizationCandidates: true);
	}

	protected function distributionPreviewProvider(): DistributionPreviewProvider
	{
		return new DistributionPreviewProvider($this->userId);
	}

	protected function stopCandidatesProvider(): StopCandidatesProvider
	{
		return new StopCandidatesProvider($this->userId);
	}

	/**
	 * The free drivers and the former drivers of the changed stops by name.
	 *
	 * @param array $distribution data of {@see Distribute::execute()}
	 * @return array{
	 *     summary: array{
	 *         total: int,
	 *         assigned: int,
	 *         unassigned: int,
	 *         freeDrivers: list<array{id: int, name: string}>,
	 *         unassignedReason?: string,
	 *     },
	 *     changes: list<array{stopId: int, previousDriverId: int|null, previousDriverName: string|null}>,
	 * }
	 */
	private function presentDistribution(array $distribution): array
	{
		$summary = $distribution['summary'];
		$cards = (new UserCards())->get([
			...$summary['freeDriverIds'],
			...array_filter(array_column($distribution['changes'], 'previousDriverId'), 'is_int'),
		]);

		$freeDrivers = [];
		foreach ($summary['freeDriverIds'] as $driverId)
		{
			$freeDrivers[] = ['id' => $driverId, 'name' => $cards[$driverId]['name'] ?? ''];
		}

		$changes = [];
		foreach ($distribution['changes'] as $change)
		{
			$previousDriverId = $change['previousDriverId'];
			$changes[] = [
				'stopId' => $change['stopId'],
				'previousDriverId' => $previousDriverId,
				'previousDriverName' => $previousDriverId === null ? null : ($cards[$previousDriverId]['name'] ?? ''),
			];
		}

		$summaryAnswer = [
			'total' => $summary['total'],
			'assigned' => $summary['assigned'],
			'unassigned' => $summary['unassigned'],
			'freeDrivers' => $freeDrivers,
		];
		if (is_string($summary['unassignedReason'] ?? null))
		{
			$summaryAnswer['unassignedReason'] = $summary['unassignedReason'];
		}

		return [
			'summary' => $summaryAnswer,
			'changes' => $changes,
		];
	}

	/**
	 * @param Result $result data `runId` when successful
	 * @return array{run: array}|null
	 */
	private function answerWithRunOf(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->answerWithRun((int)$result->getData()['runId'], isChanged: true);
	}

	/**
	 * @param bool $isChanged the runs were changed just now and are read on the master
	 *     ({@see RunProvider::getFromMaster()})
	 * @return array{run: array}|null
	 */
	private function answerWithRun(int $runId, bool $isChanged = false): ?array
	{
		$run = $isChanged ? $this->provider()->getFromMaster($runId) : $this->provider()->get($runId);
		if ($run === null)
		{
			$this->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));

			return null;
		}

		return ['run' => $run];
	}

	private function readDay(Date $date, ?array $criteria, string $query): ?array
	{
		if ($criteria === null && $query === '')
		{
			return $this->withRouting($this->dayProvider()->get($date), $date);
		}

		$filter = $this->readFilter($query, $criteria ?? []);
		if ($filter === null)
		{
			return null;
		}

		try
		{
			return $this->withRouting($this->dayProvider()->getMatching($date, $filter), $date);
		}
		catch (VisitActivityCompletionUnavailable $error)
		{
			$this->addError(new Error($error->getMessage(), DeliveryErrorCode::CRM_READ_FAILED));

			return null;
		}
	}

	/**
	 * @template T of array|null
	 * @param callable(): T $read
	 * @return T
	 */
	private function readFromMaster(callable $read): ?array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			return $read();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * The day with its route estimates, without waiting for the road matrix.
	 */
	private function withRouting(?array $day, Date $date): ?array
	{
		if ($day === null)
		{
			return null;
		}

		return $day + ['routing' => $this->dayRoutingProvider()->forDay($date, 0)];
	}

	private function withCurrentStop(Error $error, int $stopId): Error
	{
		if ($error->getCode() !== DeliveryErrorCode::STOP_CHANGED)
		{
			return $error;
		}

		$customData = is_array($error->getCustomData()) ? $error->getCustomData() : [];
		$customData['stop'] = $this->provider()->getStopFromMaster($stopId);

		return new Error($error->getMessage(), $error->getCode(), $customData);
	}

	/**
	 * @return list<int> the positive ids of the values; a nested array or another value is left out
	 */
	private function readIds(array $values): array
	{
		$ids = [];
		foreach ($values as $value)
		{
			$id = is_scalar($value) ? (int)$value : 0;
			if ($id > 0)
			{
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * @return array{array<int, int>, array<int, ?int>} expected driver and issue by stop, or empty on malformed input
	 */
	private function readReturnStops(array $values): array
	{
		$drivers = [];
		$issues = [];
		foreach ($values as $value)
		{
			if (!is_array($value) || !array_key_exists('expectedIssueId', $value))
			{
				return [[], []];
			}

			$stopId = filter_var($value['stopId'] ?? null, FILTER_VALIDATE_INT);
			$driverId = filter_var($value['driverId'] ?? null, FILTER_VALIDATE_INT);
			$issue = $value['expectedIssueId'];
			$issueId = $issue === null ? 0 : filter_var($issue, FILTER_VALIDATE_INT);
			if ($stopId <= 0 || $driverId <= 0 || isset($drivers[$stopId]) || $issueId === false || $issueId < 0)
			{
				return [[], []];
			}

			$drivers[$stopId] = $driverId;
			$issues[$stopId] = $issueId === 0 ? null : $issueId;
		}

		return [$drivers, $issues];
	}

	private function readFilter(string $query, array $criteria): ?FilterCriteria
	{
		try
		{
			return FilterCriteria::fromRequest($query, $criteria);
		}
		catch (\InvalidArgumentException $error)
		{
			$this->addError(new Error($error->getMessage(), self::ERROR_REQUIRED_PARAMETER));

			return null;
		}
	}

	/**
	 * @return Date|null null, with the error added, when the value is not a date
	 */
	private function readDate(string $value): ?Date
	{
		$date = RequestDate::read($value);
		if ($date === null)
		{
			$this->addError(new Error(RequestDate::INVALID_MESSAGE, self::ERROR_REQUIRED_PARAMETER));
		}

		return $date;
	}
}
