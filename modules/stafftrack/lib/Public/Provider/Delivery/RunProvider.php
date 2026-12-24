<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Bitrix\StaffTrack\Internal\Integration\Crm\ClientReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealProductReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Integration\Timeman\ExecutorScheduleService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DriverDayOffRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DriverRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorSubmissionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\IssueRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\SheetRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopExclusionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\CandidateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\ChangedSheets;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryCounts;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\DriverAvailability;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\TimingReason;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverAssigner;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverColors;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverZoneCoverage;
use Bitrix\StaffTrack\Internal\Service\Delivery\ListOrder;
use Bitrix\StaffTrack\Internal\Service\Delivery\PointCount;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;
use Bitrix\StaffTrack\Internal\Service\Delivery\UserCards;
use Bitrix\StaffTrack\Internal\Service\Delivery\ZoneGeometry;

/**
 * Runs of the deliveries section as the client shows them: the list of the dates with deliveries from a date on,
 * one set of runs with its stops grouped by driver and the deals of CRM offered for a set of runs. The group without
 * a driver goes first, then the drivers by name; the stops of a group go in the order of the list ({@see ListOrder})
 * and are numbered within it, and the group tells whether the order is the rule of the list, given by hand or built
 * by a goal of the distribution.
 *
 * Dates go out as `YYYY-MM-DD`, the time of an issue — as ISO 8601. A user that is gone has an empty name.
 * The place of a stop — the address, the coordinates, the window and the comment — and its products are the data of
 * the visit and go out to every user of the section (Р49); a stop without a visit keeps the place the registry of the
 * clients gave it and shows it only when the user can read both its deal and its client. The deal of a stop — its
 * identifier, title and link — goes out only when the user can read the deal in CRM, otherwise the stop is
 * `restricted`; the name of its client — only when the user can read the client as well. The manager of the deal is
 * its responsible, named the way the portal names its users, as the drivers are (`dealManager`); none goes out for a
 * deal the user cannot read, a deal without a responsible or one whose responsible is gone. A stop lies in the zones
 * whose contour holds the point it shows (`zoneIds`), in none without one.
 *
 * A stop of a date before today is only read: it may only be moved to another date while it is not marked and its
 * visit is alive (`canMoveDate`): an issued one returns to the plan with the move, the marked one is final. A stop is
 * removed from the runs while it may be edited (`canRemove`).
 *
 * A visit the manager cancelled stays in the run of its driver as an ordinary stop (`isCancelled`): it is edited,
 * issued and marked, but its date is not moved, and while it is not issued it is removed on a past date as well.
 * Without a mark it does not wait for one: the list does not count it among the stops to mark.
 *
 * The group of a driver tells the time of the latest issue of its stops (`issuedAt`): a driver is issued on his own,
 * and an issue made again for a changed order leaves the stops in their issues, so it does not move the time. A group
 * with nothing issued and the group without a driver have none. The runs keep the time of their last issue.
 *
 * The group of a driver whose sheet was printed tells the time of the last print, and `sheetChanged` — that the driver
 * has an issued stop of a later issue than the printed ones, an issued stop cancelled or restored after the print, or
 * a stop that left the sheet after the print (returned, transferred, moved), so the paper is out of date. A deleted
 * activity keeps the issue of its stop and does not change the sheet. The group of a driver absent on the date of the
 * runs carries the badge of his absence, as the manual choice of a driver shows it ({@see StopCandidatesProvider}).
 *
 * @phpstan-import-type Client from RegistryProvider
 * @phpstan-import-type StepCounts from DeliveryCounts
 * @phpstan-import-type PrintedSheet from SheetRepository
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type SummaryStop from StopRepository
 * @phpstan-import-type StoredZone from ZoneRepository
 * @phpstan-type ListedRun array{
 *     id: int|null,
 *     date: string,
 *     authorId: int,
 *     authorName: string,
 *     status: string,
 *     stopCount: int,
 *     assignedCount: int,
 *     newCount: int,
 *     markableCount: int,
 *     deliveredCount: int,
 *     notDeliveredCount: int,
 *     notIssuedCount: int,
 *     deletedUnmarkedCount: int,
 *     issuedAt: string|null,
 *     orderChanged: bool,
 *     driverCount: int,
 *     drivers: list<ListedDriver>,
 *     counters: StepCounts,
 * }
 * @phpstan-type ListedDriver array{id: int, name: string, avatar: string, color: string|null}
 * @phpstan-type RunStop array{
 *     id: int,
 *     number: int,
 *     dealId: int|null,
 *     dealTitle: string|null,
 *     dealUrl: string|null,
 *     dealManager: array{id: int, name: string}|null,
 *     clientName: string|null,
 *     address: string|null,
 *     latitude: float|null,
 *     longitude: float|null,
 *     zoneIds: list<int>,
 *     windowFrom: int|null,
 *     windowTo: int|null,
 *     comment: string|null,
 *     driverId: int|null,
 *     reason: array{code: string, zoneTitle: string|null, value: int|null}|null,
 *     isPinned: bool,
 *     issued: bool,
 *     issueId: int|null,
 *     crmMark: string,
 *     restricted: bool,
 *     activityId: int|null,
 *     activityDeleted: bool,
 *     hasStopOnOtherDate?: true,
 *     isCancelled: bool,
 *     canEdit: bool,
 *     canEditFields: bool,
 *     canMoveDate: bool,
 *     canRemove: bool,
 *     deliveryStatus: string|null,
 *     deliveryReason: string|null,
 *     hasExecutorMark: bool,
 *     executorMarkTime: int|null,
 *     canMark: bool,
 *     issuedNumber: int|null,
 *     sheetMark: string|null,
 *     canReorder: bool,
 *     outOfZones: bool,
 *     products: list<RunStopProduct>,
 * }
 * @phpstan-type RunStopProduct array{
 *     productRowId: int,
 *     name: string,
 *     measure: string|null,
 *     quantity: float,
 *     isDeletedFromDeal: bool,
 * }
 * @phpstan-type RunGroup array{
 *     driverId: int|null,
 *     driverName: string|null,
 *     driverAvatar: string|null,
 *     zoneTitles: list<string>,
 *     color: string|null,
 *     stopCount: int,
 *     windowFrom: int|null,
 *     windowTo: int|null,
 *     orderSource: 'rule'|'manual'|'route',
 *     orderChanged: bool,
 *     issuedAt: string|null,
 *     printedAt: string|null,
 *     sheetChanged: bool,
 *     absence: array{kind: string, dateTo: string}|null,
 *     stops: list<RunStop>,
 * }
 * @phpstan-type Run array{
 *     id: int,
 *     date: string,
 *     authorId: int,
 *     authorName: string,
 *     status: string,
 *     issuedAt: string|null,
 *     canIssue: bool,
 *     canMark: bool,
 *     orderChanged: bool,
 *     pointCount: int,
 *     unassignedCount: int,
 *     crmAccess: bool,
 *     groups: list<RunGroup>,
 * }
 * @phpstan-type Candidates array{
 *     summary: array{total: int, eligible: int, alreadyInRuns: int, withoutAddress: int, otherDays: int},
 *     stages: list<array{id: string, name: string}>,
 *     deals: list<array{
 *         dealId: int,
 *         title: string,
 *         clientName: string,
 *         address: string,
 *         windowFrom: int|null,
 *         windowTo: int|null,
 *     }>,
 * }
 * @phpstan-type DealFields array{
 *     dealTitle: string,
 *     clientName: string|null,
 *     dealManager: array{id: int, name: string}|null,
 * }
 * @phpstan-type VisitCancel array{isCancelled: bool, cancelledAt: DateTime|null}
 * @phpstan-import-type DeliveryActivity from DeliveryActivitySource
 */
class RunProvider
{
	/** The reason of a pinned stop: its driver was chosen by hand. */
	public const REASON_MANUAL = 'manual';
	/** The stops of a group go by the rule of the list: no stop that is not issued has a place. */
	public const ORDER_SOURCE_RULE = 'rule';
	public const SHEET_PHONES_LIMIT = 1000;

	private const DATE_FORMAT = 'Y-m-d';
	private const LIST_DATE_LIMIT = 60;
	private const STAGES_MODULE_ID = 'stafftrack';
	private const STAGES_OPTION_NAME = 'deliveries_stages';
	private const SUMMARY_KEYS = [
		CandidateRule::REASON_ALREADY_IN_RUNS => 'alreadyInRuns',
		CandidateRule::REASON_WITHOUT_ADDRESS => 'withoutAddress',
		CandidateRule::REASON_OTHER_DAYS => 'otherDays',
	];

	/** @var list<StoredZone>|null the zones of the portal, read once for the run and the visits of its day */
	private ?array $zones = null;
	private ?bool $showPlannedHours = null;

	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * A date goes out while it has points, a past one as well: such a date without runs has the visits left without
	 * a row and no identifier. `notIssuedCount` counts the points of the date that are not issued, whatever the state
	 * of the runs; `deletedUnmarkedCount` — the issued stops without a mark whose activity is deleted, as the day shows
	 * them. Both are counted from the stops of all the dates read at once. A cancelled stop without a mark is counted
	 * neither among the stops to mark nor among those whose activity is deleted: it does not wait for a mark.
	 * `counters` — the steps of the process on the date by the rule of the pill ({@see DeliveryCounts}), zeros when the
	 * date has nothing to count. `orderChanged` — the issued sheet of a driver changed its order on a date from today
	 * on, by the rule of the day ({@see ChangedSheets}).
	 *
	 * @return list<ListedRun>
	 */
	public function list(?Date $from = null, ?Date $to = null): array
	{
		$from ??= $this->today();
		$activityCountByDate = $this->activitySource()->activityCountsByDates($from, $to, self::LIST_DATE_LIMIT);
		$excludedByDate = $this->stopExclusionRepository()->listFrom($from);

		$sharedRuns = [];
		foreach ($this->runRepository()->listSharedFrom($from, $to) as $run)
		{
			$sharedRuns[$run['date']->format(self::DATE_FORMAT)] = $run;
		}
		$activityCountByDate += $this->activityCountsOfRunsBeyond($activityCountByDate, $sharedRuns);

		$runIdsWithStops = [];
		foreach ($sharedRuns as $run)
		{
			if ($run['stopCount'] > 0)
			{
				$runIdsWithStops[] = $run['id'];
			}
		}
		$stopsByRun = $this->stopRepository()->listSummaryByRuns($runIdsWithStops);

		$stopsByDate = [];
		foreach ($sharedRuns as $date => $run)
		{
			$stopsByDate[$date] = $stopsByRun[$run['id']] ?? [];
		}
		$stopsOfDates = array_merge(...array_values($stopsByDate));

		[$activityIdsByDate, $liveActivityIds, $cancelledActivityIds] = $this->watchedActivityIdsByDate(
			$activityCountByDate,
			$stopsOfDates,
			array_intersect_key($excludedByDate, $activityCountByDate),
		);
		[$goneActivityIds, $activityDeletedIds] = $this->goneAndActivityDeletedIds($stopsOfDates, $liveActivityIds);
		$inactiveUnassignedIds = $cancelledActivityIds + $liveActivityIds;

		$dates = array_unique(array_merge(array_keys($activityCountByDate), array_keys($sharedRuns)));
		sort($dates);

		$summaries = [];
		foreach ($dates as $date)
		{
			$date = (string)$date;
			$summary = (new PointCount())->summarize(
				$activityIdsByDate[$date] ?? [],
				$this->countedStops($stopsByDate[$date] ?? []),
				array_keys($goneActivityIds),
				$excludedByDate[$date] ?? [],
				$inactiveUnassignedIds,
			);
			// The other visits of the date have neither a stop nor an exclusion: each is a point without a driver.
			$freeCount = ($activityCountByDate[$date] ?? 0) - count($activityIdsByDate[$date] ?? []);
			$summary['points'] += $freeCount;
			$summary['unassigned'] += $freeCount;
			$summary['unissued'] += $freeCount;
			if ($summary['points'] > 0)
			{
				$summaries[$date] = $summary;
			}
		}

		$issuedRunIds = [];
		foreach (array_intersect_key($sharedRuns, $summaries) as $run)
		{
			if ($run['status'] === RunRepository::STATUS_ISSUED)
			{
				$issuedRunIds[] = $run['id'];
			}
		}
		$issuedAtByRun = $this->runRepository()->lastIssuedAtByRuns($issuedRunIds);
		// The changed sheets are read once: the date tells that its sheet changed, and the counters give it again.
		$changedRuns = [];
		$counters = [];
		if ($summaries !== [])
		{
			$deliveryCounts = $this->deliveryCounts();
			$today = $this->today();
			$changedRuns = $deliveryCounts->changedRuns($today, $from, $to);
			$counters = $deliveryCounts->byDates($today, $from, $to, $changedRuns);
		}
		$listedDriverIds = array_merge(...array_values(array_column($summaries, 'driverIds')));
		$cards = $this->userCards()->get($listedDriverIds);
		// The colors are shown as the run of the date shows them, over the drivers of all its stops
		$stopDriverIdsByDate = [];
		foreach (array_keys($summaries) as $date)
		{
			$stopDriverIdsByDate[$date] = array_values(array_filter(
				array_column($stopsByDate[$date] ?? [], 'driverId'),
				'is_int',
			));
		}
		$colors = $this->driverRepository()->listColors(
			array_merge($listedDriverIds, ...array_values($stopDriverIdsByDate)),
		);

		$listed = [];
		foreach ($summaries as $date => $summary)
		{
			$date = (string)$date;
			$run = $sharedRuns[$date] ?? null;
			$status = $run['status'] ?? RunRepository::STATUS_DRAFT;
			$isIssued = $status === RunRepository::STATUS_ISSUED;
			$marks = $this->markCounts($stopsByDate[$date] ?? [], $goneActivityIds, $cancelledActivityIds);

			$listed[] = [
				'id' => $run['id'] ?? null,
				'date' => $date,
				'authorId' => RunRepository::SHARED_AUTHOR_ID,
				'authorName' => '',
				'status' => $status,
				'stopCount' => $summary['points'],
				'assignedCount' => $summary['points'] - $summary['unassigned'],
				'newCount' => $isIssued ? $summary['unissued'] : 0,
				'markableCount' => $marks['markable'],
				'deliveredCount' => $marks['delivered'],
				'notDeliveredCount' => $marks['notDelivered'],
				'notIssuedCount' => $summary['unissued'],
				'deletedUnmarkedCount' => $this->deletedUnmarkedCount(
					$stopsByDate[$date] ?? [],
					$goneActivityIds + $activityDeletedIds,
					$cancelledActivityIds,
				),
				'issuedAt' => ($issuedAtByRun[$run['id'] ?? 0] ?? null)?->format(\DateTimeInterface::ATOM),
				'orderChanged' => isset($changedRuns[$run['id'] ?? 0]),
				'driverCount' => $run['driverCount'] ?? 0,
				'drivers' => $this->listedDrivers(
					$summary['driverIds'],
					$cards,
					DriverColors::shownOn([...$summary['driverIds'], ...$stopDriverIdsByDate[$date]], $colors),
				),
				'counters' => $counters[$date] ?? DeliveryCounts::ZERO,
			];
		}

		return $listed;
	}

	/**
	 * The shared runs past the last of the limited dates are counted by their own dates, so such a day stays in the list.
	 *
	 * @param array<string, int> $activityCountByDate
	 * @param array<string, array{date: Date}> $sharedRuns
	 * @return array<string, int>
	 */
	private function activityCountsOfRunsBeyond(array $activityCountByDate, array $sharedRuns): array
	{
		if (count($activityCountByDate) < self::LIST_DATE_LIMIT)
		{
			return [];
		}

		$lastDay = (string)array_key_last($activityCountByDate);
		$beyond = [];
		foreach ($sharedRuns as $day => $run)
		{
			$day = (string)$day;
			if ($day > $lastDay)
			{
				$count = $this->activitySource()->activityCountsByDates($run['date'], $run['date'], 1)[$day] ?? 0;
				if ($count > 0)
				{
					$beyond[$day] = $count;
				}
			}
		}

		return $beyond;
	}

	/**
	 * The place of a stop without a visit goes out only when the user can read both its deal and its client. A stop
	 * with a visit goes with the deal and the client of the visit ({@see self::withDealsOfVisits()}).
	 *
	 * @return Run|null
	 */
	public function get(int $runId): ?array
	{
		$run = $this->runRepository()->get($runId);
		if ($run === null)
		{
			return null;
		}

		$stops = $this->stopRepository()->listByRun($runId);
		$assignedDriverIds = array_values(array_filter(array_column($stops, 'driverId'), 'is_int'));
		// A driver marked as not working on the date shows with no stops: the logist can bring him back
		$dayOffDriverIds = array_keys($this->driverDayOffRepository()->listOn($run['date']));
		$driverIds = [...$assignedDriverIds, ...array_values(array_diff($dayOffDriverIds, $assignedDriverIds))];
		$zones = $stops === [] && $dayOffDriverIds === [] ? [] : $this->zones();
		$cards = $this->userCards()->get([$run['authorId'], ...$driverIds]);

		$activitiesOnDate = array_column($this->activitySource()->listOnDate($run['date']), null, 'activityId');
		$activities = $this->activitiesOf($stops, $activitiesOnDate);
		$cancels = $this->cancelsOf($activities);
		$stops = $this->withDealsOfVisits($stops, $activities);
		$dealFields = $this->readDealFields($stops);
		$goneActivityIds = [];
		$deletedActivityIds = [];
		foreach ($stops as $stop)
		{
			$activityId = $stop['visitId'];
			if ($activityId !== null && !isset($activities[$activityId]))
			{
				$goneActivityIds[$activityId] = true;
				$deletedActivityIds[$activityId] = true;
			}
			elseif ($activityId !== null && $activities[$activityId]['isActivityDeleted'])
			{
				$deletedActivityIds[$activityId] = true;
			}
		}
		$points = (new PointCount())->count(
			array_keys($activitiesOnDate),
			$this->countedStops($stops),
			array_keys($goneActivityIds),
			array_keys($this->stopExclusionRepository()->activityIdsOn($run['date'])),
			array_filter(array_map(static fn (array $activity): bool => $activity['isCancelled'], $activities))
				+ $deletedActivityIds,
		);
		$colors = DriverColors::shownOn($driverIds, $this->driverRepository()->listColors($driverIds));
		$day = $run['date']->format(self::DATE_FORMAT);
		$today = $this->today()->format(self::DATE_FORMAT);
		$issueIds = array_filter(array_column($stops, 'issueId'), 'is_int');
		$hasIssuedStops = $issueIds !== [];
		// Read whatever is issued: the empty group of a driver marked as not working still tells the sheet changed
		$sheets = $this->sheetRepository()->listByRun($runId);
		$issuedAtById = $this->issueRepository()->issuedAtByIds($issueIds);
		// A date mark by itself grants no access to the employee's absence schedule.
		$absences = $this->driverAvailability()->absencesOn($assignedDriverIds, $run['date']);
		foreach ($dayOffDriverIds as $driverId)
		{
			$absences[$driverId] ??= ['kind' => DriverAvailability::KIND_NOT_WORKING, 'dateTo' => $day];
		}
		$changedDriverIds = $this->changedSheets()->changedDriverIdsOf($stops, $deletedActivityIds);
		$groups = $this->group(
			$stops,
			$zones,
			$cards,
			$dealFields,
			$colors,
			$deletedActivityIds,
			$cancels,
			$issuedAtById,
			$sheets,
			$absences,
			$changedDriverIds,
			$day >= $today,
			$day >= $today ? new DriverZoneCoverage($zones) : null,
			$dayOffDriverIds,
		);
		$visitFields = $this->visitFieldsOf($stops, $activities, $dealFields);

		return [
			'id' => $run['id'],
			'date' => $run['date']->format(self::DATE_FORMAT),
			'authorId' => $run['authorId'],
			'authorName' => $cards[$run['authorId']]['name'] ?? '',
			'status' => $run['status'],
			'issuedAt' => $run['issuedAt']?->format(\DateTimeInterface::ATOM),
			'canIssue' => $this->canIssue($run['date']),
			'canMark' => $hasIssuedStops,
			'orderChanged' => $hasIssuedStops && $changedDriverIds !== [],
			'pointCount' => $points['points'],
			'unassignedCount' => $points['unassigned'],
			'crmAccess' => $this->dealReader()->canReadDeals($this->userId),
			'groups' => $this->withVisitFields($groups, $visitFields, $hasIssuedStops, $goneActivityIds, $day < $today),
		];
	}

	/**
	 * The active visits of the date that have no stop on any date — a visit is not put on a past date, and a restored
	 * one keeps its date — as the stops without a driver show them: numbered by the rule of the list, not issued and
	 * without an identifier of a stop (`id` 0, the visit is `activityId`). A visit the logist removed from the date is
	 * left out, as the points of the date leave it out. The place of a visit goes out to every user, as that of a stop
	 * with a visit, its deal and client — by the rights of the user, as those of the stops; nothing is synced or
	 * written. A visit of a date before today may only be moved to another date, a cancelled one is not moved; a visit
	 * without a row is not removed.
	 *
	 * @return list<RunStop>
	 */
	public function looseVisits(Date $date, bool $includeStopsOnOtherDates = false): array
	{
		$activities = array_column($this->activitySource()->listOnDate($date), null, 'activityId');
		if ($activities === [])
		{
			return [];
		}

		$activityIds = array_keys($activities);
		$storedStops = $this->stopRepository()->listByActivityIds($activityIds);
		$assigned = $storedStops;
		if ($includeStopsOnOtherDates)
		{
			$day = $date->format(self::DATE_FORMAT);
			$assigned = array_filter(
				$assigned,
				static fn (array $stop): bool => $stop['deliveryDate']->format(self::DATE_FORMAT) === $day,
			);
		}
		$looseActivities = array_diff_key(
			$activities,
			$assigned,
			$this->stopExclusionRepository()->activityIdsOn($date, $activityIds),
		);
		if ($looseActivities === [])
		{
			return [];
		}

		$stops = array_map($this->stopOfVisit(...), array_values($looseActivities));
		$cancels = $this->cancelsOf($looseActivities);
		$dealFields = $this->readDealFields($stops);
		$visitFields = $this->visitFieldsOf($stops, $looseActivities, $dealFields);
		$zones = $this->zones();

		$looseVisits = [];
		foreach ((new ListOrder())->sort($stops, false) as $index => $stop)
		{
			$isActivityDeleted = $looseActivities[$stop['id']]['isActivityDeleted'];
			$isCancelled = $cancels[$stop['id']]['isCancelled'];
			$looseVisit = array_merge(
				$this->presentStop(
					$stop,
					$index + 1,
					[],
					$zones,
					$dealFields[$stop['id']] ?? null,
					$isActivityDeleted,
					$isCancelled,
					false,
					null,
				),
				[
					'id' => 0,
					'canEdit' => false,
					'canEditFields' => false,
					'canMoveDate' => !$isActivityDeleted && !$isCancelled,
					'canRemove' => false,
					'deliveryReason' => $visitFields[$stop['id']]['deliveryReason'] ?? null,
					'products' => $visitFields[$stop['id']]['products'] ?? [],
				],
			);
			if (isset($storedStops[$stop['id']]))
			{
				$looseVisit['hasStopOnOtherDate'] = true;
			}
			$looseVisits[] = $looseVisit;
		}

		return $looseVisits;
	}

	/**
	 * The runs right after the caller changed them. The commands write in the master-only mode of the pool, and such
	 * a write does not bind the later reading of the tables to the master
	 * ({@see \Bitrix\Main\Data\ConnectionPool::getSlaveConnection()}), so the runs are read on the master here.
	 *
	 * @return Run|null
	 */
	public function getFromMaster(int $runId): ?array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			return $this->get($runId);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * The stop as its runs show it now, read on the master: the answer to an edit refused because the stop changed.
	 *
	 * @return (RunStop&array{serviceMinutes: ?int})|null null when the stop is gone
	 */
	public function getStopFromMaster(int $stopId): ?array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			$stop = $this->stopRepository()->get($stopId);
			$run = $stop === null ? null : $this->get($stop['runId']);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		foreach ($run['groups'] ?? [] as $group)
		{
			foreach ($group['stops'] as $presentedStop)
			{
				if ($stop !== null && $presentedStop['id'] === $stopId)
				{
					return $presentedStop + ['serviceMinutes' => $stop['serviceMinutes']];
				}
			}
		}

		return null;
	}

	/**
	 * The deals of CRM on the delivery stages that the user can read, one page of them (ADR §5), checked by
	 * {@see CandidateRule} for the date of the runs: the reasons the deals are refused are counted, the eligible deals
	 * are offered with their client from the registry.
	 *
	 * @return Result data — {@see Candidates}; errors {@see DeliveryErrorCode::RUN_NOT_FOUND},
	 *     {@see DeliveryErrorCode::CRM_ACCESS_DENIED}
	 */
	public function candidates(int $runId): Result
	{
		$result = new Result();

		$run = $this->runRepository()->get($runId);
		if ($run === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		$dealReader = $this->dealReader();
		if (!$dealReader->canReadDeals($this->userId))
		{
			return $result->addError(new Error('The deals are not available', DeliveryErrorCode::CRM_ACCESS_DENIED));
		}

		['categoryId' => $categoryId, 'stageIds' => $stageIds] = $this->deliveryStages();
		$deals = $dealReader->onStages($this->userId, $stageIds);
		$registryByKey = $deals === [] ? [] : array_column($this->registryProvider()->list(), null, 'key');
		$dealIdsInRuns = $this->stopRepository()->dealIdsInRunsFrom($this->today(), array_column($deals, 'id'));
		$rule = new CandidateRule();

		$summary = [
			'total' => count($deals),
			'eligible' => 0,
			'alreadyInRuns' => 0,
			'withoutAddress' => 0,
			'otherDays' => 0,
		];
		$offered = [];
		foreach ($deals as $deal)
		{
			$inRuns = in_array($deal['id'], $dealIdsInRuns, true);
			$verdict = $rule->evaluate($deal, $registryByKey, $run['date'], $inRuns);
			if ($verdict['reason'] !== null)
			{
				$summary[self::SUMMARY_KEYS[$verdict['reason']]]++;

				continue;
			}

			/** @var Client $client the rule gives a client to every deal it takes */
			$client = $verdict['client'];
			$summary['eligible']++;
			$offered[] = [
				'dealId' => $deal['id'],
				'title' => $deal['title'],
				'clientName' => $client['name'],
				'address' => $client['address'],
				'windowFrom' => $client['windowFrom'],
				'windowTo' => $client['windowTo'],
			];
		}

		return $result->setData([
			'summary' => $summary,
			'stages' => $this->presentStages($categoryId, $stageIds),
			'deals' => $offered,
		]);
	}

	/**
	 * The card reads the client of the active visit, including a visit without a stop.
	 */
	public function visitClientDetails(int $visitId): Result
	{
		$result = new Result();
		$empty = ['name' => null, 'phone' => null];
		$visit = $visitId > 0 ? ($this->activitySource()->getByIds([$visitId])[$visitId] ?? null) : null;
		if ($visit === null || $visit['isActivityDeleted'] || $visit['clientType'] === '' || $visit['clientId'] <= 0)
		{
			return $result->setData($empty);
		}

		try
		{
			$dealId = $visit['dealId'];
			$deal = $this->dealReader()->byIds($this->userId, [$dealId])[$dealId] ?? null;
			if ($deal === null || $deal['restricted'])
			{
				return $result->setData($empty);
			}

			$client = $this->clientReader();
			$type = $visit['clientType'];
			$id = $visit['clientId'];
			$name = $client->names($this->userId, $type, [$id])[$id] ?? null;
			if ($name === null)
			{
				return $result->setData($empty);
			}

			return $result->setData([
				'name' => trim($name) === '' ? null : $name,
				'phone' => $client->phones($this->userId, $type, [$id])[$id] ?? null,
			]);
		}
		catch (\Throwable)
		{
			return $result->addError(new Error('The client details are not read from CRM', DeliveryErrorCode::CRM_READ_FAILED));
		}
	}

	/**
	 * @param array<mixed> $stopIds
	 */
	public function sheetPhones(int $runId, array $stopIds): Result
	{
		$result = new Result();

		if ($this->runRepository()->get($runId) === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		$stopIds = $this->positiveUniqueIds($stopIds);
		if (count($stopIds) > self::SHEET_PHONES_LIMIT)
		{
			return $result->addError(
				new Error('Too many stops are asked', DeliveryErrorCode::FIELD_INVALID, ['field' => 'stopIds']),
			);
		}

		$phones = [];
		$stopsById = $stopIds === [] ? [] : array_column($this->stopRepository()->listByRun($runId), null, 'id');
		$stops = array_values(array_intersect_key($stopsById, array_flip($stopIds)));
		try
		{
			$phonesByStop = $stops === [] ? [] : $this->readPhones($stops);
		}
		catch (\Throwable)
		{
			return $result->addError(new Error('The phones are not read from CRM', DeliveryErrorCode::CRM_READ_FAILED));
		}
		foreach ($stopIds as $stopId)
		{
			if (isset($phonesByStop[$stopId]))
			{
				$phones[] = ['stopId' => $stopId, 'phone' => $phonesByStop[$stopId]];
			}
		}

		return $result->setData(['phones' => $phones]);
	}

	protected function runRepository(): RunRepository
	{
		return new RunRepository();
	}

	protected function stopRepository(): StopRepository
	{
		return new StopRepository();
	}

	protected function stopExclusionRepository(): StopExclusionRepository
	{
		return new StopExclusionRepository();
	}

	protected function issueRepository(): IssueRepository
	{
		return new IssueRepository();
	}

	protected function zoneRepository(): ZoneRepository
	{
		return new ZoneRepository();
	}

	protected function userCards(): UserCards
	{
		return new UserCards();
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function clientReader(): ClientReader
	{
		return new ClientReader();
	}

	protected function registryProvider(): RegistryProvider
	{
		return new RegistryProvider($this->userId);
	}

	protected function activitySource(): DeliveryActivitySource
	{
		return DeliveryActivitySourceFactory::create();
	}

	protected function sheetRepository(): SheetRepository
	{
		return new SheetRepository();
	}

	protected function driverRepository(): DriverRepository
	{
		return new DriverRepository();
	}

	protected function dealProductReader(): DealProductReader
	{
		return new DealProductReader();
	}

	protected function driverDayOffRepository(): DriverDayOffRepository
	{
		return new DriverDayOffRepository();
	}

	protected function driverAvailability(): DriverAvailability
	{
		return new DriverAvailability();
	}

	protected function canViewPlannedHours(): bool
	{
		return (new ExecutorScheduleService())->canViewPlannedHours();
	}

	protected function deliveryCounts(): DeliveryCounts
	{
		return new DeliveryCounts();
	}

	protected function changedSheets(): ChangedSheets
	{
		return new ChangedSheets($this->stopRepository());
	}

	/**
	 * The delivery stages of deals as the seed of the stand writes them: `{categoryId, stageIds}`.
	 */
	protected function readStagesOption(): string
	{
		return Option::get(self::STAGES_MODULE_ID, self::STAGES_OPTION_NAME, '');
	}

	/**
	 * Today in the time zone of the user.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	/**
	 * @return array{categoryId: int, stageIds: list<string>} no stages when the option is not set or is broken
	 */
	private function deliveryStages(): array
	{
		try
		{
			$stages = Json::decode($this->readStagesOption());
		}
		catch (ArgumentException)
		{
			$stages = null;
		}

		if (!is_array($stages))
		{
			return ['categoryId' => 0, 'stageIds' => []];
		}

		$stageIds = is_array($stages['stageIds'] ?? null) ? $stages['stageIds'] : [];

		return [
			'categoryId' => (int)($stages['categoryId'] ?? 0),
			'stageIds' => array_values(array_filter($stageIds, 'is_string')),
		];
	}

	/**
	 * @param list<string> $stageIds
	 * @return list<array{id: string, name: string}> in the given order; a stage the user cannot read or that is gone
	 *     is left out
	 */
	private function presentStages(int $categoryId, array $stageIds): array
	{
		$names = $stageIds === [] ? [] : $this->dealReader()->stageNames($this->userId, $categoryId);

		$stages = [];
		foreach ($stageIds as $stageId)
		{
			if (isset($names[$stageId]))
			{
				$stages[] = ['id' => $stageId, 'name' => $names[$stageId]];
			}
		}

		return $stages;
	}

	/**
	 * Reads the deals of the stops with the Restricted mode of CRM, the names of their clients and the cards of their
	 * responsibles, one read of the cards for all the deals.
	 *
	 * @param list<StoredStop> $stops
	 * @return array<int, DealFields> stop id => fields of a stop whose deal the user can read; the name of the client
	 *     is null when the user cannot read the client, the manager — when the deal has no responsible or he is gone
	 */
	private function readDealFields(array $stops): array
	{
		if ($stops === [])
		{
			return [];
		}

		$deals = $this->dealReader()->byIds($this->userId, array_column($stops, 'dealId'));

		$readableStops = [];
		$clientIdsByType = [];
		foreach ($stops as $stop)
		{
			$deal = $deals[$stop['dealId']] ?? null;
			if ($deal !== null && !$deal['restricted'])
			{
				$readableStops[] = [$stop, (string)$deal['title'], $deal['assignedById']];
				$clientIdsByType[$stop['clientType']][] = $stop['clientId'];
			}
		}

		$clientNames = [];
		foreach ($clientIdsByType as $type => $clientIds)
		{
			$clientNames[$type] = $this->clientReader()->names($this->userId, $type, $clientIds);
		}

		$managerIds = array_filter(array_column($readableStops, 2), 'is_int');
		$managers = $managerIds === [] ? [] : $this->userCards()->get($managerIds);

		$fields = [];
		foreach ($readableStops as [$stop, $dealTitle, $managerId])
		{
			$manager = $managerId === null ? null : $managers[$managerId] ?? null;
			$fields[$stop['id']] = [
				'dealTitle' => $dealTitle,
				'clientName' => $clientNames[$stop['clientType']][$stop['clientId']] ?? null,
				'dealManager' => $manager === null ? null : ['id' => $manager['id'], 'name' => $manager['name']],
			];
		}

		return $fields;
	}

	/**
	 * @param list<StoredStop> $stops
	 * @return array<int, string>
	 */
	private function readPhones(array $stops): array
	{
		$visitIds = array_values(array_unique(array_filter(array_column($stops, 'visitId'), 'is_int')));
		$activities = $visitIds === [] ? [] : $this->activitySource()->getByIds($visitIds);
		$stops = $this->withDealsOfVisits($stops, $activities);
		$deals = $this->dealReader()->byIds($this->userId, array_values(array_unique(array_column($stops, 'dealId'))));

		$readableStops = [];
		$clientIdsByType = [];
		foreach ($stops as $stop)
		{
			$deal = $deals[$stop['dealId']] ?? null;
			if ($deal !== null && !$deal['restricted'] && $stop['clientType'] !== '' && $stop['clientId'] > 0)
			{
				$readableStops[] = $stop;
				$clientIdsByType[$stop['clientType']][$stop['clientId']] = $stop['clientId'];
			}
		}

		$clientPhones = [];
		foreach ($clientIdsByType as $type => $clientIds)
		{
			$clientPhones[$type] = $this->clientReader()->phones($this->userId, $type, array_values($clientIds));
		}

		$phones = [];
		foreach ($readableStops as $stop)
		{
			$phone = $clientPhones[$stop['clientType']][$stop['clientId']] ?? null;
			if ($phone !== null)
			{
				$phones[$stop['id']] = $phone;
			}
		}

		return $phones;
	}

	/**
	 * @param array<mixed> $ids
	 * @return list<int>
	 */
	private function positiveUniqueIds(array $ids): array
	{
		$positive = [];
		foreach ($ids as $id)
		{
			$id = is_int($id) || (is_string($id) && preg_match('/^[0-9]+$/D', $id) === 1) ? (int)$id : 0;
			if ($id > 0)
			{
				$positive[$id] = $id;
			}
		}

		return array_values($positive);
	}

	/**
	 * Repeats the check of an issue: the date is not past. A stop without a driver keeps nothing from the issue.
	 */
	private function canIssue(Date $date): bool
	{
		return $date->format(self::DATE_FORMAT) >= $this->today()->format(self::DATE_FORMAT);
	}

	/**
	 * The visits of the listed dates that a stop or an exclusion refers to; only they need their identifiers to be
	 * counted, the other visits of a date are counted by their number.
	 *
	 * @param array<string, int> $activityCountByDate 'Y-m-d' => number of the visits of the listed dates
	 * @param list<SummaryStop> $stops
	 * @param array<string, list<int>> $excludedByDate 'Y-m-d' => excluded visits
	 * @return array{array<string, list<int>>, array<int, bool>, array<int, true>} the visits by the listed dates,
	 *     every live visit among the given ones whatever its date, with whether its activity is deleted in CRM, and
	 *     the live visits the manager cancelled
	 */
	private function watchedActivityIdsByDate(array $activityCountByDate, array $stops, array $excludedByDate): array
	{
		$watchedIds = array_merge(array_column($stops, 'visitId'), ...array_values($excludedByDate));
		$watchedIds = array_values(array_unique(array_filter(
			array_map('intval', $watchedIds),
			static fn (int $id): bool => $id > 0,
		)));
		if ($watchedIds === [])
		{
			return [[], [], []];
		}

		$byDate = [];
		$live = [];
		$cancelled = [];
		foreach ($this->activitySource()->activityStatesByIds($watchedIds) as $activityId => $state)
		{
			$live[$activityId] = $state['isActivityDeleted'];
			if ($state['isCancelled'] ?? false)
			{
				$cancelled[$activityId] = true;
			}
			if (isset($activityCountByDate[$state['date']]))
			{
				$byDate[$state['date']][] = $activityId;
			}
		}

		return [$byDate, $live, $cancelled];
	}

	/**
	 * The visits of the stops the source does not give any more, and the visits of the issued stops without a mark
	 * whose activity is deleted in CRM. A live visit brings the mark of its activity with its date, and the visit of
	 * every stop was asked for, so a visit that did not come is gone.
	 *
	 * @param list<SummaryStop> $stops
	 * @param array<int, bool> $liveActivityIds identifier => whether the activity of the visit is deleted
	 * @return array{array<int, true>, array<int, true>} the visits that are gone, and the live visits whose activity
	 *     is deleted
	 */
	private function goneAndActivityDeletedIds(array $stops, array $liveActivityIds): array
	{
		$goneIds = [];
		$activityDeletedIds = [];
		foreach ($stops as $stop)
		{
			$activityId = $stop['visitId'];
			if ($activityId === null)
			{
				continue;
			}

			if (!isset($liveActivityIds[$activityId]))
			{
				$goneIds[$activityId] = true;
			}
			elseif ($liveActivityIds[$activityId] && $stop['issueId'] !== null && $stop['deliveryStatus'] === null)
			{
				$activityDeletedIds[$activityId] = true;
			}
		}

		return [$goneIds, $activityDeletedIds];
	}

	/**
	 * The issued stops that wait for a mark after their activity is deleted in CRM, as the day shows them: the stop
	 * of a visit that is gone is `activityDeleted` as well ({@see self::get()}). A cancelled stop does not wait.
	 *
	 * @param list<SummaryStop> $stops
	 * @param array<int, true> $activityDeletedIds the visits that are gone and those whose activity is deleted
	 * @param array<int, true> $cancelledIds the visits the manager cancelled
	 */
	private function deletedUnmarkedCount(array $stops, array $activityDeletedIds, array $cancelledIds): int
	{
		$count = 0;
		foreach ($stops as $stop)
		{
			if (
				$stop['issueId'] !== null
				&& $stop['deliveryStatus'] === null
				&& $this->isActivityDeleted($stop, $activityDeletedIds)
				&& !$this->isCancelledUnmarked($stop, $cancelledIds)
			)
			{
				$count++;
			}
		}

		return $count;
	}

	/**
	 * @param SummaryStop $stop
	 * @param array<int, true> $deletedActivityIds
	 */
	private function isActivityDeleted(array $stop, array $deletedActivityIds): bool
	{
		return $stop['visitId'] !== null && isset($deletedActivityIds[$stop['visitId']]);
	}

	/**
	 * @param SummaryStop $stop
	 * @param array<int, true> $cancelledIds the visits the manager cancelled
	 */
	private function isCancelledUnmarked(array $stop, array $cancelledIds): bool
	{
		return $stop['deliveryStatus'] === null && $stop['visitId'] !== null && isset($cancelledIds[$stop['visitId']]);
	}

	/**
	 * Whether the manager cancelled each visit and the moment of its last cancel or restore; a record without them is
	 * of a visit that is not cancelled.
	 *
	 * @param array<int, DeliveryActivity> $activities by identifier
	 * @return array<int, VisitCancel> by identifier
	 */
	private function cancelsOf(array $activities): array
	{
		return array_map(
			static fn (array $activity): array => [
				'isCancelled' => $activity['isCancelled'] ?? false,
				'cancelledAt' => $activity['cancelledAt'] ?? null,
			],
			$activities,
		);
	}

	/**
	 * The visits of the stops: those on the date of the runs and those the stops still hold from another date.
	 *
	 * @param list<StoredStop> $stops
	 * @param array<int, DeliveryActivity> $activitiesOnDate by identifier
	 * @return array<int, DeliveryActivity> by identifier; a visit the source does not give is absent
	 */
	private function activitiesOf(array $stops, array $activitiesOnDate): array
	{
		$unknownIds = [];
		foreach ($stops as $stop)
		{
			$activityId = $stop['visitId'];
			if ($activityId !== null && !isset($activitiesOnDate[$activityId]))
			{
				$unknownIds[$activityId] = true;
			}
		}

		if ($unknownIds === [])
		{
			return $activitiesOnDate;
		}

		return $activitiesOnDate + $this->activitySource()->getByIds(array_keys($unknownIds));
	}

	/**
	 * A stop goes with the deal of its visit and the client the visit keeps: the visit is moved to another deal when
	 * its activity is bound to that deal or the deals are merged in CRM, and an issued stop is not synced any more.
	 * The place of the stop stays as it is; a stop whose visit is gone keeps its own deal.
	 *
	 * @param list<StoredStop> $stops
	 * @param array<int, DeliveryActivity> $activities by identifier
	 * @return list<StoredStop>
	 */
	private function withDealsOfVisits(array $stops, array $activities): array
	{
		foreach ($stops as &$stop)
		{
			$activity = $stop['visitId'] === null ? null : $activities[$stop['visitId']] ?? null;
			if ($activity !== null)
			{
				$stop['dealId'] = $activity['dealId'];
				$stop['clientType'] = $activity['clientType'];
				$stop['clientId'] = $activity['clientId'];
			}
		}
		unset($stop);

		return $stops;
	}

	/**
	 * A product is deleted from the deal when the deal no longer has its row. The rows are read only for a deal the
	 * user can read: a deal the user may not read does not come back, and its products are not shown as deleted; a
	 * readable deal without rows has every product of the visit deleted. The rows of all the deals of the stops are
	 * read at once.
	 *
	 * @param list<StoredStop> $stops
	 * @param array<int, DeliveryActivity> $activities by identifier
	 * @param array<int, DealFields> $dealFields stop id => fields of a stop whose deal the user can read
	 * @return array<int, array{deliveryReason: string|null, products: list<RunStopProduct>}> by stop id
	 */
	private function visitFieldsOf(array $stops, array $activities, array $dealFields): array
	{
		$activitiesOfStops = [];
		$dealIdsWithProducts = [];
		foreach ($stops as $stop)
		{
			$activity = $stop['visitId'] === null ? null : $activities[$stop['visitId']] ?? null;
			if ($activity === null)
			{
				continue;
			}

			$activitiesOfStops[$stop['id']] = $activity;
			if ($activity['products'] !== [] && isset($dealFields[$stop['id']]))
			{
				$dealIdsWithProducts[$activity['dealId']] = $activity['dealId'];
			}
		}

		$rowIdsByDeal = [];
		if ($dealIdsWithProducts !== [])
		{
			$rowsByDeal = $this->dealProductReader()->rowsByDeals($this->userId, array_values($dealIdsWithProducts));
			foreach ($rowsByDeal as $dealId => $rows)
			{
				$rowIdsByDeal[$dealId] = array_column($rows, 'productRowId');
			}
		}

		$fields = [];
		foreach ($activitiesOfStops as $stopId => $activity)
		{
			$dealRowIds = null;
			if ($activity['products'] !== [] && isset($dealFields[$stopId]))
			{
				$dealRowIds = $rowIdsByDeal[$activity['dealId']] ?? null;
			}

			$fields[$stopId] = [
				'deliveryReason' => $activity['deliveryReason'] ?? null,
				'products' => array_map(
					static fn (array $product): array => [
						'productRowId' => $product['productRowId'],
						'name' => $product['name'],
						'measure' => $product['measure'],
						'quantity' => $product['quantity'],
						'isDeletedFromDeal' => $dealRowIds !== null
							&& !in_array($product['productRowId'], $dealRowIds, true),
					],
					$activity['products'],
				),
			];
		}

		return $fields;
	}

	/**
	 * An issued stop is marked on any date, before the date comes as well (Р59), and after the activity is closed or
	 * deleted in CRM; the stop of a visit that is gone is not, nor is a cancelled one without a mark (decision of the
	 * sync 12.11): a cancelled stop keeps its buttons only if it was marked before the cancel.
	 * An unissued stop with an active visit can move to another date. On a past date other fields cannot be edited,
	 * and only a cancelled unissued stop can be removed.
	 *
	 * @param list<RunGroup> $groups
	 * @param array<int, array{deliveryReason: string|null, products: list<RunStopProduct>}> $visitFields by stop id
	 * @param array<int, true> $goneActivityIds
	 * @return list<RunGroup>
	 */
	private function withVisitFields(
		array $groups,
		array $visitFields,
		bool $canMark,
		array $goneActivityIds,
		bool $isPast,
	): array
	{
		$visitIds = [];
		foreach ($groups as $group)
		{
			foreach ($group['stops'] as $stop)
			{
				if ($stop['activityId'] !== null)
				{
					$visitIds[$stop['activityId']] = $stop['activityId'];
				}
			}
		}
		$marks = (new ExecutorSubmissionRepository())->findByVisitIds(array_values($visitIds));

		foreach ($groups as &$group)
		{
			foreach ($group['stops'] as &$stop)
			{
				$isGone = $stop['activityId'] !== null && isset($goneActivityIds[$stop['activityId']]);
				$stop['deliveryReason'] = $visitFields[$stop['id']]['deliveryReason'] ?? null;
				$mark = $marks[$stop['activityId']] ?? null;
				$stop['hasExecutorMark'] = $mark !== null;
				$stop['executorMarkTime'] = $mark === null ? null : $mark['submittedAt']->getTimestamp();
				$stop['products'] = $visitFields[$stop['id']]['products'] ?? [];
				$stop['canMark'] = $canMark
					&& $stop['issued']
					&& !$isGone
					&& !($stop['isCancelled'] && $stop['deliveryStatus'] === null);
				$stop['canMoveDate'] = (!$stop['issued'] || $stop['deliveryStatus'] === null)
					&& $stop['activityId'] !== null
					&& !$stop['activityDeleted']
					&& !$stop['isCancelled'];
				if ($isPast)
				{
					$stop['canEdit'] = false;
					$stop['canEditFields'] = false;
					$stop['canRemove'] = !$stop['issued'] && $stop['isCancelled'];
				}
			}
			unset($stop);
		}
		unset($group);

		return $groups;
	}

	/**
	 * Counts the rows the table lets mark: an issued stop is markable after its activity is deleted in CRM as well,
	 * the stop of a visit that is gone is not ({@see withVisitFields()}). A cancelled stop is marked, but only its mark
	 * is counted: without one it does not wait for it. The counts do not depend on the date: whether a date waits for
	 * the marks the client tells by the date, only a date before today waits.
	 *
	 * @param list<SummaryStop> $stops
	 * @param array<int, true> $goneActivityIds the visits the source does not give any more
	 * @param array<int, true> $cancelledIds the visits the manager cancelled
	 * @return array{markable: int, delivered: int, notDelivered: int}
	 */
	private function markCounts(array $stops, array $goneActivityIds, array $cancelledIds): array
	{
		$counts = ['markable' => 0, 'delivered' => 0, 'notDelivered' => 0];
		foreach ($stops as $stop)
		{
			if (
				$stop['issueId'] === null
				|| $this->isActivityDeleted($stop, $goneActivityIds)
				|| $this->isCancelledUnmarked($stop, $cancelledIds)
			)
			{
				continue;
			}

			$counts['markable']++;
			if ($stop['deliveryStatus'] === StopRepository::DELIVERY_STATUS_DELIVERED)
			{
				$counts['delivered']++;
			}
			elseif ($stop['deliveryStatus'] === StopRepository::DELIVERY_STATUS_NOT_DELIVERED)
			{
				$counts['notDelivered']++;
			}
		}

		return $counts;
	}

	/**
	 * @param list<SummaryStop> $stops
	 * @return list<array{visitId: int|null, driverId: int|null, issued: bool}>
	 */
	private function countedStops(array $stops): array
	{
		return array_map(
			static fn (array $stop): array => [
				'visitId' => $stop['visitId'],
				'driverId' => $stop['driverId'],
				'issued' => $stop['issueId'] !== null,
			],
			$stops,
		);
	}

	/**
	 * @param list<StoredStop> $stops by identifier
	 * @param list<StoredZone> $zones by identifier
	 * @param array<int, array{id: int, name: string, avatar: string}> $cards
	 * @param array<int, DealFields> $dealFields stop id => fields of a stop whose deal the user can read
	 * @param array<int, string> $colors
	 * @param array<int, true> $deletedActivityIds
	 * @param array<int, VisitCancel> $cancels by visit
	 * @param array<int, DateTime> $issuedAtById the time of each issue of the stops
	 * @param array<int, PrintedSheet> $sheets by driver
	 * @param array<int, array{kind: string, dateTo: string}> $absences by driver, of the absent ones on the date
	 * @param list<int> $changedDriverIds
	 * @param list<int> $dayOffDriverIds the drivers marked as not working on the date; a group with no stops each
	 * @return list<RunGroup>
	 */
	private function group(
		array $stops,
		array $zones,
		array $cards,
		array $dealFields,
		array $colors,
		array $deletedActivityIds,
		array $cancels,
		array $issuedAtById,
		array $sheets,
		array $absences,
		array $changedDriverIds,
		bool $isReorderable,
		?DriverZoneCoverage $coverage,
		array $dayOffDriverIds = [],
	): array
	{
		$zoneTitles = array_column($zones, 'title', 'id');

		/** @var array<int, list<StoredStop>> $stopsByDriver */
		$stopsByDriver = [];
		$driverlessStops = [];
		foreach ($stops as $stop)
		{
			if ($stop['driverId'] === null)
			{
				$driverlessStops[] = $stop;
			}
			else
			{
				$stopsByDriver[$stop['driverId']][] = $stop;
			}
		}

		$groups = [];
		if ($driverlessStops !== [])
		{
			$groups[] = $this->presentGroup(
				null,
				null,
				null,
				[],
				null,
				$driverlessStops,
				$zoneTitles,
				$zones,
				$dealFields,
				$deletedActivityIds,
				$cancels,
				[],
				null,
				null,
				false,
				$isReorderable,
				$coverage,
			);
		}

		foreach ($dayOffDriverIds as $driverId)
		{
			$stopsByDriver[$driverId] ??= [];
		}

		$driverGroups = [];
		foreach ($stopsByDriver as $driverId => $driverStops)
		{
			$driverGroups[] = $this->presentGroup(
				$driverId,
				$cards[$driverId]['name'] ?? '',
				$cards[$driverId]['avatar'] ?? '',
				$this->zoneTitlesOf($driverId, $zones),
				$colors[$driverId] ?? null,
				$driverStops,
				$zoneTitles,
				$zones,
				$dealFields,
				$deletedActivityIds,
				$cancels,
				$issuedAtById,
				$sheets[$driverId] ?? null,
				$absences[$driverId] ?? null,
				in_array($driverId, $changedDriverIds, true),
				$isReorderable,
				$coverage,
			);
		}

		usort(
			$driverGroups,
			static fn (array $left, array $right): int => self::orderKey($left) <=> self::orderKey($right),
		);

		return [...$groups, ...$driverGroups];
	}

	/**
	 * @param list<int> $driverIds
	 * @param array<int, array{id: int, name: string, avatar: string}> $cards
	 * @param array<int, string> $colors
	 * @return list<ListedDriver>
	 */
	private function listedDrivers(array $driverIds, array $cards, array $colors): array
	{
		$drivers = [];
		foreach ($driverIds as $driverId)
		{
			$drivers[] = [
				'id' => $driverId,
				'name' => $cards[$driverId]['name'] ?? '',
				'avatar' => $cards[$driverId]['avatar'] ?? '',
				'color' => $colors[$driverId] ?? null,
			];
		}

		usort(
			$drivers,
			static fn (array $left, array $right): int
				=> [mb_strtolower($left['name']), $left['id']] <=> [mb_strtolower($right['name']), $right['id']],
		);

		return $drivers;
	}

	/**
	 * Drivers go by name regardless of the case, namesakes by identifier.
	 *
	 * @param RunGroup $group
	 * @return array{string, int|null}
	 */
	private static function orderKey(array $group): array
	{
		return [mb_strtolower((string)$group['driverName']), $group['driverId']];
	}

	/**
	 * The window of a group runs from the earliest start to the latest end of the windows the group shows, whatever
	 * the order of its list.
	 *
	 * @param list<string> $driverZoneTitles
	 * @param list<StoredStop> $stops by identifier
	 * @param array<int, string> $zoneTitles zone id => title
	 * @param list<StoredZone> $zones by identifier
	 * @param array<int, DealFields> $dealFields stop id => fields of a stop whose deal the user can read
	 * @param array<int, true> $deletedActivityIds
	 * @param array<int, VisitCancel> $cancels by visit
	 * @param array<int, DateTime> $issuedAtById the time of each issue of the stops
	 * @param PrintedSheet|null $sheet the last print of the sheet of the driver
	 * @param array{kind: string, dateTo: string}|null $absence of the driver on the date of the runs
	 * @return RunGroup
	 */
	private function presentGroup(
		?int $driverId,
		?string $driverName,
		?string $driverAvatar,
		array $driverZoneTitles,
		?string $color,
		array $stops,
		array $zoneTitles,
		array $zones,
		array $dealFields,
		array $deletedActivityIds,
		array $cancels,
		array $issuedAtById,
		?array $sheet,
		?array $absence,
		bool $isOrderChanged,
		bool $isReorderable,
		?DriverZoneCoverage $coverage,
	): array
	{
		$presentedStops = [];
		foreach ((new ListOrder())->sort($stops, $driverId !== null) as $index => $stop)
		{
			$presentedStops[] = $this->presentStop(
				$stop,
				$index + 1,
				$zoneTitles,
				$zones,
				$dealFields[$stop['id']] ?? null,
				$this->isActivityDeleted($stop, $deletedActivityIds),
				$stop['visitId'] !== null && ($cancels[$stop['visitId']]['isCancelled'] ?? false),
				$isReorderable,
				$coverage,
			);
		}
		$windowStarts = array_filter(array_column($presentedStops, 'windowFrom'), 'is_int');
		$windowEnds = array_filter(array_column($presentedStops, 'windowTo'), 'is_int');

		return [
			'driverId' => $driverId,
			'driverName' => $driverName,
			'driverAvatar' => $driverAvatar,
			'zoneTitles' => $driverZoneTitles,
			'color' => $color,
			'stopCount' => count($stops),
			'windowFrom' => $windowStarts === [] ? null : min($windowStarts),
			'windowTo' => $windowEnds === [] ? null : max($windowEnds),
			'orderSource' => $this->orderSourceOf($driverId, $stops),
			'orderChanged' => $isOrderChanged,
			'issuedAt' => $this->lastIssuedAt($stops, $issuedAtById)?->format(\DateTimeInterface::ATOM),
			'printedAt' => $sheet === null ? null : $sheet['printedAt']->format(\DateTimeInterface::ATOM),
			'sheetChanged' => $sheet !== null
				&& (
					$this->hasIssueAfter($stops, $sheet['issueId'])
					|| $this->hasCancelAfter($stops, $cancels, $sheet['printedAt'])
					|| ($sheet['leftAt'] !== null && $sheet['leftAt'] > $sheet['printedAt'])
				),
			'absence' => $absence === null ? null : ['kind' => $absence['kind'], 'dateTo' => $absence['dateTo']],
			'stops' => $presentedStops,
		];
	}

	/**
	 * @param list<StoredStop> $stops
	 */
	private function hasIssueAfter(array $stops, int $issueId): bool
	{
		foreach ($stops as $stop)
		{
			if ($stop['issueId'] !== null && $stop['issueId'] > $issueId)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<StoredStop> $stops
	 * @param array<int, DateTime> $issuedAtById
	 */
	private function lastIssuedAt(array $stops, array $issuedAtById): ?DateTime
	{
		$last = null;
		foreach ($stops as $stop)
		{
			$issuedAt = $stop['issueId'] === null ? null : ($issuedAtById[$stop['issueId']] ?? null);
			if ($issuedAt !== null && ($last === null || $issuedAt->getTimestamp() > $last->getTimestamp()))
			{
				$last = $issuedAt;
			}
		}

		return $last;
	}

	/**
	 * An issued stop cancelled or restored after the print is on the paper as it was before.
	 *
	 * @param list<StoredStop> $stops
	 * @param array<int, VisitCancel> $cancels by visit
	 */
	private function hasCancelAfter(array $stops, array $cancels, DateTime $printedAt): bool
	{
		foreach ($stops as $stop)
		{
			$cancelledAt = $stop['visitId'] === null ? null : ($cancels[$stop['visitId']]['cancelledAt'] ?? null);
			if (
				$stop['issueId'] !== null
				&& $cancelledAt !== null
				&& $cancelledAt->getTimestamp() > $printedAt->getTimestamp()
			)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * A visit without a stop as a stop without a driver, identified by the visit, so the deal, the products and
	 * the order of the list are read for it as for a stop.
	 *
	 * @param DeliveryActivity $activity
	 * @return StoredStop
	 */
	private function stopOfVisit(array $activity): array
	{
		return [
			'id' => $activity['activityId'],
			'runId' => 0,
			'deliveryDate' => $activity['date'],
			'dealId' => $activity['dealId'],
			'clientType' => $activity['clientType'],
			'clientId' => $activity['clientId'],
			'address' => $activity['address'],
			'latitude' => $activity['latitude'],
			'longitude' => $activity['longitude'],
			'windowFrom' => $activity['windowFrom'],
			'windowTo' => $activity['windowTo'],
			'driverId' => null,
			'reasonCode' => null,
			'reasonZoneId' => null,
			'isPinned' => false,
			'issueId' => null,
			'activityId' => null,
			'crmMark' => StopRepository::CRM_MARK_NONE,
			'visitId' => $activity['activityId'],
			'comment' => $activity['comment'],
			'sort' => null,
			'deliveryStatus' => null,
			'sortSource' => null,
			'reasonValue' => null,
			'issuedNumber' => null,
			'sheetMark' => null,
			'driverSetBy' => null,
			'serviceMinutes' => null,
			'issuedAt' => null,
		];
	}

	/**
	 * A stop without a visit keeps the place the registry of the clients gave it: its address, coordinates, window and
	 * comment go out only when the user can read both the deal and the client, by the names {@see ClientReader} gave.
	 * The visit fields and the marks of a stop are filled in later ({@see self::withVisitFields()}).
	 *
	 * @param StoredStop $stop
	 * @param array<int, string> $zoneTitles zone id => title
	 * @param list<StoredZone> $zones by identifier
	 * @param DealFields|null $dealFields null when the user cannot read the deal or the deal is gone
	 * @param bool $isCancelled the manager cancelled the visit of the stop: one not issued is removed even after its
	 *     activity is deleted
	 * @return RunStop
	 */
	private function presentStop(
		array $stop,
		int $number,
		array $zoneTitles,
		array $zones,
		?array $dealFields,
		bool $isActivityDeleted,
		bool $isCancelled,
		bool $isReorderable,
		?DriverZoneCoverage $coverage,
	): array
	{
		$isPlaceShown = $stop['visitId'] !== null
			|| ($dealFields !== null && $dealFields['clientName'] !== null);
		$latitude = $isPlaceShown ? $stop['latitude'] : null;
		$longitude = $isPlaceShown ? $stop['longitude'] : null;
		$zoneIds = $latitude === null || $longitude === null ? [] : $this->zoneIdsOf($latitude, $longitude, $zones);
		$canEdit = $stop['issueId'] === null && !$isActivityDeleted;
		$isOutOfZones = $coverage !== null
			&& $stop['driverId'] !== null
			&& $stop['issueId'] === null
			&& $isPlaceShown
			&& $stop['latitude'] !== null
			&& $stop['longitude'] !== null
			&& !$coverage->isCovered($stop['driverId'], $stop['latitude'], $stop['longitude'])
		;

		return [
			'id' => $stop['id'],
			'number' => $number,
			'dealId' => $dealFields === null ? null : $stop['dealId'],
			'dealTitle' => $dealFields['dealTitle'] ?? null,
			'dealUrl' => $dealFields === null ? null : $this->dealReader()->detailUrl($stop['dealId']),
			'dealManager' => $dealFields['dealManager'] ?? null,
			'clientName' => $dealFields['clientName'] ?? null,
			'address' => $isPlaceShown ? $stop['address'] : null,
			'latitude' => $latitude,
			'longitude' => $longitude,
			'zoneIds' => $zoneIds,
			'windowFrom' => $isPlaceShown ? $stop['windowFrom'] : null,
			'windowTo' => $isPlaceShown ? $stop['windowTo'] : null,
			'comment' => $isPlaceShown ? $stop['comment'] : null,
			'driverId' => $stop['driverId'],
			'reason' => $this->reasonOf($stop, $zoneTitles),
			'isPinned' => $stop['isPinned'],
			'issued' => $stop['issueId'] !== null,
			'issueId' => $stop['issueId'],
			'crmMark' => $stop['crmMark'],
			'restricted' => $dealFields === null,
			'activityId' => $stop['visitId'],
			'activityDeleted' => $isActivityDeleted,
			'isCancelled' => $isCancelled,
			'canEdit' => $canEdit,
			'canEditFields' => $canEdit && $stop['visitId'] !== null,
			'canMoveDate' => false,
			'canRemove' => $canEdit || ($isCancelled && $stop['issueId'] === null),
			'deliveryStatus' => $stop['deliveryStatus'],
			'deliveryReason' => null,
			'hasExecutorMark' => false,
			'executorMarkTime' => null,
			'canMark' => false,
			'issuedNumber' => $stop['issuedNumber'],
			'sheetMark' => $stop['sheetMark'],
			'canReorder' => $isReorderable && $stop['driverId'] !== null && !$isActivityDeleted,
			'outOfZones' => $isOutOfZones,
			'products' => [],
		];
	}

	/**
	 * The order of the visits of a group: manual when a stop that is not issued has a place given by hand, by route
	 * when such a stop has a place a goal gave, the rule of the list otherwise. The group without a driver keeps the
	 * rule of the list whatever places its stops have.
	 *
	 * @param list<StoredStop> $stops
	 * @return 'rule'|'manual'|'route'
	 */
	private function orderSourceOf(?int $driverId, array $stops): string
	{
		if ($driverId === null)
		{
			return self::ORDER_SOURCE_RULE;
		}

		$source = self::ORDER_SOURCE_RULE;
		foreach ($stops as $stop)
		{
			if ($stop['issueId'] !== null || $stop['sortSource'] === null)
			{
				continue;
			}

			if ($stop['sortSource'] === StopRepository::SORT_SOURCE_MANUAL)
			{
				return StopRepository::SORT_SOURCE_MANUAL;
			}

			$source = StopRepository::SORT_SOURCE_ROUTE;
		}

		return $source;
	}

	/**
	 * One reason goes out: the address not found on the map, then the driver chosen by hand, then the stored reason
	 * of the choice with its value.
	 *
	 * @param StoredStop $stop
	 * @param array<int, string> $zoneTitles zone id => title
	 * @return array{code: string, zoneTitle: string|null, value: int|null}|null
	 */
	private function reasonOf(array $stop, array $zoneTitles): ?array
	{
		if ($stop['isPinned'] && $stop['reasonCode'] !== DriverAssigner::REASON_ADDRESS_NOT_FOUND)
		{
			return ['code' => self::REASON_MANUAL, 'zoneTitle' => null, 'value' => null];
		}

		if ($stop['reasonCode'] === null)
		{
			return null;
		}

		// Unmarked timing reasons may have been calculated from a private schedule.
		if (
			TimingReason::requiresScheduleAccess($stop['reasonCode'])
			&& !($this->showPlannedHours ??= $this->canViewPlannedHours())
		)
		{
			return null;
		}

		return [
			'code' => TimingReason::displayCode($stop['reasonCode']),
			'zoneTitle' => $stop['reasonZoneId'] === null ? null : ($zoneTitles[$stop['reasonZoneId']] ?? null),
			'value' => $stop['reasonValue'],
		];
	}

	/**
	 * @param list<StoredZone> $zones by identifier
	 * @return list<string>
	 */
	private function zoneTitlesOf(int $driverId, array $zones): array
	{
		$titles = [];
		foreach ($zones as $zone)
		{
			if (in_array($driverId, $zone['driverIds'], true))
			{
				$titles[] = $zone['title'];
			}
		}

		return $titles;
	}

	/**
	 * @return list<StoredZone>
	 */
	private function zones(): array
	{
		return $this->zones ??= $this->zoneRepository()->listAll();
	}

	/**
	 * The stored box of a zone is checked first, the parts only for the zones the point may fall in.
	 *
	 * @param list<StoredZone> $zones by identifier
	 * @return list<int> by identifier
	 */
	private function zoneIdsOf(float $lat, float $lon, array $zones): array
	{
		$geometry = new ZoneGeometry();
		$zoneIds = [];
		foreach ($zones as $zone)
		{
			$box = $zone['bbox'];
			/** @var list<list<array{float|int, float|int}>> $parts saved by the zone command after validation */
			$parts = $zone['parts'];
			if (
				$lat >= $box['minLat']
				&& $lat <= $box['maxLat']
				&& $lon >= $box['minLon']
				&& $lon <= $box['maxLon']
				&& $geometry->contains($parts, $lat, $lon)
			)
			{
				$zoneIds[] = $zone['id'];
			}
		}

		return $zoneIds;
	}
}
