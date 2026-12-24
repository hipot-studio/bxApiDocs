<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\ORM\Data\Result;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Model\Delivery\StopExclusionTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\StopTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\VisitTable;

/**
 * Visits to the clients of deals. The activity of the deal in CRM is a copy of the visit: ACTIVITY_ID stays NULL
 * until the visit is tied to one, and is NULL again once the activity of an issued visit is deleted.
 *
 * The repository neither validates nor opens a transaction: both belong to the command that writes.
 *
 * @phpstan-type StoredVisit array{
 *     id: int,
 *     dealId: int,
 *     activityId: ?int,
 *     state: string,
 *     isActivityDeleted: bool,
 *     date: Date,
 *     windowFrom: ?int,
 *     windowTo: ?int,
 *     address: string,
 *     latitude: ?float,
 *     longitude: ?float,
 *     clientType: string,
 *     clientId: int,
 *     comment: string,
 *     deliveryStatus: ?string,
 *     deliveryReason: ?string,
 *     resultSource: ?string,
 *     revision: int,
 *     createdBy: int,
 *     cancelledBy: ?int,
 *     cancelledAt: ?DateTime,
 *     cancelNoticeTo: ?int,
 * }
 * @phpstan-type NewVisit array{
 *     dealId: int,
 *     date: Date,
 *     windowFrom?: ?int,
 *     windowTo?: ?int,
 *     address: string,
 *     latitude?: ?float,
 *     longitude?: ?float,
 *     clientType: string,
 *     clientId: int,
 *     comment?: string,
 *     createdBy: int,
 * }
 * @phpstan-type VisitValues array{
 *     dealId?: int,
 *     date?: Date,
 *     windowFrom?: ?int,
 *     windowTo?: ?int,
 *     address?: string,
 *     latitude?: ?float,
 *     longitude?: ?float,
 *     clientType?: string,
 *     clientId?: int,
 *     comment?: string,
 *     deliveryStatus?: ?string,
 *     deliveryReason?: ?string,
 *     resultSource?: ?string,
 * }
 */
class VisitRepository
{
	public const STATE_DRAFT = 'draft';
	public const STATE_ACTIVE = 'active';
	public const STATE_CANCELLED = 'cancelled';
	public const RESULT_SOURCE_MANUAL = 'manual';
	public const RESULT_SOURCE_MOBILE = 'mobile';

	private const FINAL_STATUSES = [
		StopRepository::DELIVERY_STATUS_DELIVERED,
		StopRepository::DELIVERY_STATUS_NOT_DELIVERED,
	];

	private const SELECT = [
		'ID',
		'DEAL_ID',
		'ACTIVITY_ID',
		'STATE',
		'IS_ACTIVITY_DELETED',
		'VISIT_DATE',
		'WINDOW_FROM',
		'WINDOW_TO',
		'ADDRESS',
		'LATITUDE',
		'LONGITUDE',
		'CLIENT_TYPE',
		'CLIENT_ID',
		'COMMENT',
		'DELIVERY_STATUS',
		'DELIVERY_REASON',
		'RESULT_SOURCE',
		'REVISION',
		'CREATED_BY',
		'CANCELLED_BY',
		'CANCELLED_AT',
		'CANCEL_NOTICE_TO',
	];

	/** The visits one statement of a batch write takes. */
	private const WRITE_CHUNK = 500;

	private const COLUMNS = [
		'dealId' => 'DEAL_ID',
		'date' => 'VISIT_DATE',
		'windowFrom' => 'WINDOW_FROM',
		'windowTo' => 'WINDOW_TO',
		'address' => 'ADDRESS',
		'latitude' => 'LATITUDE',
		'longitude' => 'LONGITUDE',
		'clientType' => 'CLIENT_TYPE',
		'clientId' => 'CLIENT_ID',
		'comment' => 'COMMENT',
		'deliveryStatus' => 'DELIVERY_STATUS',
		'deliveryReason' => 'DELIVERY_REASON',
		'resultSource' => 'RESULT_SOURCE',
	];

	/**
	 * @return StoredVisit|null
	 */
	public function get(int $id): ?array
	{
		$row = VisitTable::query()
			->setSelect(self::SELECT)
			->where('ID', $id)
			->fetch()
		;

		return is_array($row) ? $this->present($row) : null;
	}

	/**
	 * Reads and locks the current row inside the caller's transaction.
	 *
	 * @return StoredVisit|null
	 */
	public function getForUpdate(int $id): ?array
	{
		$query = VisitTable::query()->setSelect(self::SELECT)->where('ID', $id);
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

		return is_array($row) ? $this->present($row) : null;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, StoredVisit>
	 */
	public function getByIdsForUpdate(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		$query = VisitTable::query()
			->setSelect(self::SELECT)
			->whereIn('ID', $ids)
			->setOrder(['ID' => 'ASC'])
		;
		$rows = $this->connection()->query($query->getQuery() . ' FOR UPDATE')->fetchAll();

		return array_column($this->presentAll($rows), null, 'id');
	}


	/**
	 * @return list<StoredVisit> by identifier
	 */
	public function listActiveOnDate(Date $date): array
	{
		return $this->presentAll(
			VisitTable::query()
				->setSelect(self::SELECT)
				->where('VISIT_DATE', $date)
				->where('STATE', self::STATE_ACTIVE)
				->setOrder(['ID' => 'ASC'])
				->fetchAll()
		);
	}

	/**
	 * A live visit on the date without a stop in the run and without an exclusion or an issued stop elsewhere.
	 */
	public function hasUnrepresentedLiveVisit(int $runId, Date $date): bool
	{
		return is_array($this->pendingLiveVisitsQuery($runId, $date, includeRepresented: false)->fetch());
	}

	/**
	 * Reads current live visits after updating the issue IDs, inside the caller's transaction on the master.
	 * An unissued stop in the run counts even if the visit also has an exclusion.
	 */
	public function hasPendingLiveVisitForUpdate(int $runId, Date $date): bool
	{
		$query = $this->pendingLiveVisitsQuery($runId, $date, includeRepresented: true);

		return is_array($this->connection()->query($query->getQuery() . ' FOR UPDATE')->fetch());
	}

	private function pendingLiveVisitsQuery(int $runId, Date $date, bool $includeRepresented): Query
	{
		$visitAlias = 'issue_day_visit';
		$visitId = new SqlExpression('?#.?#', $visitAlias, 'ID');
		$onRun = StopTable::query()->setSelect(['ID'])->where('VISIT_ID', $visitId)->where('RUN_ID', $runId);
		$issued = StopTable::query()->setSelect(['ID'])->where('VISIT_ID', $visitId)->whereNotNull('ISSUE_ID');
		$excluded = StopExclusionTable::query()
			->setSelect(['ID'])
			->where('VISIT_ID', $visitId)
			->where('DELIVERY_DATE', $date)
		;
		$query = $this->liveVisitIdsOn($date)
			->setCustomBaseTableAlias($visitAlias)
			->whereNotExists($issued)
		;
		if ($includeRepresented)
		{
			$visible = Query::filter();
			$visible->logic('or');
			$visible->whereExists($onRun)->whereNotExists($excluded);
			$query->where($visible);
		}
		else
		{
			$query->whereNotExists($onRun)->whereNotExists($excluded);
		}

		return $query;
	}

	/**
	 * @param non-empty-list<int> $ids
	 */
	public function hasLiveVisitOnDate(Date $date, array $ids): bool
	{
		return is_array($this->liveVisitIdsOn($date)->whereIn('ID', $ids)->fetch());
	}

	private function liveVisitIdsOn(Date $date): Query
	{
		return VisitTable::query()
			->setSelect(['ID'])
			->where('VISIT_DATE', $date)
			->where('STATE', self::STATE_ACTIVE)
			->where('IS_ACTIVITY_DELETED', 'N')
			->whereNotNull('ACTIVITY_ID')
			->setLimit(1)
		;
	}

	/**
	 * The number of the active visits by the first dates of the period.
	 *
	 * @param Date|null $to the last date of the period, inclusive; null — no end
	 * @return array<string, int> 'Y-m-d' => number, dates ascending, at most $limit dates
	 */
	public function countActiveByDates(Date $from, ?Date $to, int $limit): array
	{
		if ($limit <= 0)
		{
			return [];
		}

		$query = VisitTable::query()
			->registerRuntimeField(new ExpressionField('VISIT_COUNT', 'COUNT(%s)', ['ID']))
			->setSelect(['VISIT_DATE', 'VISIT_COUNT'])
			->where('VISIT_DATE', '>=', $from)
			->where('STATE', self::STATE_ACTIVE)
			->setGroup(['VISIT_DATE'])
			->setOrder(['VISIT_DATE' => 'ASC'])
			->setLimit($limit)
		;
		if ($to !== null)
		{
			$query->where('VISIT_DATE', '<=', $to);
		}

		$counts = [];
		foreach ($query->fetchAll() as $row)
		{
			$counts[$row['VISIT_DATE']->format('Y-m-d')] = (int)$row['VISIT_COUNT'];
		}

		return $counts;
	}

	/**
	 * The dates of the given visits that are active.
	 *
	 * @param list<int> $ids
	 * @return array<int, string> identifier => 'Y-m-d'; a visit that is gone or not active is absent
	 */
	public function listActiveDatesByIds(array $ids): array
	{
		return array_map(static fn (array $state): string => $state['date'], $this->listActiveStatesByIds($ids));
	}

	/**
	 * The dates of the given visits that are active, the ties of the visits to their activities and whether the
	 * manager cancelled them, in one read of the columns they need.
	 *
	 * @param list<int> $ids
	 * @return array<int, array{date: string, activityId: ?int, isActivityDeleted: bool, isCancelled: bool}> by
	 *     identifier, the date 'Y-m-d'; a visit that is gone or not active is absent
	 */
	public function listActiveStatesByIds(array $ids): array
	{
		return $this->readActiveStatesByIds($ids, false);
	}

	/**
	 * Locks the existing visits in the caller's transaction on the master, including those not active yet.
	 *
	 * @param list<int> $ids
	 * @return array<int, array{date: string, activityId: ?int, isActivityDeleted: bool, isCancelled: bool}>
	 */
	public function lockActiveStatesByIds(array $ids): array
	{
		return $this->readActiveStatesByIds($ids, true);
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, array{date: string, activityId: ?int, isActivityDeleted: bool, isCancelled: bool}>
	 */
	private function readActiveStatesByIds(array $ids, bool $forUpdate): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		if ($ids === [])
		{
			return [];
		}

		$query = VisitTable::query()
			->setSelect(['ID', 'VISIT_DATE', 'ACTIVITY_ID', 'IS_ACTIVITY_DELETED', 'CANCELLED_BY', 'STATE'])
			->whereIn('ID', $ids)
		;
		if ($forUpdate)
		{
			$query->setOrder(['ID' => 'ASC']);
			$rows = $this->connection()->query($query->getQuery() . ' FOR UPDATE')->fetchAll();
		}
		else
		{
			$rows = $query->where('STATE', self::STATE_ACTIVE)->fetchAll();
		}

		$states = [];
		foreach ($rows as $row)
		{
			if ($row['STATE'] !== self::STATE_ACTIVE)
			{
				continue;
			}

			$states[(int)$row['ID']] = [
				'date' => $row['VISIT_DATE']->format('Y-m-d'),
				'activityId' => $row['ACTIVITY_ID'] === null ? null : (int)$row['ACTIVITY_ID'],
				'isActivityDeleted' => $row['IS_ACTIVITY_DELETED'] === 'Y',
				'isCancelled' => $row['CANCELLED_BY'] !== null,
			];
		}

		return $states;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, StoredVisit> by identifier
	 */
	public function getByIds(array $ids): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		if ($ids === [])
		{
			return [];
		}

		$visits = [];
		$rows = VisitTable::query()
			->setSelect(self::SELECT)
			->whereIn('ID', $ids)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;
		foreach ($rows as $row)
		{
			$visit = $this->present($row);
			$visits[$visit['id']] = $visit;
		}

		return $visits;
	}

	/**
	 * @return list<StoredVisit> by identifier, in every state
	 */
	public function listByDeal(int $dealId): array
	{
		return $this->presentAll(
			VisitTable::query()
				->setSelect(self::SELECT)
				->where('DEAL_ID', $dealId)
				->setOrder(['ID' => 'ASC'])
				->fetchAll()
		);
	}

	/**
	 * @param NewVisit $visit
	 * @return int identifier of the draft
	 * @throws PersistenceException
	 */
	public function addDraft(array $visit): int
	{
		$result = VisitTable::add([
			'DEAL_ID' => $visit['dealId'],
			'STATE' => self::STATE_DRAFT,
			'VISIT_DATE' => $visit['date'],
			'WINDOW_FROM' => $visit['windowFrom'] ?? null,
			'WINDOW_TO' => $visit['windowTo'] ?? null,
			'ADDRESS' => $visit['address'],
			'LATITUDE' => $visit['latitude'] ?? null,
			'LONGITUDE' => $visit['longitude'] ?? null,
			'CLIENT_TYPE' => $visit['clientType'],
			'CLIENT_ID' => $visit['clientId'],
			'COMMENT' => $this->storedComment($visit['comment'] ?? ''),
			'CREATED_BY' => $visit['createdBy'],
		]);
		$this->check($result, 'add a draft visit of the deal ' . $visit['dealId']);

		return (int)$result->getId();
	}

	/**
	 * Writes the given values only and adds one to the revision of the visit.
	 *
	 * @param VisitValues $values
	 */
	public function updateFields(int $id, array $values, int $userId): void
	{
		$fields = [];
		foreach (self::COLUMNS as $key => $column)
		{
			if (array_key_exists($key, $values))
			{
				$fields[$column] = $key === 'comment' ? $this->storedComment((string)$values[$key]) : $values[$key];
			}
		}

		$this->updateWhere(
			$fields + [
				'UPDATED_BY' => $userId,
				'DATE_UPDATE' => new DateTime(),
				'REVISION' => new SqlExpression('?# + 1', 'REVISION'),
			],
			'ID = ' . $id,
		);
	}

	/**
	 * The condition keeps a concurrent manual decision and treats legacy final marks as manual decisions.
	 */
	public function setMobileResultIfAllowed(int $id, string $status, ?string $reason, int $userId): bool
	{
		return $this->updateWhere(
			[
				'DELIVERY_STATUS' => $status,
				'DELIVERY_REASON' => $reason,
				'RESULT_SOURCE' => self::RESULT_SOURCE_MOBILE,
				'UPDATED_BY' => $userId,
				'DATE_UPDATE' => new DateTime(),
				'REVISION' => new SqlExpression('?# + 1', 'REVISION'),
			],
			'ID = ' . $id
				. " AND (RESULT_SOURCE = '" . self::RESULT_SOURCE_MOBILE . "'"
				. ' OR (RESULT_SOURCE IS NULL AND (DELIVERY_STATUS IS NULL'
				. " OR DELIVERY_STATUS NOT IN ('" . implode("', '", self::FINAL_STATUSES) . "'))))",
		) > 0;
	}

	public function setState(int $id, string $state): void
	{
		$this->updateWhere(['STATE' => $state], 'ID = ' . $id);
	}

	/**
	 * The manager cancelled the visit that stays in its run: the visit keeps its state and is cancelled while
	 * CANCELLED_BY is set.
	 */
	public function markCancelled(int $id, int $userId, DateTime $at): void
	{
		$this->updateWhere(['CANCELLED_BY' => $userId, 'CANCELLED_AT' => $at], 'ID = ' . $id);
	}

	/**
	 * The visit is no longer cancelled; the moment of the restore takes the place of the moment of the cancel. The one
	 * told of the cancel stays, to be told of the restore.
	 */
	public function clearCancelled(int $id, DateTime $at): void
	{
		$this->updateWhere(['CANCELLED_BY' => null, 'CANCELLED_AT' => $at], 'ID = ' . $id);
	}

	/**
	 * {@see self::clearCancelled()} while the visit is in the given state and still cancelled: the restore of the
	 * activity takes no lock of the runs, and the logist may take the visit off the deliveries meanwhile.
	 *
	 * @return bool false when the visit is in another state or not cancelled: nothing is changed then
	 */
	public function clearCancelledIf(int $id, string $state, DateTime $at): bool
	{
		return $this->updateWhere(
			['CANCELLED_BY' => null, 'CANCELLED_AT' => $at],
			'ID = ' . $id . ' AND ' . $this->cancelledIn($state),
		) > 0;
	}

	/**
	 * A visit cancelled in its run leaves the deliveries: it becomes cancelled and keeps the one who cancelled it.
	 *
	 * @return bool false when the visit is not an active one cancelled: the restore of its activity came first, and
	 *     nothing is changed then
	 */
	public function releaseCancelled(int $id): bool
	{
		return $this->updateWhere(
			['STATE' => self::STATE_CANCELLED],
			'ID = ' . $id . ' AND ' . $this->cancelledIn(self::STATE_ACTIVE),
		) > 0;
	}

	/**
	 * @param int|null $userId the user told of the cancel; null — nobody
	 */
	public function setCancelNotice(int $id, ?int $userId): void
	{
		$this->updateWhere(['CANCEL_NOTICE_TO' => $userId], 'ID = ' . $id);
	}

	/**
	 * Ties the visit to its activity once.
	 *
	 * @return bool false when the visit is gone, already has an activity or the activity belongs to another visit
	 */
	public function linkActivity(int $id, int $activityId): bool
	{
		try
		{
			return $this->updateWhere(
				['ACTIVITY_ID' => $activityId, 'IS_ACTIVITY_DELETED' => 'N'],
				'ID = ' . $id . ' AND ACTIVITY_ID IS NULL',
			) > 0;
		}
		catch (SqlQueryException)
		{
			// The unique key of the activity: another visit holds it.
			return false;
		}
	}

	/**
	 * Moves the visit from its activity to another one: the activity came back from the recycle bin of CRM under a
	 * new identifier.
	 *
	 * @return bool false when the visit is gone, has another activity or the new activity belongs to another visit
	 */
	public function relinkActivity(int $id, int $oldActivityId, int $newActivityId): bool
	{
		try
		{
			return $this->updateWhere(
				['ACTIVITY_ID' => $newActivityId, 'IS_ACTIVITY_DELETED' => 'N'],
				'ID = ' . $id . ' AND ACTIVITY_ID = ' . $oldActivityId,
			) > 0;
		}
		catch (SqlQueryException)
		{
			// The unique key of the activity: another visit holds it.
			return false;
		}
	}

	/**
	 * The activity of the visit is deleted in CRM: the visit keeps living without it.
	 */
	public function markActivityDeleted(int $id): void
	{
		$this->updateWhere(['ACTIVITY_ID' => null, 'IS_ACTIVITY_DELETED' => 'Y'], 'ID = ' . $id);
	}

	public function bumpRevision(int $id): void
	{
		$this->updateWhere(['REVISION' => new SqlExpression('?# + 1', 'REVISION')], 'ID = ' . $id);
	}

	/**
	 * Adds one to the revision of each of the visits, one statement for a chunk of them.
	 *
	 * @param list<int> $ids
	 */
	public function bumpRevisions(array $ids): void
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		foreach (array_chunk($ids, self::WRITE_CHUNK) as $chunk)
		{
			$this->updateWhere(
				['REVISION' => new SqlExpression('?# + 1', 'REVISION')],
				'ID IN (' . implode(', ', $chunk) . ')',
			);
		}
	}

	public function delete(int $id): void
	{
		$this->connection()->queryExecute('DELETE FROM ' . VisitTable::getTableName() . ' WHERE ID = ' . $id);
	}

	/**
	 * Drafts created before the given time: the creation of their activity broke or was abandoned.
	 *
	 * @return list<int> by identifier
	 */
	public function listStaleDrafts(DateTime $before, int $limit): array
	{
		if ($limit <= 0)
		{
			return [];
		}

		$rows = VisitTable::query()
			->setSelect(['ID'])
			->where('STATE', self::STATE_DRAFT)
			->where('DATE_CREATE', '<', $before)
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit)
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

	/**
	 * The condition of a visit in the state given that the manager cancelled.
	 */
	private function cancelledIn(string $state): string
	{
		return 'STATE = ' . $this->connection()->getSqlHelper()->convertToDbString($state)
			. ' AND CANCELLED_BY IS NOT NULL'
		;
	}

	private function storedComment(string $comment): ?string
	{
		return $comment === '' ? null : $comment;
	}

	private function updateWhere(array $fields, string $where): int
	{
		$connection = $this->connection();
		$tableName = VisitTable::getTableName();
		[$set] = $connection->getSqlHelper()->prepareUpdate($tableName, $fields);

		$connection->queryExecute('UPDATE ' . $tableName . ' SET ' . $set . ' WHERE ' . $where);

		return $connection->getAffectedRowsCount();
	}

	/**
	 * @return list<StoredVisit>
	 */
	private function presentAll(array $rows): array
	{
		return array_values(array_map(fn (array $row): array => $this->present($row), $rows));
	}

	/**
	 * @return StoredVisit
	 */
	private function present(array $row): array
	{
		return [
			'id' => (int)$row['ID'],
			'dealId' => (int)$row['DEAL_ID'],
			'activityId' => $row['ACTIVITY_ID'] === null ? null : (int)$row['ACTIVITY_ID'],
			'state' => (string)$row['STATE'],
			'isActivityDeleted' => $row['IS_ACTIVITY_DELETED'] === 'Y',
			'date' => $row['VISIT_DATE'],
			'windowFrom' => $row['WINDOW_FROM'] === null ? null : (int)$row['WINDOW_FROM'],
			'windowTo' => $row['WINDOW_TO'] === null ? null : (int)$row['WINDOW_TO'],
			'address' => (string)$row['ADDRESS'],
			'latitude' => $row['LATITUDE'] === null ? null : (float)$row['LATITUDE'],
			'longitude' => $row['LONGITUDE'] === null ? null : (float)$row['LONGITUDE'],
			'clientType' => (string)$row['CLIENT_TYPE'],
			'clientId' => (int)$row['CLIENT_ID'],
			'comment' => (string)$row['COMMENT'],
			'deliveryStatus' => $row['DELIVERY_STATUS'] === null ? null : (string)$row['DELIVERY_STATUS'],
			'deliveryReason' => $row['DELIVERY_REASON'] === null ? null : (string)$row['DELIVERY_REASON'],
			'resultSource' => $row['RESULT_SOURCE']
				?? (in_array($row['DELIVERY_STATUS'], self::FINAL_STATUSES, true) ? self::RESULT_SOURCE_MANUAL : null),
			'revision' => (int)$row['REVISION'],
			'createdBy' => (int)$row['CREATED_BY'],
			'cancelledBy' => $row['CANCELLED_BY'] === null ? null : (int)$row['CANCELLED_BY'],
			'cancelledAt' => $row['CANCELLED_AT'],
			'cancelNoticeTo' => $row['CANCEL_NOTICE_TO'] === null ? null : (int)$row['CANCEL_NOTICE_TO'],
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
