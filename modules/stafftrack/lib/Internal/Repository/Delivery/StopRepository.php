<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\ORM\Data\Result;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Bitrix\StaffTrack\Internal\Model\Delivery\IssueTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\RunTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\StopTable;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\DistributionPlan;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\ZoneRemovalRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverAssigner;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;

/**
 * Stops of the runs. A date is read in the shared runs of the date by the copy of the date each stop keeps.
 *
 * The repository neither validates nor opens a transaction: both belong to the command that writes. The mark of a stop
 * claimed for its activity in CRM ({@see self::claimForActivity()}) does not go out: readers get it as none. A claim an
 * issue left behind when it broke is found by the next issue under the lock of the runs ({@see self::claimedIds()}).
 *
 * A stop gives its own time at the stop in minutes, null for the one of the portal, and the time of its issue.
 *
 * @phpstan-type StoredStop array{
 *     id: int,
 *     runId: int,
 *     deliveryDate: Date,
 *     dealId: int,
 *     clientType: string,
 *     clientId: int,
 *     address: string,
 *     latitude: float|null,
 *     longitude: float|null,
 *     windowFrom: int|null,
 *     windowTo: int|null,
 *     driverId: int|null,
 *     reasonCode: string|null,
 *     reasonZoneId: int|null,
 *     isPinned: bool,
 *     issueId: int|null,
 *     activityId: int|null,
 *     crmMark: string,
 *     visitId: int|null,
 *     comment: string,
 *     sort: int|null,
 *     deliveryStatus: string|null,
 *     sortSource: 'manual'|'route'|null,
 *     reasonValue: int|null,
 *     issuedNumber: int|null,
 *     sheetMark: string|null,
 *     driverSetBy: int|null,
 *     serviceMinutes: int|null,
 *     issuedAt: DateTime|null,
 * }
 * @phpstan-type ReturnStop array{
 *     id: int, runId: int, visitId: ?int, driverId: ?int, issueId: ?int, deliveryStatus: ?string
 * }
 * @phpstan-type PlaceOwner array{id: int, visitId: ?int, dealId: int, clientType: string, clientId: int}
 * @phpstan-type SummaryStop array{
 *     id: int,
 *     runId: int,
 *     visitId: int|null,
 *     driverId: int|null,
 *     issueId: int|null,
 *     deliveryStatus: string|null,
 * }
 * @phpstan-type SheetStop array{
 *     id: int,
 *     runId: int,
 *     visitId: int|null,
 *     driverId: int|null,
 *     issueId: int|null,
 *     issuedNumber: int|null,
 *     sort: int|null,
 *     sortSource: 'manual'|'route'|null,
 *     windowFrom: int|null,
 *     windowTo: int|null,
 *     latitude: float|null,
 *     longitude: float|null,
 * }
 * @phpstan-type AwaitingStop array{
 *     id: int,
 *     visitId: int|null,
 *     driverId: int|null,
 *     latitude: float|null,
 *     longitude: float|null,
 * }
 * @phpstan-type NewStop array{
 *     runId: int,
 *     deliveryDate: Date,
 *     dealId: int,
 *     clientType: string,
 *     clientId: int,
 *     address: string,
 *     latitude?: float|null,
 *     longitude?: float|null,
 *     windowFrom?: int|null,
 *     windowTo?: int|null,
 *     driverId?: int|null,
 *     reasonCode?: string|null,
 *     reasonZoneId?: int|null,
 * }
 * @phpstan-type StopExpected array{
 *     window?: array{from: ?int, to: ?int},
 *     address?: string,
 *     comment?: string,
 * }
 * @phpstan-type PlanTimes array{arrival: ?int, departure: ?int, source: ?string}
 * @phpstan-import-type DeliveryActivity from DeliveryActivitySource
 * @phpstan-import-type StopChanges from DeliveryActivitySource
 * @phpstan-import-type Placement from DistributionPlan
 */
class StopRepository
{
	public const CRM_MARK_NONE = 'none';
	public const CRM_MARK_CREATED = 'created';
	public const CRM_MARK_FAILED = 'failed';
	/** Stored only: the stop is claimed for its activity in CRM. */
	public const CRM_MARK_PENDING = 'pending';
	public const DELIVERY_STATUS_DELIVERED = 'delivered';
	public const DELIVERY_STATUS_NOT_DELIVERED = 'not_delivered';
	/** The place of a stop in the group of its driver was given by hand: a reorder or a move. */
	public const SORT_SOURCE_MANUAL = 'manual';
	/** The place of a stop in the group of its driver was given by a goal that builds routes. */
	public const SORT_SOURCE_ROUTE = 'route';
	public const SHEET_MARK_NEW = 'new';
	public const SHEET_MARK_MOVED = 'moved';
	/** The time of an issued stop was fixed by roads. */
	public const PLAN_SOURCE_ROADS = 'R';
	/** The time of an issued stop was fixed by the straight line (PRD Р33). */
	public const PLAN_SOURCE_STRAIGHT = 'S';

	private const PLAN_READ_BATCH = 1000;
	private const SELECT = [
		'ID',
		'RUN_ID',
		'DELIVERY_DATE',
		'DEAL_ID',
		'CLIENT_TYPE',
		'CLIENT_ID',
		'ADDRESS',
		'LATITUDE',
		'LONGITUDE',
		'WINDOW_FROM',
		'WINDOW_TO',
		'DRIVER_ID',
		'REASON_CODE',
		'REASON_ZONE_ID',
		'IS_PINNED',
		'ISSUE_ID',
		'ACTIVITY_ID',
		'CRM_MARK',
		'VISIT_ID',
		'COMMENT',
		'SORT',
		'DELIVERY_STATUS',
		'SORT_SOURCE',
		'REASON_VALUE',
		'ISSUED_NUMBER',
		'SHEET_MARK',
		'DRIVER_SET_BY',
		'SERVICE_MINUTES',
	];

	/** The fields of a stop a distribution is calculated on and the other operations of the runs change. */
	private const FINGERPRINT_SELECT = [
		'ID',
		'DRIVER_ID',
		'IS_PINNED',
		'SORT',
		'SORT_SOURCE',
		'ISSUE_ID',
		'WINDOW_FROM',
		'WINDOW_TO',
		'LATITUDE',
		'LONGITUDE',
		'ADDRESS',
		'SERVICE_MINUTES',
	];

	/**
	 * @return StoredStop|null
	 */
	public function get(int $id): ?array
	{
		$row = StopTable::query()
			->setSelect(self::SELECT)
			->where('ID', $id)
			->fetch()
		;

		return is_array($row) ? $this->presentAll([$row])[0] : null;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, PlaceOwner> by stop id
	 */
	public function placeOwnersByIds(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		$rows = StopTable::query()
			->setSelect(['ID', 'VISIT_ID', 'DEAL_ID', 'CLIENT_TYPE', 'CLIENT_ID'])
			->whereIn('ID', $ids)
			->exec()
		;
		$owners = [];
		while ($row = $rows->fetch())
		{
			$id = (int)$row['ID'];
			$owners[$id] = [
				'id' => $id,
				'visitId' => $row['VISIT_ID'] === null ? null : (int)$row['VISIT_ID'],
				'dealId' => (int)$row['DEAL_ID'],
				'clientType' => (string)$row['CLIENT_TYPE'],
				'clientId' => (int)$row['CLIENT_ID'],
			];
		}

		return $owners;
	}

	/**
	 * @param list<int> $runIds
	 * @return \Generator<int, array<int, array{
	 *     id: int, visitId: null, dealId: int, clientType: string, clientId: int, runId: int, driverId: int
	 * }>> issued legacy stops, by stop id
	 */
	public function eachIssuedLegacyPlaceOwnerBatch(array $runIds): \Generator
	{
		foreach (array_chunk($runIds, self::PLAN_READ_BATCH) as $runBatch)
		{
			$rows = StopTable::query()
				->setSelect(['ID', 'RUN_ID', 'DRIVER_ID', 'DEAL_ID', 'CLIENT_TYPE', 'CLIENT_ID'])
				->whereIn('RUN_ID', $runBatch)
				->whereNotNull('DRIVER_ID')
				->whereNotNull('ISSUE_ID')
				->whereNull('VISIT_ID')
				->exec()
			;
			$owners = [];
			while ($row = $rows->fetch())
			{
				$id = (int)$row['ID'];
				$owners[$id] = [
					'id' => $id,
					'visitId' => null,
					'dealId' => (int)$row['DEAL_ID'],
					'clientType' => (string)$row['CLIENT_TYPE'],
					'clientId' => (int)$row['CLIENT_ID'],
					'runId' => (int)$row['RUN_ID'],
					'driverId' => (int)$row['DRIVER_ID'],
				];
				if (count($owners) === self::PLAN_READ_BATCH)
				{
					yield $owners;
					$owners = [];
				}
			}
			if ($owners !== [])
			{
				yield $owners;
			}
		}
	}

	/**
	 * @return list<StoredStop> by identifier
	 */
	public function listByRun(int $runId): array
	{
		return $this->presentAll(
			StopTable::query()
				->setSelect(self::SELECT)
				->where('RUN_ID', $runId)
				->setOrder(['ID' => 'ASC'])
				->fetchAll()
		);
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, ReturnStop> by stop identifier
	 */
	public function returnStopsByIds(int $runId, array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		$rows = StopTable::query()
			->setSelect(['ID', 'VISIT_ID', 'DRIVER_ID', 'ISSUE_ID', 'DELIVERY_STATUS'])
			->where('RUN_ID', $runId)
			->whereIn('ID', $ids)
			->fetchAll()
		;
		$stops = [];
		foreach ($rows as $row)
		{
			$id = (int)$row['ID'];
			$stops[$id] = [
				'id' => $id,
				'runId' => $runId,
				'visitId' => $row['VISIT_ID'] === null ? null : (int)$row['VISIT_ID'],
				'driverId' => $row['DRIVER_ID'] === null ? null : (int)$row['DRIVER_ID'],
				'issueId' => $row['ISSUE_ID'] === null ? null : (int)$row['ISSUE_ID'],
				'deliveryStatus' => $row['DELIVERY_STATUS'],
			];
		}

		return $stops;
	}

	/**
	 * @param list<Date> $dates
	 * @return array<string, list<array{id: int, driverId: int, visitId: ?int, issueId: ?int, deliveryStatus: ?string}>>
	 */
	public function listDriverImpactByDates(int $driverId, array $dates): array
	{
		if ($dates === [])
		{
			return [];
		}

		$rows = StopTable::query()
			->registerRuntimeField(new Reference('RUN', RunTable::class, Join::on('this.RUN_ID', 'ref.ID')))
			->setSelect(['ID', 'VISIT_ID', 'ISSUE_ID', 'DELIVERY_STATUS', 'DAY' => 'RUN.RUN_DATE'])
			->where('DRIVER_ID', $driverId)
			->where('RUN.AUTHOR_ID', RunRepository::SHARED_AUTHOR_ID)
			->whereIn('RUN.RUN_DATE', $dates)
			->setOrder(['ID' => 'ASC'])
			->exec()
		;
		$byDay = [];
		while ($row = $rows->fetch())
		{
			$byDay[$row['DAY']->format('Y-m-d')][] = [
				'id' => (int)$row['ID'],
				'driverId' => $driverId,
				'visitId' => $row['VISIT_ID'] === null ? null : (int)$row['VISIT_ID'],
				'issueId' => $row['ISSUE_ID'] === null ? null : (int)$row['ISSUE_ID'],
				'deliveryStatus' => $row['DELIVERY_STATUS'],
			];
		}

		return $byDay;
	}

	/**
	 * @param list<int> $runIds
	 * @return array<int, array{stops: list<StoredStop>, planTimes: array<int, PlanTimes>}> by run id
	 */
	public function listPlanStopsByRuns(array $runIds): array
	{
		$byRun = [];
		foreach (array_chunk($runIds, self::PLAN_READ_BATCH) as $batch)
		{
			$rows = StopTable::query()
				->setSelect([...self::SELECT, 'PLAN_ARRIVAL', 'PLAN_DEPARTURE', 'PLAN_SOURCE'])
				->whereIn('RUN_ID', $batch)
				->setOrder(['RUN_ID' => 'ASC', 'ID' => 'ASC'])
				->fetchAll()
			;
			$issueTimes = $this->issueTimesOf($rows);
			foreach ($rows as $row)
			{
				$runId = (int)$row['RUN_ID'];
				$byRun[$runId] ??= ['stops' => [], 'planTimes' => []];
				$byRun[$runId]['stops'][] = $this->present($row, $issueTimes[(int)$row['ISSUE_ID']] ?? null);
				if ($row['PLAN_DEPARTURE'] !== null)
				{
					$byRun[$runId]['planTimes'][(int)$row['ID']] = $this->presentPlanTimes($row);
				}
			}
		}

		return $byRun;
	}

	/**
	 * @param list<int> $excludedStopIds stops whose visit was found deleted, absent or on a different date
	 */
	public function hasUnissuedStops(int $runId, array $excludedStopIds): bool
	{
		$query = $this->unissuedStopsQuery($runId);
		if ($excludedStopIds !== [])
		{
			$query->whereNotIn('ID', $excludedStopIds);
		}

		return is_array($query->fetch());
	}

	public function hasUnissuedLegacyStops(int $runId): bool
	{
		return is_array($this->unissuedStopsQuery($runId)->whereNull('VISIT_ID')->fetch());
	}

	private function unissuedStopsQuery(int $runId): Query
	{
		return StopTable::query()
			->setSelect(['ID'])
			->where('RUN_ID', $runId)
			->whereNull('ISSUE_ID')
			->setLimit(1)
		;
	}

	public function countByRun(int $runId): int
	{
		$row = StopTable::query()
			->registerRuntimeField(new ExpressionField('STOP_COUNT', 'COUNT(%s)', 'ID'))
			->setSelect(['STOP_COUNT'])
			->where('RUN_ID', $runId)
			->fetch()
		;

		return is_array($row) ? (int)$row['STOP_COUNT'] : 0;
	}

	/**
	 * A digest of the stops of the runs as a distribution sees them: it changes when a stop is added or removed,
	 * given another driver, pinned, placed, issued, moved in time or to another address.
	 */
	public function fingerprint(int $runId): string
	{
		$rows = StopTable::query()
			->setSelect(self::FINGERPRINT_SELECT)
			->where('RUN_ID', $runId)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		return md5(serialize($rows));
	}

	/**
	 * The stops of a driver in a run as an order of them depends on: their order and its source, their issue, windows,
	 * places and time at the stop. It changes when the driver gets or loses a stop.
	 */
	public function driverFingerprint(int $runId, int $driverId): string
	{
		return $this->driverFingerprints($runId, [$driverId])[$driverId];
	}

	public function hasOptimizationCandidates(int $runId, int $driverId): bool
	{
		$rows = StopTable::query()
			->setSelect(['ID'])
			->where('RUN_ID', $runId)
			->where('DRIVER_ID', $driverId)
			->whereNull('ISSUE_ID')
			->whereNotNull('LATITUDE')
			->whereNotNull('LONGITUDE')
			->setLimit(2)
			->fetchAll()
		;

		return count($rows) === 2;
	}

	/**
	 * @param list<int> $driverIds
	 * @return array<int, string>
	 */
	public function optimizationCandidateFingerprints(int $runId, array $driverIds): array
	{
		if ($driverIds === [])
		{
			return [];
		}

		$rows = StopTable::query()
			->registerRuntimeField(new ExpressionField('STOP_COUNT', 'COUNT(*)'))
			->setSelect(['DRIVER_ID', 'STOP_COUNT'])
			->setGroup(['DRIVER_ID'])
			->where('RUN_ID', $runId)
			->whereIn('DRIVER_ID', $driverIds)
			->whereNull('ISSUE_ID')
			->whereNotNull('LATITUDE')
			->whereNotNull('LONGITUDE')
			->fetchAll()
		;
		$eligible = [];
		foreach ($rows as $row)
		{
			if ((int)$row['STOP_COUNT'] >= 2)
			{
				$eligible[] = (int)$row['DRIVER_ID'];
			}
		}

		return $this->driverFingerprints($runId, $eligible);
	}

	/**
	 * @param list<int> $driverIds
	 * @return array<int, string> fingerprints compatible with earlier saved optimizations
	 */
	public function driverFingerprints(int $runId, array $driverIds): array
	{
		if ($driverIds === [])
		{
			return [];
		}
		$rowsByDriver = array_fill_keys($driverIds, []);
		$rows = StopTable::query()
			->setSelect(self::FINGERPRINT_SELECT)
			->where('RUN_ID', $runId)
			->whereIn('DRIVER_ID', $driverIds)
			->setOrder(['ID' => 'ASC'])
			->exec()
		;
		while ($row = $rows->fetch())
		{
			$rowsByDriver[(int)$row['DRIVER_ID']][] = $row;
		}

		return array_map(static fn (array $driverRows): string => md5(serialize($driverRows)), $rowsByDriver);
	}

	/**
	 * The places of the stops of a driver in a run as stored: undoing an order puts them back exactly.
	 *
	 * @return list<array{id: int, sort: ?int, sortSource: ?string}>
	 */
	public function sortPlacesOf(int $runId, int $driverId): array
	{
		$rows = StopTable::query()
			->setSelect(['ID', 'SORT', 'SORT_SOURCE'])
			->where('RUN_ID', $runId)
			->where('DRIVER_ID', $driverId)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		return array_values(array_map(
			static fn (array $row): array => [
				'id' => (int)$row['ID'],
				'sort' => $row['SORT'] === null ? null : (int)$row['SORT'],
				'sortSource' => $row['SORT_SOURCE'] === null ? null : (string)$row['SORT_SOURCE'],
			],
			$rows,
		));
	}

	/**
	 * The stops of the runs with only the fields the summary of a date counts on: the list of the dates may take many
	 * runs, so neither the place nor the client nor the comment of a stop is read.
	 *
	 * @param list<int> $runIds
	 * @return array<int, list<SummaryStop>> stops of every given run by identifier, by run
	 */
	public function listSummaryByRuns(array $runIds): array
	{
		$stopsByRun = array_fill_keys($runIds, []);
		if ($runIds === [])
		{
			return $stopsByRun;
		}

		$rows = StopTable::query()
			->setSelect(['ID', 'RUN_ID', 'VISIT_ID', 'DRIVER_ID', 'ISSUE_ID', 'DELIVERY_STATUS'])
			->whereIn('RUN_ID', $runIds)
			->setOrder(['ID' => 'ASC'])
			->exec()
		;
		while ($row = $rows->fetch())
		{
			$runId = (int)$row['RUN_ID'];
			$visitId = $row['VISIT_ID'];
			$stopsByRun[$runId][] = [
				'id' => (int)$row['ID'],
				'runId' => $runId,
				'visitId' => $visitId === null ? null : (int)$visitId,
				'driverId' => $row['DRIVER_ID'] === null ? null : (int)$row['DRIVER_ID'],
				'issueId' => $row['ISSUE_ID'] === null ? null : (int)$row['ISSUE_ID'],
				'deliveryStatus' => $row['DELIVERY_STATUS'] === null ? null : (string)$row['DELIVERY_STATUS'],
			];
		}

		return $stopsByRun;
	}

	/**
	 * @param list<int> $runIds
	 * @return array<int, list<SheetStop>>
	 */
	public function listSheetByRuns(array $runIds): array
	{
		$stopsByRun = array_fill_keys($runIds, []);
		if ($runIds === [])
		{
			return $stopsByRun;
		}

		$rows = StopTable::query()
			->setSelect([
				'ID',
				'RUN_ID',
				'VISIT_ID',
				'DRIVER_ID',
				'ISSUE_ID',
				'ISSUED_NUMBER',
				'SORT',
				'SORT_SOURCE',
				'WINDOW_FROM',
				'WINDOW_TO',
				'LATITUDE',
				'LONGITUDE',
			])
			->whereIn('RUN_ID', $runIds)
			->setOrder(['ID' => 'ASC'])
			->exec()
		;
		while ($row = $rows->fetch())
		{
			$runId = (int)$row['RUN_ID'];
			$stopsByRun[$runId][] = [
				'id' => (int)$row['ID'],
				'runId' => $runId,
				'visitId' => $row['VISIT_ID'] === null ? null : (int)$row['VISIT_ID'],
				'driverId' => $row['DRIVER_ID'] === null ? null : (int)$row['DRIVER_ID'],
				'issueId' => $row['ISSUE_ID'] === null ? null : (int)$row['ISSUE_ID'],
				'issuedNumber' => $row['ISSUED_NUMBER'] === null ? null : (int)$row['ISSUED_NUMBER'],
				'sort' => $row['SORT'] === null ? null : (int)$row['SORT'],
				'sortSource' => $this->sortSourceOf($row),
				'windowFrom' => $row['WINDOW_FROM'] === null ? null : (int)$row['WINDOW_FROM'],
				'windowTo' => $row['WINDOW_TO'] === null ? null : (int)$row['WINDOW_TO'],
				'latitude' => $row['LATITUDE'] === null ? null : (float)$row['LATITUDE'],
				'longitude' => $row['LONGITUDE'] === null ? null : (float)$row['LONGITUDE'],
			];
		}

		return $stopsByRun;
	}

	/**
	 * @return list<StoredStop>
	 */
	public function listByDate(Date $date): array
	{
		return $this->presentAll(
			StopTable::query()
				->registerRuntimeField(
					new Reference('RUN', RunTable::class, Join::on('this.RUN_ID', 'ref.ID')),
				)
				->setSelect(self::SELECT)
				->where('DELIVERY_DATE', $date)
				->where('RUN.AUTHOR_ID', RunRepository::SHARED_AUTHOR_ID)
				->setOrder(['ID' => 'ASC'])
				->fetchAll()
		);
	}

	/** @return list<StoredStop> */
	public function listIssuedForDriverOn(
		int $driverId,
		Date $date,
		bool $sharedOnly = false,
		?int $runId = null,
	): array
	{
		return $this->listIssuedForDrivers([$driverId], $date, $sharedOnly, $runId);
	}

	/**
	 * @param list<int> $driverIds
	 * @return list<StoredStop>
	 */
	public function listIssuedForDriversOn(array $driverIds, Date $date): array
	{
		return $this->listIssuedForDrivers($driverIds, $date, false, null);
	}

	/**
	 * @param list<int> $driverIds
	 * @return list<StoredStop>
	 */
	private function listIssuedForDrivers(
		array $driverIds,
		Date $date,
		bool $sharedOnly,
		?int $runId,
	): array
	{
		if ($driverIds === [])
		{
			return [];
		}

		$query = StopTable::query()
			->setSelect(self::SELECT)
			->where('DELIVERY_DATE', $date)
			->whereNotNull('ISSUE_ID')
			->whereNotNull('VISIT_ID')
		;
		if (count($driverIds) === 1)
		{
			$query->where('DRIVER_ID', $driverIds[0]);
		}
		else
		{
			$query->whereIn('DRIVER_ID', $driverIds);
		}
		if ($runId !== null)
		{
			$query->where('RUN_ID', $runId);
		}
		if ($sharedOnly)
		{
			$query
				->registerRuntimeField(
					new Reference('RUN', RunTable::class, Join::on('this.RUN_ID', 'ref.ID')),
				)
				->where('RUN.AUTHOR_ID', RunRepository::SHARED_AUTHOR_ID)
				->setOrder(['ID' => 'ASC'])
			;
		}

		return $this->presentAll($query->fetchAll());
	}

	/**
	 * @param int[] $ids
	 * @return array<int, StoredStop>
	 */
	public function listByActivityIds(array $ids): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		if ($ids === [])
		{
			return [];
		}

		$rows = StopTable::query()
			->setSelect(self::SELECT)
			->whereIn('VISIT_ID', $ids)
			->fetchAll()
		;

		$stops = [];
		foreach ($this->presentAll($rows) as $stop)
		{
			$stops[(int)$stop['visitId']] = $stop;
		}

		return $stops;
	}

	/** @return StoredStop|null */
	public function getByVisit(int $visitId): ?array
	{
		$row = StopTable::query()->setSelect(self::SELECT)->where('VISIT_ID', $visitId)->fetch();

		return is_array($row) ? $this->presentAll([$row])[0] : null;
	}

	/** @return StoredStop|null Current row in the caller's transaction, after the run lock. */
	public function getByVisitForUpdate(int $visitId): ?array
	{
		$query = StopTable::query()->setSelect(self::SELECT)->where('VISIT_ID', $visitId);
		return $this->readForUpdate($query);
	}

	/** @return StoredStop|null Current row in the caller's transaction. */
	public function getForUpdate(int $id, int $runId): ?array
	{
		$query = StopTable::query()->setSelect(self::SELECT)->where('ID', $id)->where('RUN_ID', $runId);

		return $this->readForUpdate($query);
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, StoredStop>
	 */
	public function listForUpdate(int $runId, array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		$query = StopTable::query()
			->setSelect(self::SELECT)
			->where('RUN_ID', $runId)
			->whereIn('ID', $ids)
			->setOrder(['ID' => 'ASC'])
		;
		$rows = $this->connection()->query($query->getQuery() . ' FOR UPDATE')->fetchAll();

		return array_column($this->presentAll($rows), null, 'id');
	}


	/** @return StoredStop|null */
	private function readForUpdate(Query $query): ?array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$row = $this->connection()->query($query->getQuery() . ' FOR UPDATE')->fetch();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		return is_array($row) ? $this->presentAll([$row])[0] : null;
	}

	/**
	 * @param NewStop $stop
	 * @return int identifier of the stop
	 * @throws PersistenceException
	 */
	public function add(array $stop): int
	{
		$result = StopTable::add([
			'RUN_ID' => $stop['runId'],
			'DELIVERY_DATE' => $stop['deliveryDate'],
			'DEAL_ID' => $stop['dealId'],
			'CLIENT_TYPE' => $stop['clientType'],
			'CLIENT_ID' => $stop['clientId'],
			'ADDRESS' => $stop['address'],
			'LATITUDE' => $stop['latitude'] ?? null,
			'LONGITUDE' => $stop['longitude'] ?? null,
			'WINDOW_FROM' => $stop['windowFrom'] ?? null,
			'WINDOW_TO' => $stop['windowTo'] ?? null,
			'DRIVER_ID' => $stop['driverId'] ?? null,
			'REASON_CODE' => $stop['reasonCode'] ?? null,
			'REASON_ZONE_ID' => $stop['reasonZoneId'] ?? null,
		]);
		$this->check($result, 'add a stop of the deal ' . $stop['dealId'] . ' to the runs ' . $stop['runId']);

		return (int)$result->getId();
	}

	/**
	 * @param DeliveryActivity $activity
	 * @throws PersistenceException
	 * @throws SqlQueryException
	 */
	public function addFromActivity(int $runId, array $activity, ?string $reasonCode): int
	{
		$result = StopTable::add(
			$this->snapshotFields($activity) + [
				'RUN_ID' => $runId,
				'DELIVERY_DATE' => $activity['date'],
				'REASON_CODE' => $reasonCode,
				'VISIT_ID' => $activity['activityId'],
			]
		);
		$this->check(
			$result,
			'add a stop of the delivery activity ' . $activity['activityId'] . ' to the runs ' . $runId,
		);

		return (int)$result->getId();
	}

	/**
	 * @param DeliveryActivity $activity
	 */
	public function refreshSnapshot(int $stopId, array $activity, ?int $runId = null): void
	{
		$this->refreshSnapshotWhere(
			$activity,
			'ID = ' . $stopId . ' AND ISSUE_ID IS NULL' . ($runId === null ? '' : ' AND RUN_ID = ' . $runId),
		);
	}

	/**
	 * @param DeliveryActivity $activity
	 */
	public function refreshUnassignedSnapshot(int $stopId, int $runId, array $activity): bool
	{
		return $this->refreshSnapshotWhere(
			$activity,
			'ID = ' . $stopId . ' AND RUN_ID = ' . $runId
			. ' AND ISSUE_ID IS NULL AND DRIVER_ID IS NULL AND IS_PINNED = 0',
		) > 0;
	}

	public function moveToRun(int $stopId, int $fromRunId, int $toRunId, Date $date): bool
	{
		return $this->moveWith([], $stopId, $fromRunId, $toRunId, $date);
	}

	/**
	 * @param DeliveryActivity $activity
	 */
	public function moveActivityStop(
		int $stopId,
		int $fromRunId,
		int $toRunId,
		array $activity,
		?int $expectedDriverId = null,
	): bool
	{
		$reason = $this->hasCoordinates($activity) ? [] : $this->addressNotFoundReason();

		return $this->moveWith(
			$this->snapshotFields($activity) + $reason,
			$stopId,
			$fromRunId,
			$toRunId,
			$activity['date'],
			$expectedDriverId,
		);
	}

	/**
	 * @param int|null $setBy the user who gives the stop the driver; a stop left without a driver has nobody
	 */
	public function changeDriverIf(
		int $stopId,
		int $runId,
		?int $expectedDriverId,
		?int $driverId,
		?string $reasonCode,
		bool $isPinned = false,
		?int $setBy = null,
	): bool
	{
		$expectedDriver = $expectedDriverId === null ? 'DRIVER_ID IS NULL' : 'DRIVER_ID = ' . $expectedDriverId;

		return $this->updateWhere(
			[
				'DRIVER_ID' => $driverId,
				'DRIVER_SET_BY' => $driverId === null ? null : $setBy,
				'REASON_CODE' => $reasonCode,
				'REASON_ZONE_ID' => null,
				'REASON_VALUE' => null,
				'SORT' => null,
				'SORT_SOURCE' => null,
				'IS_PINNED' => $isPinned ? 1 : 0,
			],
			'ID = ' . $stopId . ' AND RUN_ID = ' . $runId . ' AND ' . $expectedDriver . ' AND ISSUE_ID IS NULL',
		) > 0;
	}

	/**
	 * Pins the stop or unpins it while it is not issued and stays with the driver; the driver and the place stay.
	 *
	 * @param string|false|null $reasonCode the reason of the choice of the driver; false keeps the stored one
	 */
	public function pinIf(int $stopId, int $runId, int $driverId, bool $isPinned, string|false|null $reasonCode): bool
	{
		$fields = ['IS_PINNED' => $isPinned ? 1 : 0];
		if ($reasonCode !== false)
		{
			$fields['REASON_CODE'] = $reasonCode;
			$fields['REASON_ZONE_ID'] = null;
			$fields['REASON_VALUE'] = null;
		}

		return $this->updateWhere(
			$fields,
			'ID = ' . $stopId . ' AND RUN_ID = ' . $runId . ' AND DRIVER_ID = ' . $driverId . ' AND ISSUE_ID IS NULL',
		) > 0;
	}

	/**
	 * @param StopExpected $expected
	 * @param StopChanges $values
	 */
	public function updateFieldsIf(
		int $stopId,
		int $runId,
		array $expected,
		array $values,
		string|false|null $reasonCode,
	): bool
	{
		$where = 'ID = ' . $stopId . ' AND RUN_ID = ' . $runId . ' AND ISSUE_ID IS NULL';
		foreach ($this->expectedConditions($expected) as $condition)
		{
			$where .= ' AND ' . $condition;
		}

		$fields = $this->changedFields($values);
		if ($reasonCode !== false)
		{
			$fields['REASON_CODE'] = $reasonCode;
			$fields['REASON_ZONE_ID'] = null;
			$fields['REASON_VALUE'] = null;
		}

		if ($fields !== [] && $this->updateWhere($fields, $where) > 0)
		{
			return true;
		}

		return $this->existsWhere($where);
	}

	/**
	 * Places the given stops in order after the offset.
	 *
	 * @param list<int> $stopIds
	 * @param string $source {@see self::SORT_SOURCE_MANUAL} or {@see self::SORT_SOURCE_ROUTE}
	 */
	public function setOrder(
		int $runId,
		int $driverId,
		array $stopIds,
		string $source = self::SORT_SOURCE_MANUAL,
		int $offset = 0,
	): void
	{
		$stopIds = array_values(array_unique(array_map('intval', $stopIds)));
		if ($stopIds === [])
		{
			return;
		}

		$positions = '';
		foreach ($stopIds as $index => $stopId)
		{
			$positions .= ' WHEN ' . $stopId . ' THEN ' . ($offset + $index + 1);
		}

		$this->updateWhere(
			['SORT' => new SqlExpression('CASE ID' . $positions . ' END'), 'SORT_SOURCE' => $source],
			'ID IN (' . implode(', ', $stopIds) . ') AND RUN_ID = ' . $runId . ' AND DRIVER_ID = ' . $driverId,
		);
	}

	/**
	 * Puts the stops of the driver back at the places {@see self::sortPlacesOf()} read; a stop the driver no longer
	 * has stays as it is.
	 *
	 * @param list<array{id: int, sort: ?int, sortSource: ?string}> $places
	 */
	public function restoreSortPlaces(int $runId, int $driverId, array $places): void
	{
		$unsorted = array_values(array_filter($places, static fn (array $place): bool => $place['sort'] === null));
		$sorted = array_values(array_filter($places, static fn (array $place): bool => $place['sort'] !== null));

		// PostgreSQL types a CASE of NULLs only as text, which an integer column does not take
		if ($unsorted !== [])
		{
			$this->updateWhere(
				['SORT' => null, 'SORT_SOURCE' => $this->sortSourcesOf($unsorted)],
				$this->placesWhere($runId, $driverId, $unsorted),
			);
		}

		if ($sorted !== [])
		{
			$sorts = '';
			foreach ($sorted as $place)
			{
				$sorts .= ' WHEN ' . (int)$place['id'] . ' THEN ' . (int)$place['sort'];
			}

			$this->updateWhere(
				[
					'SORT' => new SqlExpression('CASE ID' . $sorts . ' END'),
					'SORT_SOURCE' => $this->sortSourcesOf($sorted),
				],
				$this->placesWhere($runId, $driverId, $sorted),
			);
		}
	}

	/**
	 * Places the stops of the driver that are not issued at 1…k by route in the given order of the visits; the other
	 * stops of the driver that are not issued lose their places and follow the route by the rule of the list.
	 *
	 * @param list<int> $stopIds the stops that are not issued in the order of the visits; empty takes every place
	 */
	public function setRouteOrder(int $runId, int $driverId, array $stopIds, int $offset = 0): void
	{
		$stopIds = array_values(array_unique(array_map('intval', $stopIds)));
		$where = 'RUN_ID = ' . $runId . ' AND DRIVER_ID = ' . $driverId . ' AND ISSUE_ID IS NULL';
		$afterOffset = $offset > 0 ? 'SORT > ' . $offset : 'SORT IS NOT NULL';
		if ($stopIds === [])
		{
			$this->updateWhere(['SORT' => null, 'SORT_SOURCE' => null], $where . ' AND ' . $afterOffset);

			return;
		}

		$positions = '';
		foreach ($stopIds as $index => $stopId)
		{
			$positions .= ' WHEN ' . $stopId . ' THEN ' . ($offset + $index + 1);
		}
		$listed = 'ID IN (' . implode(', ', $stopIds) . ')';

		$this->updateWhere(
			[
				'SORT' => new SqlExpression('CASE ID' . $positions . ' END'),
				'SORT_SOURCE' => new SqlExpression('CASE WHEN ' . $listed . ' THEN ?s END', self::SORT_SOURCE_ROUTE),
			],
			$where . ' AND (' . $listed . ' OR ' . $afterOffset . ')',
		);
	}

	/**
	 * Takes the stops of the drivers that are not issued from the order by route back to the rule of the list;
	 * a manual order stays.
	 *
	 * @param list<int> $driverIds
	 */
	public function clearRouteOrder(int $runId, array $driverIds): void
	{
		$driverIds = array_values(array_unique(array_map('intval', $driverIds)));
		if ($driverIds === [])
		{
			return;
		}

		$route = $this->connection()->getSqlHelper()->convertToDbString(self::SORT_SOURCE_ROUTE);
		$this->updateWhere(
			['SORT' => null, 'SORT_SOURCE' => null],
			'RUN_ID = ' . $runId . ' AND DRIVER_ID IN (' . implode(', ', $driverIds) . ')'
			. ' AND ISSUE_ID IS NULL AND SORT_SOURCE = ' . $route,
		);
	}

	/**
	 * @param list<int> $stopIds
	 * @return int number of the stops taken from the driver
	 */
	public function unassign(int $runId, int $driverId, array $stopIds): int
	{
		$stopIds = array_values(array_unique(array_map('intval', $stopIds)));
		if ($stopIds === [])
		{
			return 0;
		}

		return $this->updateWhere(
			[
				'DRIVER_ID' => null,
				'DRIVER_SET_BY' => null,
				'SORT' => null,
				'SORT_SOURCE' => null,
				'IS_PINNED' => 0,
				'REASON_ZONE_ID' => null,
				'REASON_VALUE' => null,
				'REASON_CODE' => new SqlExpression(
					'CASE WHEN ?# = ?s THEN ?# ELSE NULL END',
					'REASON_CODE',
					DriverAssigner::REASON_ADDRESS_NOT_FOUND,
					'REASON_CODE',
				),
			],
			'ID IN (' . implode(', ', $stopIds) . ') AND RUN_ID = ' . $runId . ' AND DRIVER_ID = ' . $driverId
			. ' AND ISSUE_ID IS NULL',
		);
	}

	/**
	 * Takes issued stops that are not marked off the sheet back to the plan: a stop that has an issue and no mark of
	 * the delivery loses the issue, the number and the mark of the sheet, the planned times, the driver and its place.
	 * A stop marked as delivered or not delivered is not touched.
	 *
	 * @param list<int> $stopIds
	 * @return int number of the stops returned to the plan
	 */
	public function returnIssued(int $runId, array $stopIds): int
	{
		$stopIds = array_values(array_unique(array_map('intval', $stopIds)));
		if ($stopIds === [])
		{
			return 0;
		}

		return $this->updateWhere(
			[
				'ISSUE_ID' => null,
				'ISSUED_NUMBER' => null,
				'SHEET_MARK' => null,
				'PLAN_ARRIVAL' => null,
				'PLAN_DEPARTURE' => null,
				'PLAN_SOURCE' => null,
				'DRIVER_ID' => null,
				'DRIVER_SET_BY' => null,
				'SORT' => null,
				'SORT_SOURCE' => null,
				'IS_PINNED' => 0,
				'REASON_ZONE_ID' => null,
				'REASON_VALUE' => null,
				'REASON_CODE' => new SqlExpression(
					'CASE WHEN ?# = ?s THEN ?# ELSE NULL END',
					'REASON_CODE',
					DriverAssigner::REASON_ADDRESS_NOT_FOUND,
					'REASON_CODE',
				),
			],
			'RUN_ID = ' . $runId . ' AND ID IN (' . implode(', ', $stopIds) . ')'
			. ' AND ISSUE_ID IS NOT NULL AND DELIVERY_STATUS IS NULL',
		);
	}

	/**
	 * Gives the stops of the runs that are neither issued nor pinned the drivers and the reasons a distribution chose,
	 * by one query for every set of equal values. A stop that goes to another driver loses its place in the group
	 * of the driver it had, with the source of the place; a stop that stays with its driver keeps both.
	 *
	 * @param array<int, Placement> $placements by identifier of the stop
	 * @param int|null $setBy the user who distributes; a stop left without a driver has nobody who set it
	 * @return int number of the stops written
	 */
	public function applyPlacements(int $runId, array $placements, ?int $setBy = null): int
	{
		$groups = [];
		foreach ($placements as $stopId => $placement)
		{
			$values = [
				$placement['driverId'],
				$placement['reasonCode'],
				$placement['reasonZoneId'],
				$placement['reasonValue'],
			];
			$key = Json::encode($values);
			$groups[$key]['values'] = $values;
			$groups[$key]['stopIds'][] = (int)$stopId;
		}

		$written = 0;
		foreach ($groups as ['values' => [$driverId, $reasonCode, $reasonZoneId, $reasonValue], 'stopIds' => $stopIds])
		{
			$written += $this->updateWhere(
				[
					// MySQL assigns from left to right: the place goes first, while the stop has its former driver.
					'SORT' => $this->keptForDriver($driverId, 'SORT'),
					'SORT_SOURCE' => $this->keptForDriver($driverId, 'SORT_SOURCE'),
					'DRIVER_ID' => $driverId,
					'DRIVER_SET_BY' => $driverId === null ? null : $setBy,
					'REASON_CODE' => $reasonCode,
					'REASON_ZONE_ID' => $reasonZoneId,
					'REASON_VALUE' => $reasonValue,
				],
				'ID IN (' . implode(', ', $stopIds) . ') AND RUN_ID = ' . $runId
				. ' AND ISSUE_ID IS NULL AND IS_PINNED = 0',
			);
		}

		return $written;
	}

	/**
	 * @throws PersistenceException
	 */
	public function delete(int $id): void
	{
		$this->check(StopTable::delete($id), 'delete the stop ' . $id);
	}

	/**
	 * Deletes the stop while it is an unissued one of these runs: a sync moves a stop to other runs under the lock
	 * of those runs alone, so the lock of these runs does not keep it here.
	 *
	 * @return bool false when the stop is gone, issued or in other runs
	 */
	public function deleteIf(int $id, int $runId): bool
	{
		$connection = $this->connection();
		$connection->queryExecute(
			'DELETE FROM ' . StopTable::getTableName()
			. ' WHERE ID = ' . $id . ' AND RUN_ID = ' . $runId . ' AND ISSUE_ID IS NULL',
		);

		return $connection->getAffectedRowsCount() > 0;
	}

	/**
	 * @param int[] $dealIds
	 * @return list<int> those of the deals that stand in the runs of any author on the date or later
	 */
	public function dealIdsInRunsFrom(Date $from, array $dealIds): array
	{
		$dealIds = array_values(array_unique(array_map('intval', $dealIds)));
		if ($dealIds === [])
		{
			return [];
		}

		$rows = StopTable::query()
			->setSelect(['DEAL_ID'])
			->setDistinct()
			->where('DELIVERY_DATE', '>=', $from)
			->whereIn('DEAL_ID', $dealIds)
			->fetchAll()
		;

		return array_values(array_map(static fn (array $row): int => (int)$row['DEAL_ID'], $rows));
	}

	/**
	 * @return list<int> the drivers given stops in the runs of any author on the date or later
	 */
	public function driverIdsFrom(Date $from): array
	{
		$rows = StopTable::query()
			->setSelect(['DRIVER_ID'])
			->setDistinct()
			->where('DELIVERY_DATE', '>=', $from)
			->whereNotNull('DRIVER_ID')
			->fetchAll()
		;

		return array_values(array_map(static fn (array $row): int => (int)$row['DRIVER_ID'], $rows));
	}

	/**
	 * @param list<int> $driverIds
	 * @return int the dates from the given one on that hold a stop of the drivers not issued yet
	 */
	public function countDatesWithUnissued(array $driverIds, Date $from): int
	{
		$driverIds = array_values(array_unique(array_map('intval', $driverIds)));
		if ($driverIds === [])
		{
			return 0;
		}

		$dates = [];
		foreach (array_chunk($driverIds, 500) as $chunk)
		{
			$rows = StopTable::query()
				->setSelect(['DELIVERY_DATE'])
				->setDistinct()
				->where('DELIVERY_DATE', '>=', $from)
				->whereIn('DRIVER_ID', $chunk)
				->whereNull('ISSUE_ID')
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$dates[$row['DELIVERY_DATE']->format('Y-m-d')] = true;
			}
		}

		return count($dates);
	}

	/**
	 * @return array<int, int> driver id => number of stops given to the driver in the runs of every author on the date
	 */
	public function countByDriverOn(Date $date): array
	{
		$rows = StopTable::query()
			->registerRuntimeField(new ExpressionField('STOP_COUNT', 'COUNT(%s)', 'ID'))
			->setSelect(['DRIVER_ID', 'STOP_COUNT'])
			->where('DELIVERY_DATE', $date)
			->whereNotNull('DRIVER_ID')
			->fetchAll()
		;

		$counts = [];
		foreach ($rows as $row)
		{
			$counts[(int)$row['DRIVER_ID']] = (int)$row['STOP_COUNT'];
		}

		return $counts;
	}

	/**
	 * The stops the zone gave a driver to that its deletion concerns: the stops of the shared runs on the date or later
	 * that are neither issued nor pinned. The dates ahead may hold many stops, so only what {@see ZoneRemovalRule}
	 * reads and the visit of the stop, checked for a cancel, are read: neither the place nor the client nor the
	 * comment of a stop.
	 *
	 * @return list<AwaitingStop> by date, then by identifier
	 */
	public function listAwaitingOfZoneFrom(int $zoneId, Date $from): array
	{
		$rows = $this->awaitingOfZoneQuery($zoneId)
			->setSelect(['ID', 'VISIT_ID', 'DRIVER_ID', 'LATITUDE', 'LONGITUDE'])
			->where('DELIVERY_DATE', '>=', $from)
			->setOrder(['DELIVERY_DATE' => 'ASC', 'ID' => 'ASC'])
			->exec()
		;

		$stops = [];
		while ($row = $rows->fetch())
		{
			$stops[] = [
				'id' => (int)$row['ID'],
				'visitId' => $row['VISIT_ID'] === null ? null : (int)$row['VISIT_ID'],
				'driverId' => $row['DRIVER_ID'] === null ? null : (int)$row['DRIVER_ID'],
				'latitude' => $row['LATITUDE'] === null ? null : (float)$row['LATITUDE'],
				'longitude' => $row['LONGITUDE'] === null ? null : (float)$row['LONGITUDE'],
			];
		}

		return $stops;
	}

	/**
	 * The runs that hold the stops of {@see self::listAwaitingOfZoneFrom()}, without the stops: the deletion of a zone
	 * reads the stops of a date under the lock of its runs.
	 *
	 * @return list<int> each run once, by its date from the earliest one
	 */
	public function listAwaitingRunIdsOfZoneFrom(int $zoneId, Date $from): array
	{
		$rows = $this->awaitingOfZoneQuery($zoneId)
			->setSelect(['RUN_ID', 'DELIVERY_DATE'])
			->where('DELIVERY_DATE', '>=', $from)
			->setGroup(['RUN_ID', 'DELIVERY_DATE'])
			->setOrder(['DELIVERY_DATE' => 'ASC', 'RUN_ID' => 'ASC'])
			->fetchAll()
		;

		return array_values(array_unique(array_map(static fn (array $row): int => (int)$row['RUN_ID'], $rows)));
	}

	/**
	 * The stops of {@see self::listAwaitingOfZoneFrom()} in one set of runs.
	 *
	 * @return list<StoredStop> by identifier
	 */
	public function listAwaitingOfZoneInRun(int $zoneId, int $runId): array
	{
		return $this->presentAll(
			$this->awaitingOfZoneQuery($zoneId)
				->setSelect(self::SELECT)
				->where('RUN_ID', $runId)
				->setOrder(['ID' => 'ASC'])
				->fetchAll()
		);
	}

	/**
	 * Takes the driver and the place from the stops of the deleted zone that are neither issued nor pinned.
	 *
	 * @param list<int> $stopIds
	 * @return int number of the stops left without a driver
	 */
	public function unassignForZone(int $runId, array $stopIds): int
	{
		$stopIds = array_values(array_unique(array_map('intval', $stopIds)));
		if ($stopIds === [])
		{
			return 0;
		}

		return $this->updateWhere(
			[
				'DRIVER_ID' => null,
				'DRIVER_SET_BY' => null,
				'SORT' => null,
				'SORT_SOURCE' => null,
				'REASON_CODE' => ZoneRemovalRule::REASON_ZONE_DELETED,
				'REASON_ZONE_ID' => null,
				'REASON_VALUE' => null,
			],
			'ID IN (' . implode(', ', $stopIds) . ') AND RUN_ID = ' . $runId
			. ' AND ISSUE_ID IS NULL AND IS_PINNED = 0',
		);
	}

	/**
	 * Moves the reason of the choice of the driver of the stops that are neither issued nor pinned to other zones;
	 * the drivers stay.
	 *
	 * @param array<int, int> $zoneByStop stop id => zone id
	 * @return int number of the stops given another zone
	 */
	public function rezone(int $runId, array $zoneByStop): int
	{
		if ($zoneByStop === [])
		{
			return 0;
		}

		$zones = '';
		foreach ($zoneByStop as $stopId => $zoneId)
		{
			$zones .= ' WHEN ' . (int)$stopId . ' THEN ' . (int)$zoneId;
		}

		return $this->updateWhere(
			['REASON_ZONE_ID' => new SqlExpression('CASE ID' . $zones . ' END')],
			'ID IN (' . implode(', ', array_map('intval', array_keys($zoneByStop))) . ') AND RUN_ID = ' . $runId
			. ' AND ISSUE_ID IS NULL AND IS_PINNED = 0',
		);
	}

	/**
	 * @param int[] $stopIds
	 */
	public function markIssued(array $stopIds, int $issueId, int $runId): int
	{
		$stopIds = array_values(array_unique(array_map('intval', $stopIds)));
		if ($stopIds === [])
		{
			return 0;
		}

		return $this->updateWhere(
			['ISSUE_ID' => $issueId],
			'ID IN (' . implode(', ', $stopIds) . ') AND RUN_ID = ' . $runId . ' AND ISSUE_ID IS NULL',
		);
	}

	/**
	 * @param int[] $stopIds
	 */
	public function setDeliveryStatus(array $stopIds, int $runId, ?string $status): void
	{
		$stopIds = array_values(array_unique(array_map('intval', $stopIds)));
		if ($stopIds === [])
		{
			return;
		}

		$this->updateWhere(
			['DELIVERY_STATUS' => $status],
			'ID IN (' . implode(', ', $stopIds) . ') AND RUN_ID = ' . $runId . ' AND ISSUE_ID IS NOT NULL',
		);
	}

	/**
	 * @param array<int, array{number: int, mark: string|null}> $sheet
	 */
	public function setSheetNumbers(int $runId, array $sheet): void
	{
		if ($sheet === [])
		{
			return;
		}

		$helper = $this->connection()->getSqlHelper();
		$numbers = '';
		$marks = '';
		foreach ($sheet as $stopId => $line)
		{
			$stopId = (int)$stopId;
			$numbers .= ' WHEN ' . $stopId . ' THEN ' . (int)$line['number'];
			$marks .= ' WHEN ' . $stopId . ' THEN '
				. ($line['mark'] === null ? 'NULL' : $helper->convertToDbString($line['mark']))
			;
		}

		$this->updateWhere(
			[
				'ISSUED_NUMBER' => new SqlExpression('CASE ID' . $numbers . ' END'),
				'SHEET_MARK' => new SqlExpression('CASE ID' . $marks . ' END'),
			],
			'RUN_ID = ' . $runId . ' AND ID IN (' . implode(', ', array_map('intval', array_keys($sheet))) . ')'
			. ' AND ISSUE_ID IS NOT NULL',
		);
	}

	/**
	 * @param list<int> $driverIds the drivers whose stops lose their marks
	 */
	public function clearSheetMarks(int $runId, array $driverIds): void
	{
		if ($driverIds === [])
		{
			return;
		}

		$this->updateWhere(
			['SHEET_MARK' => null],
			'RUN_ID = ' . $runId
			. ' AND DRIVER_ID IN (' . implode(', ', array_map('intval', $driverIds)) . ')'
			. ' AND SHEET_MARK IS NOT NULL',
		);
	}

	/**
	 * Fixes the planned times of issued stops (PRD Д-11) with the way they were counted (Р33).
	 *
	 * @param array<int, array{arrival: int, departure: int}> $times seconds from the midnight of the date by stop id
	 * @param string $source {@see self::PLAN_SOURCE_ROADS} or {@see self::PLAN_SOURCE_STRAIGHT}
	 */
	public function setPlanTimes(array $times, string $source): void
	{
		if ($times === [])
		{
			return;
		}

		$arrivals = '';
		$departures = '';
		foreach ($times as $stopId => $time)
		{
			$arrivals .= ' WHEN ' . (int)$stopId . ' THEN ' . (int)$time['arrival'];
			$departures .= ' WHEN ' . (int)$stopId . ' THEN ' . (int)$time['departure'];
		}

		$this->updateWhere(
			[
				'PLAN_ARRIVAL' => new SqlExpression('CASE ID' . $arrivals . ' END'),
				'PLAN_DEPARTURE' => new SqlExpression('CASE ID' . $departures . ' END'),
				'PLAN_SOURCE' => $source,
			],
			'ID IN (' . implode(', ', array_map('intval', array_keys($times))) . ') AND ISSUE_ID IS NOT NULL',
		);
	}

	/**
	 * Drops the planned times of stops an issue does not fix: a stop without road time has none (PRD Д-8, Р40).
	 *
	 * @param list<int> $stopIds
	 */
	public function clearPlanTimes(array $stopIds): void
	{
		if ($stopIds === [])
		{
			return;
		}

		$this->updateWhere(
			['PLAN_ARRIVAL' => null, 'PLAN_DEPARTURE' => null, 'PLAN_SOURCE' => null],
			'ID IN (' . implode(', ', array_map('intval', $stopIds)) . ') AND PLAN_DEPARTURE IS NOT NULL',
		);
	}

	/**
	 * @return array<int, PlanTimes> the times fixed at the issue by stop id, of the stops that have them
	 */
	public function listPlanTimesByRun(int $runId): array
	{
		$rows = StopTable::query()
			->setSelect(['ID', 'PLAN_ARRIVAL', 'PLAN_DEPARTURE', 'PLAN_SOURCE'])
			->where('RUN_ID', $runId)
			->whereNotNull('PLAN_DEPARTURE')
			->fetchAll()
		;

		$times = [];
		foreach ($rows as $row)
		{
			$times[(int)$row['ID']] = $this->presentPlanTimes($row);
		}

		return $times;
	}

	/** @return PlanTimes */
	private function presentPlanTimes(array $row): array
	{
		return [
			'arrival' => $row['PLAN_ARRIVAL'] === null ? null : (int)$row['PLAN_ARRIVAL'],
			'departure' => (int)$row['PLAN_DEPARTURE'],
			'source' => $row['PLAN_SOURCE'] === null ? null : (string)$row['PLAN_SOURCE'],
		];
	}

	/**
	 * Sets the time at an unissued stop while it is the one the logist saw.
	 *
	 * @param int|null $expected the minutes the logist saw, null — the time of the portal
	 * @param int|null $minutes null — the time of the portal
	 * @return bool false when the stop is not in the runs, is issued or has another time
	 */
	public function setServiceMinutesIf(int $stopId, int $runId, ?int $expected, ?int $minutes): bool
	{
		$where = 'ID = ' . $stopId . ' AND RUN_ID = ' . $runId . ' AND ISSUE_ID IS NULL'
			. ' AND ' . $this->equalsInt('SERVICE_MINUTES', $expected)
		;

		if ($this->updateWhere(['SERVICE_MINUTES' => $minutes], $where) > 0)
		{
			return true;
		}

		return $this->existsWhere($where);
	}

	/**
	 * @param array<int, int> $numbers
	 */
	public function fillIssuedNumbers(int $runId, array $numbers): void
	{
		if ($numbers === [])
		{
			return;
		}

		$positions = '';
		foreach ($numbers as $stopId => $number)
		{
			$positions .= ' WHEN ' . (int)$stopId . ' THEN ' . (int)$number;
		}

		$this->updateWhere(
			['ISSUED_NUMBER' => new SqlExpression('CASE ID' . $positions . ' END')],
			'RUN_ID = ' . $runId . ' AND ID IN (' . implode(', ', array_map('intval', array_keys($numbers))) . ')'
			. ' AND ISSUE_ID IS NOT NULL AND ISSUED_NUMBER IS NULL',
		);
	}

	/**
	 * @throws PersistenceException
	 */
	public function setCrmMark(int $stopId, ?int $activityId, string $mark): void
	{
		$this->check(
			StopTable::update($stopId, ['ACTIVITY_ID' => $activityId, 'CRM_MARK' => $mark]),
			'set the CRM mark of the stop ' . $stopId,
		);
	}

	/**
	 * Claims the stop for its activity in CRM, so that it gets one activity at most: the stop is marked pending if it
	 * has no activity and is not claimed yet. The claim stays until {@see self::setCrmMark()}; a claim an issue that
	 * broke left behind is found by the next issue under the lock of the runs ({@see self::claimedIds()}).
	 *
	 * @return bool false when the stop is gone, left the runs, is not issued, has an activity or is claimed already
	 */
	public function claimForActivity(int $id, int $runId): bool
	{
		$connection = $this->connection();
		$tableName = StopTable::getTableName();
		$pending = self::CRM_MARK_PENDING;

		$connection->queryExecute(
			"UPDATE {$tableName} SET CRM_MARK = '{$pending}'"
			. " WHERE ID = {$id} AND RUN_ID = {$runId} AND ISSUE_ID IS NOT NULL"
			. " AND ACTIVITY_ID IS NULL AND CRM_MARK <> '{$pending}'",
		);

		return $connection->getAffectedRowsCount() > 0;
	}

	/**
	 * The stops of the runs claimed for their activity in CRM and still without one. Read under the lock of the runs,
	 * these are the claims an issue left behind when it broke.
	 *
	 * @return list<int> by identifier
	 */
	public function claimedIds(int $runId): array
	{
		$rows = StopTable::query()
			->setSelect(['ID'])
			->where('RUN_ID', $runId)
			->where('CRM_MARK', self::CRM_MARK_PENDING)
			->whereNull('ACTIVITY_ID')
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		return array_values(array_map(static fn (array $row): int => (int)$row['ID'], $rows));
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}

	private function awaitingOfZoneQuery(int $zoneId): Query
	{
		return StopTable::query()
			->registerRuntimeField(
				new Reference('RUN', RunTable::class, Join::on('this.RUN_ID', 'ref.ID')),
			)
			->where('RUN.AUTHOR_ID', RunRepository::SHARED_AUTHOR_ID)
			->where('REASON_ZONE_ID', $zoneId)
			->whereNotNull('DRIVER_ID')
			->whereNull('ISSUE_ID')
			->where('IS_PINNED', 0)
		;
	}

	/**
	 * The value of the column while the stop stays with the driver, NULL once it goes to another one.
	 */
	private function keptForDriver(?int $driverId, string $column): SqlExpression
	{
		return $driverId === null
			? new SqlExpression('CASE WHEN ?# IS NULL THEN ?# END', 'DRIVER_ID', $column)
			: new SqlExpression('CASE WHEN ?# = ?i THEN ?# END', 'DRIVER_ID', $driverId, $column)
		;
	}

	/**
	 * @param DeliveryActivity $activity
	 */
	private function hasCoordinates(array $activity): bool
	{
		return $activity['latitude'] !== null && $activity['longitude'] !== null;
	}

	private function addressNotFoundReason(): array
	{
		return [
			'REASON_CODE' => DriverAssigner::REASON_ADDRESS_NOT_FOUND,
			'REASON_ZONE_ID' => null,
			'REASON_VALUE' => null,
		];
	}

	private function moveWith(
		array $fields,
		int $stopId,
		int $fromRunId,
		int $toRunId,
		Date $date,
		?int $expectedDriverId = null,
	): bool
	{
		return $this->updateWhere(
			$fields + [
				'RUN_ID' => $toRunId,
				'DELIVERY_DATE' => $date,
				'DRIVER_ID' => null,
				'DRIVER_SET_BY' => null,
				'REASON_CODE' => null,
				'REASON_ZONE_ID' => null,
				'REASON_VALUE' => null,
				'SORT' => null,
				'SORT_SOURCE' => null,
				'IS_PINNED' => 0,
			],
			'ID = ' . $stopId . ' AND RUN_ID = ' . $fromRunId . ' AND ISSUE_ID IS NULL'
			. ($expectedDriverId === null ? '' : ' AND DRIVER_ID = ' . $expectedDriverId),
		) > 0;
	}

	/**
	 * @param DeliveryActivity $activity
	 */
	private function refreshSnapshotWhere(array $activity, string $where): int
	{
		$reason = $this->hasCoordinates($activity)
			? [
				'REASON_CODE' => new SqlExpression(
					'CASE WHEN ?# = ?s THEN NULL ELSE ?# END',
					'REASON_CODE',
					DriverAssigner::REASON_ADDRESS_NOT_FOUND,
					'REASON_CODE',
				),
			]
			: $this->addressNotFoundReason()
		;

		return $this->updateWhere(
			$this->snapshotFields($activity) + $reason,
			$where,
		);
	}

	/**
	 * @param DeliveryActivity $activity
	 */
	private function snapshotFields(array $activity): array
	{
		return [
			'DEAL_ID' => $activity['dealId'],
			'CLIENT_TYPE' => $activity['clientType'],
			'CLIENT_ID' => $activity['clientId'],
			'ADDRESS' => $activity['address'],
			'LATITUDE' => $activity['latitude'],
			'LONGITUDE' => $activity['longitude'],
			'WINDOW_FROM' => $activity['windowFrom'],
			'WINDOW_TO' => $activity['windowTo'],
			'COMMENT' => $this->storedComment($activity['comment'] ?? ''),
		];
	}

	private function storedComment(string $comment): ?string
	{
		return $comment === '' ? null : $comment;
	}

	/**
	 * @param StopExpected $expected
	 * @return list<string>
	 */
	private function expectedConditions(array $expected): array
	{
		$helper = $this->connection()->getSqlHelper();
		$conditions = [];

		if (isset($expected['window']))
		{
			$conditions[] = $this->equalsInt('WINDOW_FROM', $expected['window']['from']);
			$conditions[] = $this->equalsInt('WINDOW_TO', $expected['window']['to']);
		}

		if (isset($expected['address']))
		{
			$conditions[] = 'ADDRESS = ' . $helper->convertToDbString($expected['address']);
		}

		if (isset($expected['comment']))
		{
			$conditions[] = $expected['comment'] === ''
				? "(COMMENT IS NULL OR COMMENT = '')"
				: 'COMMENT = ' . $helper->convertToDbString($expected['comment'])
			;
		}

		return $conditions;
	}

	private function equalsInt(string $column, ?int $value): string
	{
		return $value === null ? $column . ' IS NULL' : $column . ' = ' . $value;
	}

	/**
	 * @param StopChanges $values
	 */
	private function changedFields(array $values): array
	{
		$fields = [];

		if (isset($values['window']))
		{
			$fields['WINDOW_FROM'] = $values['window']['from'];
			$fields['WINDOW_TO'] = $values['window']['to'];
		}

		if (isset($values['address']))
		{
			$fields['ADDRESS'] = $values['address']['text'];
			$fields['LATITUDE'] = $values['address']['latitude'];
			$fields['LONGITUDE'] = $values['address']['longitude'];
		}

		if (isset($values['comment']))
		{
			$fields['COMMENT'] = $this->storedComment($values['comment']);
		}

		return $fields;
	}

	private function existsWhere(string $where): bool
	{
		$tableName = StopTable::getTableName();

		return $this->connection()->query('SELECT 1 FROM ' . $tableName . ' WHERE ' . $where)->fetch() !== false;
	}

	private function updateWhere(array $fields, string $where): int
	{
		$connection = $this->connection();
		$tableName = StopTable::getTableName();
		[$set] = $connection->getSqlHelper()->prepareUpdate($tableName, $fields);

		$connection->queryExecute('UPDATE ' . $tableName . ' SET ' . $set . ' WHERE ' . $where);

		return $connection->getAffectedRowsCount();
	}

	/**
	 * @param non-empty-list<array{id: int, sort: ?int, sortSource: ?string}> $places
	 * @return SqlExpression|null null when none of the stops has a source: a CASE of NULLs only is text in PostgreSQL
	 */
	private function sortSourcesOf(array $places): ?SqlExpression
	{
		$helper = $this->connection()->getSqlHelper();
		$sources = '';
		$hasSource = false;
		foreach ($places as $place)
		{
			$source = $place['sortSource'];
			$hasSource = $hasSource || $source !== null;
			$sources .= ' WHEN ' . (int)$place['id'] . ' THEN '
				. ($source === null ? 'NULL' : $helper->convertToDbString($source))
			;
		}

		return $hasSource ? new SqlExpression('CASE ID' . $sources . ' END') : null;
	}

	/**
	 * @param non-empty-list<array{id: int, sort: ?int, sortSource: ?string}> $places
	 */
	private function placesWhere(int $runId, int $driverId, array $places): string
	{
		$stopIds = array_map(static fn (array $place): int => (int)$place['id'], $places);

		return 'ID IN (' . implode(', ', $stopIds) . ') AND RUN_ID = ' . $runId . ' AND DRIVER_ID = ' . $driverId;
	}

	/**
	 * @return list<StoredStop>
	 */
	private function presentAll(array $rows): array
	{
		$issueTimes = $this->issueTimesOf($rows);

		return array_values(array_map(
			fn (array $row): array => $this->present($row, $issueTimes[(int)$row['ISSUE_ID']] ?? null),
			$rows,
		));
	}

	/**
	 * @return array<int, DateTime> the time of each issue of the stops, by the identifier of the issue
	 */
	private function issueTimesOf(array $rows): array
	{
		$issueIds = array_values(array_unique(array_filter(array_map(
			static fn (array $row): int => (int)$row['ISSUE_ID'],
			$rows,
		))));
		if ($issueIds === [])
		{
			return [];
		}

		$times = [];
		$issues = IssueTable::query()->setSelect(['ID', 'ISSUED_AT'])->whereIn('ID', $issueIds)->fetchAll();
		foreach ($issues as $issue)
		{
			if ($issue['ISSUED_AT'] instanceof DateTime)
			{
				$times[(int)$issue['ID']] = $issue['ISSUED_AT'];
			}
		}

		return $times;
	}

	/**
	 * @return StoredStop
	 */
	private function present(array $row, ?DateTime $issuedAt): array
	{
		return [
			'id' => (int)$row['ID'],
			'runId' => (int)$row['RUN_ID'],
			'deliveryDate' => $row['DELIVERY_DATE'],
			'dealId' => (int)$row['DEAL_ID'],
			'clientType' => (string)$row['CLIENT_TYPE'],
			'clientId' => (int)$row['CLIENT_ID'],
			'address' => (string)$row['ADDRESS'],
			'latitude' => $row['LATITUDE'] === null ? null : (float)$row['LATITUDE'],
			'longitude' => $row['LONGITUDE'] === null ? null : (float)$row['LONGITUDE'],
			'windowFrom' => $row['WINDOW_FROM'] === null ? null : (int)$row['WINDOW_FROM'],
			'windowTo' => $row['WINDOW_TO'] === null ? null : (int)$row['WINDOW_TO'],
			'driverId' => $row['DRIVER_ID'] === null ? null : (int)$row['DRIVER_ID'],
			'reasonCode' => $row['REASON_CODE'] === null ? null : (string)$row['REASON_CODE'],
			'reasonZoneId' => $row['REASON_ZONE_ID'] === null ? null : (int)$row['REASON_ZONE_ID'],
			'isPinned' => (int)$row['IS_PINNED'] === 1,
			'issueId' => $row['ISSUE_ID'] === null ? null : (int)$row['ISSUE_ID'],
			'activityId' => $row['ACTIVITY_ID'] === null ? null : (int)$row['ACTIVITY_ID'],
			'crmMark' => $row['CRM_MARK'] === self::CRM_MARK_PENDING ? self::CRM_MARK_NONE : (string)$row['CRM_MARK'],
			'visitId' => $row['VISIT_ID'] === null ? null : (int)$row['VISIT_ID'],
			'comment' => (string)$row['COMMENT'],
			'sort' => $row['SORT'] === null ? null : (int)$row['SORT'],
			'deliveryStatus' => $row['DELIVERY_STATUS'] === null ? null : (string)$row['DELIVERY_STATUS'],
			'sortSource' => $this->sortSourceOf($row),
			'reasonValue' => $row['REASON_VALUE'] === null ? null : (int)$row['REASON_VALUE'],
			'issuedNumber' => $row['ISSUED_NUMBER'] === null ? null : (int)$row['ISSUED_NUMBER'],
			'sheetMark' => $row['SHEET_MARK'] === null ? null : (string)$row['SHEET_MARK'],
			'driverSetBy' => $row['DRIVER_SET_BY'] === null ? null : (int)$row['DRIVER_SET_BY'],
			'serviceMinutes' => $row['SERVICE_MINUTES'] === null ? null : (int)$row['SERVICE_MINUTES'],
			'issuedAt' => $issuedAt,
		];
	}

	/**
	 * @return 'manual'|'route'|null null without a place; a place written before its source was stored is manual
	 */
	private function sortSourceOf(array $row): ?string
	{
		if ($row['SORT'] === null)
		{
			return null;
		}

		return $row['SORT_SOURCE'] === self::SORT_SOURCE_ROUTE ? self::SORT_SOURCE_ROUTE : self::SORT_SOURCE_MANUAL;
	}

	/**
	 * @throws PersistenceException
	 */
	private function check(Result $result, string $action): void
	{
		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				'Cannot ' . $action . ': ' . implode('; ', $result->getErrorMessages()),
				errors: $result->getErrors(),
			);
		}
	}
}
