<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\ORM\Data\Result;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Model\Delivery\StopTable;

/**
 * Stops of the runs. A date is read across the runs of every author by the copy of the date each stop keeps.
 *
 * The repository neither validates nor opens a transaction: both belong to the command that writes. The mark of a stop
 * claimed for its activity in CRM ({@see self::claimForActivity()}) does not go out: readers get it as none. A claim an
 * issue left behind when it broke is found by the next issue under the lock of the runs ({@see self::claimedIds()}).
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
 */
class StopRepository
{
	public const CRM_MARK_NONE = 'none';
	public const CRM_MARK_CREATED = 'created';
	public const CRM_MARK_FAILED = 'failed';
	/** Stored only: the stop is claimed for its activity in CRM. */
	public const CRM_MARK_PENDING = 'pending';

	private const ADDING_LOCK_NAME = 'stafftrack.delivery.stops.add';
	/** Seconds an addition of stops waits for another one. */
	private const LOCK_TIMEOUT = 5;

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

		return is_array($row) ? $this->present($row) : null;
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
	 * @return list<StoredStop> stops of the runs of every author on the date, by identifier
	 */
	public function listByDate(Date $date): array
	{
		return $this->presentAll(
			StopTable::query()
				->setSelect(self::SELECT)
				->where('DELIVERY_DATE', $date)
				->setOrder(['ID' => 'ASC'])
				->fetchAll()
		);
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
	 * @throws PersistenceException
	 */
	public function delete(int $id): void
	{
		$this->check(StopTable::delete($id), 'delete the stop ' . $id);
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
	 * @return int number of the stops of the runs of every author on the date or later that the zone gave a driver to
	 *     and that are neither issued nor pinned
	 */
	public function countAwaitingOfZoneFrom(int $zoneId, Date $from): int
	{
		$row = StopTable::query()
			->registerRuntimeField(new ExpressionField('STOP_COUNT', 'COUNT(%s)', 'ID'))
			->setSelect(['STOP_COUNT'])
			->where('REASON_ZONE_ID', $zoneId)
			->whereNull('ISSUE_ID')
			->where('IS_PINNED', 0)
			->where('DELIVERY_DATE', '>=', $from)
			->fetch()
		;

		return is_array($row) ? (int)$row['STOP_COUNT'] : 0;
	}

	/**
	 * @param int[] $stopIds
	 * @throws PersistenceException
	 */
	public function markIssued(array $stopIds, int $issueId): void
	{
		$stopIds = array_values(array_unique(array_map('intval', $stopIds)));
		if ($stopIds === [])
		{
			return;
		}

		$this->check(
			StopTable::updateMulti($stopIds, ['ISSUE_ID' => $issueId]),
			'mark the stops as issued by ' . $issueId,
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
	 * @return bool false when the stop is gone, has an activity or is claimed already
	 */
	public function claimForActivity(int $id): bool
	{
		$connection = $this->connection();
		$tableName = StopTable::getTableName();
		$pending = self::CRM_MARK_PENDING;

		$connection->queryExecute(
			"UPDATE {$tableName} SET CRM_MARK = '{$pending}'"
			. " WHERE ID = {$id} AND ACTIVITY_ID IS NULL AND CRM_MARK <> '{$pending}'",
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

	/**
	 * A named lock of the addition of stops on the portal: the check that a deal stands in no runs yet, the counts of
	 * the drivers and the insert run under it, so two additions do not put one deal into two runs.
	 *
	 * @return bool false when another addition holds the lock longer than the wait allows
	 */
	public function lockAdding(): bool
	{
		return $this->connection()->lock(self::ADDING_LOCK_NAME, self::LOCK_TIMEOUT);
	}

	public function unlockAdding(): void
	{
		$this->connection()->unlock(self::ADDING_LOCK_NAME);
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}

	/**
	 * @return list<StoredStop>
	 */
	private function presentAll(array $rows): array
	{
		return array_values(array_map(fn (array $row): array => $this->present($row), $rows));
	}

	/**
	 * @return StoredStop
	 */
	private function present(array $row): array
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
		];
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
