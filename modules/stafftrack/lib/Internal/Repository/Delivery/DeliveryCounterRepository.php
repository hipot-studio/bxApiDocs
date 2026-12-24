<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Model\Delivery\RunTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\StopExclusionTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\StopTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\VisitTable;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryCounts;

/**
 * The points of the deliveries section counted by the database, as {@see DeliveryCounts} reads them: the dates of the
 * calendar over every date, the steps over their windows ({@see self::stepWindow()}) and without cancelled visits.
 *
 * A point lives on a live visit: active and tied to its activity in CRM, which is not deleted. It is either
 * - a stop of the shared runs of a live visit, on the date of the stop, while the visit is on that date or the stop is
 *   issued: an issued stop stays on its date when its visit moves, a stop that is not issued goes with the visit;
 * - or a live visit without a stop on its date, unless the logist removed it from the date: a point without a driver.
 *
 * @phpstan-import-type StepCounts from DeliveryCounts
 * @phpstan-type SearchPoint array{
 *     date: string,
 *     stopId: ?int,
 *     visitId: int,
 *     dealId: int,
 *     clientType: string,
 *     clientId: int,
 *     address: string,
 *     latitude: ?float,
 *     longitude: ?float,
 *     driverId: ?int,
 *     isIssued: bool,
 *     deliveryStatus: ?string,
 *     isCancelled: bool,
 * }
 */
class DeliveryCounterRepository
{
	public const STEP_UNASSIGNED = 'unassigned';
	public const STEP_AWAITING_ISSUE = 'awaitingIssue';
	public const STEP_AWAITING_MARKS = 'awaitingMarks';

	/** The days before today a step looks back on; the dates of the calendar are not cut by it. */
	public const STEP_WINDOW_DAYS = 7;
	/** The calendar months before today the search without a step looks back on; the dates ahead are not cut. */
	public const SEARCH_WINDOW_MONTHS = 3;

	private const DATE_FORMAT = 'Y-m-d';

	/**
	 * The dates a step counts: {@see self::STEP_WINDOW_DAYS} days back from today, and for `awaitingMarks` up to
	 * yesterday, as today is still going on.
	 *
	 * @return array{from: Date, to: Date} both dates inclusive
	 * @throws ArgumentException when the step is unknown
	 */
	public static function stepWindow(string $step, Date $today): array
	{
		$to = match ($step)
		{
			self::STEP_UNASSIGNED, self::STEP_AWAITING_ISSUE => clone $today,
			self::STEP_AWAITING_MARKS => (clone $today)->add('-1 day'),
			default => throw new ArgumentException('The step is unknown', 'step'),
		};

		return ['from' => (clone $today)->add('-' . self::STEP_WINDOW_DAYS . ' days'), 'to' => $to];
	}

	/**
	 * The first date the search without a step takes: {@see self::SEARCH_WINDOW_MONTHS} calendar months before today,
	 * the last day of that month when it is shorter than the day of today (31.05 → 28.02 or 29.02, 31.12 → 30.09).
	 */
	public static function searchFrom(Date $today): Date
	{
		// Date::add() would run over into the next month: 31.05 less three months is 03.03
		$months = (int)$today->format('Y') * 12 + (int)$today->format('n') - 1 - self::SEARCH_WINDOW_MONTHS;
		$year = intdiv($months, 12);
		$month = $months % 12 + 1;
		$from = (clone $today)->setDate($year, $month, 1);

		return $from->setDate($year, $month, min((int)$today->format('j'), (int)$from->format('t')));
	}

	/**
	 * The points with a stop and without a mark by the date of the stop: without a driver, with a driver and not
	 * issued, and issued, which wait for their marks once their date is before today, unless the manager cancelled
	 * their visit: such a visit stays in the run and waits for no mark.
	 *
	 * @return array<string, StepCounts> 'Y-m-d' => counts; a date without such points is absent
	 */
	public function stopCountsByDate(Date $today, ?Date $from, ?Date $to): array
	{
		$query = $this->pointsQuery()
			->registerRuntimeField(
				new ExpressionField('UNASSIGNED', 'SUM(CASE WHEN %s IS NULL THEN 1 ELSE 0 END)', ['DRIVER_ID']),
			)
			->registerRuntimeField(
				new ExpressionField(
					'AWAITING_ISSUE',
					'SUM(CASE WHEN %s IS NOT NULL AND %s IS NULL THEN 1 ELSE 0 END)',
					['DRIVER_ID', 'ISSUE_ID'],
				),
			)
			->registerRuntimeField(
				new ExpressionField(
					'ISSUED',
					'SUM(CASE WHEN %s IS NOT NULL AND %s IS NULL THEN 1 ELSE 0 END)',
					['ISSUE_ID', 'VISIT.CANCELLED_BY'],
				),
			)
			->setSelect(['DELIVERY_DATE', 'UNASSIGNED', 'AWAITING_ISSUE', 'ISSUED'])
			->whereNull('DELIVERY_STATUS')
			->setGroup(['DELIVERY_DATE'])
		;
		$this->limitDates($query, 'DELIVERY_DATE', $from, $to);

		$todayKey = $today->format(self::DATE_FORMAT);
		$counts = [];
		foreach ($query->fetchAll() as $row)
		{
			$date = $row['DELIVERY_DATE']->format(self::DATE_FORMAT);
			$counts[$date] = [
				'unassigned' => (int)$row['UNASSIGNED'],
				'awaitingIssue' => (int)$row['AWAITING_ISSUE'],
				'awaitingMarks' => $date < $todayKey ? (int)$row['ISSUED'] : 0,
			];
		}

		return $counts;
	}

	/**
	 * The live visits without a stop on their date by the date of the visit; every such visit is without a driver.
	 *
	 * @return array<string, int> 'Y-m-d' => number; a date without such visits is absent
	 */
	public function freeVisitCountsByDate(?Date $from, ?Date $to): array
	{
		$query = $this->freeVisitsQuery()
			->registerRuntimeField(new ExpressionField('VISIT_COUNT', 'COUNT(%s)', ['ID']))
			->setSelect(['VISIT_DATE', 'VISIT_COUNT'])
			->setGroup(['VISIT_DATE'])
		;
		$this->limitDates($query, 'VISIT_DATE', $from, $to);

		$counts = [];
		foreach ($query->fetchAll() as $row)
		{
			$counts[$row['VISIT_DATE']->format(self::DATE_FORMAT)] = (int)$row['VISIT_COUNT'];
		}

		return $counts;
	}

	/**
	 * The shared runs issued on the dates of the period.
	 *
	 * @param Date|null $from the first date of the period, inclusive; null — no start
	 * @param Date|null $to the last date of the period, inclusive; null — no end
	 * @return array<int, string> run id => 'Y-m-d'
	 */
	public function issuedRunDatesFrom(?Date $from, ?Date $to): array
	{
		$query = RunTable::query()
			->setSelect(['ID', 'RUN_DATE'])
			->where('AUTHOR_ID', RunRepository::SHARED_AUTHOR_ID)
			->where('STATUS', RunRepository::STATUS_ISSUED)
		;

		return $this->runDatesFrom($query, $from, $to);
	}

	/**
	 * @return array<int, string> run id => 'Y-m-d'
	 */
	public function runDatesWithIssuedStopsFrom(Date $from, ?Date $to): array
	{
		$query = RunTable::query()
			->setSelect(['ID', 'RUN_DATE'])
			->where('AUTHOR_ID', RunRepository::SHARED_AUTHOR_ID)
			->whereIn('ID', StopTable::query()->setSelect(['RUN_ID'])->whereNotNull('ISSUE_ID'))
		;

		return $this->runDatesFrom($query, $from, $to);
	}

	/**
	 * @return array<int, string> run id => 'Y-m-d'
	 */
	private function runDatesFrom(Query $query, ?Date $from, ?Date $to): array
	{
		$this->limitDates($query, 'RUN_DATE', $from, $to);

		$dates = [];
		foreach ($query->fetchAll() as $row)
		{
			$dates[(int)$row['ID']] = $row['RUN_DATE']->format(self::DATE_FORMAT);
		}

		return $dates;
	}

	/**
	 * The issued points of the drivers in the runs, marked or not.
	 *
	 * @param list<int> $runIds
	 * @return array<int, array<int, int>> run id => driver id => number
	 */
	public function issuedPointsByRunDriver(array $runIds): array
	{
		$runIds = array_values(array_unique(array_map('intval', $runIds)));
		if ($runIds === [])
		{
			return [];
		}

		$rows = $this->pointsQuery()
			->registerRuntimeField(new ExpressionField('POINT_COUNT', 'COUNT(%s)', ['ID']))
			->setSelect(['RUN_ID', 'DRIVER_ID', 'POINT_COUNT'])
			->whereIn('RUN_ID', $runIds)
			->whereNotNull('ISSUE_ID')
			->whereNotNull('DRIVER_ID')
			->setGroup(['RUN_ID', 'DRIVER_ID'])
			->fetchAll()
		;

		$counts = [];
		foreach ($rows as $row)
		{
			$counts[(int)$row['RUN_ID']][(int)$row['DRIVER_ID']] = (int)$row['POINT_COUNT'];
		}

		return $counts;
	}

	/**
	 * The points without a mark of the visits that are not cancelled, from $from on, as the counters take them: the
	 * nearest dates first, then by visit and by stop, at most $limit of them. A stop has the place it is driven to on
	 * its date and the deal and the client of its visit; a visit without a stop on its date has its own.
	 *
	 * @return array{points: list<SearchPoint>, limited: bool} limited — more such points are there
	 */
	public function listOpenPointsFrom(Date $from, int $limit): array
	{
		$stopQuery = $this->pointsQuery()
			->whereNull('DELIVERY_STATUS')
			->whereNull('VISIT.CANCELLED_BY')
			->setOrder(['DELIVERY_DATE' => 'ASC', 'VISIT_ID' => 'ASC', 'ID' => 'ASC'])
			->setLimit($limit + 1)
		;
		$this->limitDates($stopQuery, 'DELIVERY_DATE', $from, null);
		$visitQuery = $this->freeVisitsQuery()
			->whereNull('CANCELLED_BY')
			->setOrder(['VISIT_DATE' => 'ASC', 'ID' => 'ASC'])
			->setLimit($limit + 1)
		;
		$this->limitDates($visitQuery, 'VISIT_DATE', $from, null);

		// Each list is in the order of the whole, so the first points of the whole are among the first of the two
		$points = [...$this->readStops($stopQuery), ...$this->readFreeVisits($visitQuery)];
		usort(
			$points,
			static fn (array $left, array $right): int => [$left['date'], $left['visitId'], $left['stopId'] ?? 0]
				<=> [$right['date'], $right['visitId'], $right['stopId'] ?? 0],
		);

		return ['points' => array_slice($points, 0, $limit), 'limited' => count($points) > $limit];
	}

	/**
	 * The points the drivers and the step pick, the marked ones too, read by portions: the database leaves out the
	 * others. A step takes the points of its window ({@see self::stepWindow()}) and never a cancelled visit; without
	 * a step the points from {@see self::searchFrom()} on are taken. The stops come first, then the visits without
	 * a stop on their date, each by identifier.
	 *
	 * @param list<int> $driverIds the stops given to these drivers, without the visits without a stop; none — the
	 *     points of every driver and without one
	 * @param string|null $step the points the counter of the step counts ({@see DeliveryCounts}): `unassigned`,
	 *     `awaitingIssue` or `awaitingMarks`; null — every point of the dates the search looks at
	 * @param Date $today the day the windows of the steps and of the search are taken from
	 * @param array<int, list<int>> $changedDriverIdsByRun for `awaitingIssue`: run id => the drivers whose issued sheet
	 *     of today changed its order, as {@see DeliveryCounts::stepChangedSheets()} gives them
	 * @param int $portion the rows read at most by a query
	 * @return \Generator<int, list<SearchPoint>> the portions, none empty
	 * @throws ArgumentException when the step is unknown
	 */
	public function eachPickedPortion(
		array $driverIds,
		?string $step,
		Date $today,
		array $changedDriverIdsByRun,
		int $portion,
	): \Generator
	{
		$stopsQuery = function () use ($driverIds, $step, $today, $changedDriverIdsByRun): Query {
			if ($step === null)
			{
				$query = $this->pointsQuery();
				$this->limitDates($query, 'DELIVERY_DATE', self::searchFrom($today), null);
			}
			else
			{
				$query = $this->stepStopsQuery($step, $today, $changedDriverIdsByRun);
			}
			if ($driverIds !== [])
			{
				$query->whereIn('DRIVER_ID', $driverIds);
			}

			return $query;
		};
		yield from $this->readByPortions($stopsQuery, $this->readStops(...), 'stopId', $portion);

		// A visit without a stop on its date has no driver: it is only a point without one
		if ($driverIds !== [] || ($step !== null && $step !== self::STEP_UNASSIGNED))
		{
			return;
		}

		$freeVisitsQuery = function () use ($step, $today): Query {
			if ($step !== null)
			{
				return $this->stepFreeVisitsQuery($today);
			}

			$query = $this->freeVisitsQuery();
			$this->limitDates($query, 'VISIT_DATE', self::searchFrom($today), null);

			return $query;
		};
		yield from $this->readByPortions($freeVisitsQuery, $this->readFreeVisits(...), 'visitId', $portion);
	}

	/**
	 * The number of the points the step counts, those {@see self::eachPickedPortion()} gives for it.
	 *
	 * @param array<int, list<int>> $changedDriverIdsByRun see {@see self::eachPickedPortion()}
	 * @throws ArgumentException when the step is unknown
	 */
	public function countPicked(string $step, Date $today, array $changedDriverIdsByRun = []): int
	{
		$count = (int)$this->stepStopsQuery($step, $today, $changedDriverIdsByRun)->queryCountTotal();
		if ($step === self::STEP_UNASSIGNED)
		{
			$count += (int)$this->stepFreeVisitsQuery($today)->queryCountTotal();
		}

		return $count;
	}

	/**
	 * Reads the rows of the query by portions of the identifier.
	 *
	 * @param \Closure(): Query $query a new query for each portion
	 * @param \Closure(Query): list<SearchPoint> $read
	 * @param 'stopId'|'visitId' $key the identifier of the rows of the query in a point
	 * @return \Generator<int, list<SearchPoint>>
	 */
	private function readByPortions(\Closure $query, \Closure $read, string $key, int $portion): \Generator
	{
		$lastId = 0;
		do
		{
			$points = $read(
				$query()
					->where('ID', '>', $lastId)
					->setOrder(['ID' => 'ASC'])
					->setLimit($portion)
				,
			);
			if ($points !== [])
			{
				$lastId = (int)$points[array_key_last($points)][$key];

				yield $points;
			}
		}
		while (count($points) === $portion);
	}

	/**
	 * A stop has the place it is driven to on its date and the deal and the client of its visit.
	 *
	 * @return list<SearchPoint> in the order of the query
	 */
	private function readStops(Query $query): array
	{
		$points = [];
		$query->setSelect([
			'ID',
			'DELIVERY_DATE',
			'VISIT_ID',
			'ADDRESS',
			'LATITUDE',
			'LONGITUDE',
			'DRIVER_ID',
			'ISSUE_ID',
			'DELIVERY_STATUS',
			'VISIT_DEAL_ID' => 'VISIT.DEAL_ID',
			'VISIT_CLIENT_TYPE' => 'VISIT.CLIENT_TYPE',
			'VISIT_CLIENT_ID' => 'VISIT.CLIENT_ID',
			'VISIT_CANCELLED_BY' => 'VISIT.CANCELLED_BY',
		]);
		foreach ($query->fetchAll() as $row)
		{
			$points[] = [
				'date' => $row['DELIVERY_DATE']->format(self::DATE_FORMAT),
				'stopId' => (int)$row['ID'],
				'visitId' => (int)$row['VISIT_ID'],
				'dealId' => (int)$row['VISIT_DEAL_ID'],
				'clientType' => (string)$row['VISIT_CLIENT_TYPE'],
				'clientId' => (int)$row['VISIT_CLIENT_ID'],
				'address' => (string)$row['ADDRESS'],
				'latitude' => $row['LATITUDE'] === null ? null : (float)$row['LATITUDE'],
				'longitude' => $row['LONGITUDE'] === null ? null : (float)$row['LONGITUDE'],
				'driverId' => $row['DRIVER_ID'] === null ? null : (int)$row['DRIVER_ID'],
				'isIssued' => $row['ISSUE_ID'] !== null,
				'deliveryStatus' => $row['DELIVERY_STATUS'] === null ? null : (string)$row['DELIVERY_STATUS'],
				'isCancelled' => $row['VISIT_CANCELLED_BY'] !== null,
			];
		}

		return $points;
	}

	/**
	 * A visit without a stop on its date has its own place, deal and client, no driver, no issue and no mark.
	 *
	 * @return list<SearchPoint> in the order of the query
	 */
	private function readFreeVisits(Query $query): array
	{
		$points = [];
		$query->setSelect([
			'ID',
			'VISIT_DATE',
			'DEAL_ID',
			'CLIENT_TYPE',
			'CLIENT_ID',
			'ADDRESS',
			'LATITUDE',
			'LONGITUDE',
			'CANCELLED_BY',
		]);
		foreach ($query->fetchAll() as $row)
		{
			$points[] = [
				'date' => $row['VISIT_DATE']->format(self::DATE_FORMAT),
				'stopId' => null,
				'visitId' => (int)$row['ID'],
				'dealId' => (int)$row['DEAL_ID'],
				'clientType' => (string)$row['CLIENT_TYPE'],
				'clientId' => (int)$row['CLIENT_ID'],
				'address' => (string)$row['ADDRESS'],
				'latitude' => $row['LATITUDE'] === null ? null : (float)$row['LATITUDE'],
				'longitude' => $row['LONGITUDE'] === null ? null : (float)$row['LONGITUDE'],
				'driverId' => null,
				'isIssued' => false,
				'deliveryStatus' => null,
				'isCancelled' => $row['CANCELLED_BY'] !== null,
			];
		}

		return $points;
	}

	/**
	 * The stops of the step: its conditions, its window and a visit that is not cancelled.
	 *
	 * @param array<int, list<int>> $changedDriverIdsByRun
	 */
	private function stepStopsQuery(string $step, Date $today, array $changedDriverIdsByRun): Query
	{
		$window = self::stepWindow($step, $today);
		$query = $this->pointsQuery()->whereNull('VISIT.CANCELLED_BY');
		$this->limitDates($query, 'DELIVERY_DATE', $window['from'], $window['to']);

		return match ($step)
		{
			self::STEP_UNASSIGNED => $query->whereNull('DRIVER_ID')->whereNull('DELIVERY_STATUS'),
			self::STEP_AWAITING_ISSUE => $query
				->whereNotNull('DRIVER_ID')
				->where($this->awaitingIssue($changedDriverIdsByRun))
			,
			self::STEP_AWAITING_MARKS => $query->whereNotNull('ISSUE_ID')->whereNull('DELIVERY_STATUS'),
			default => throw new ArgumentException('The step is unknown', 'step'),
		};
	}

	/**
	 * The visits without a stop that are points of `unassigned`: in its window and not cancelled.
	 */
	private function stepFreeVisitsQuery(Date $today): Query
	{
		$window = self::stepWindow(self::STEP_UNASSIGNED, $today);
		$query = $this->freeVisitsQuery()->whereNull('CANCELLED_BY');
		$this->limitDates($query, 'VISIT_DATE', $window['from'], $window['to']);

		return $query;
	}

	/**
	 * A point with a driver waits for the issue while it is not issued and not marked, or while it is issued in a
	 * sheet of today whose order changed: the issue gives it again.
	 *
	 * @param array<int, list<int>> $changedDriverIdsByRun
	 */
	private function awaitingIssue(array $changedDriverIdsByRun): ConditionTree
	{
		$condition = $this->anyOf()->where(Query::filter()->whereNull('ISSUE_ID')->whereNull('DELIVERY_STATUS'));
		foreach ($changedDriverIdsByRun as $runId => $driverIds)
		{
			if ($driverIds !== [])
			{
				$condition->where(
					Query::filter()
						->whereNotNull('ISSUE_ID')
						->where('RUN_ID', $runId)
						->whereIn('DRIVER_ID', $driverIds)
					,
				);
			}
		}

		return $condition;
	}

	/**
	 * The stops of the shared runs that are points: the visit is live and on the date of the stop, or the stop is
	 * issued.
	 */
	private function pointsQuery(): Query
	{
		$onDateOrIssued = $this->anyOf()
			->whereColumn('VISIT.VISIT_DATE', 'DELIVERY_DATE')
			->whereNotNull('ISSUE_ID')
		;

		return StopTable::query()
			->registerRuntimeField(
				(new Reference('RUN', RunTable::class, Join::on('this.RUN_ID', 'ref.ID')))
					->configureJoinType(Join::TYPE_INNER)
				,
			)
			->registerRuntimeField(
				(new Reference('VISIT', VisitTable::class, Join::on('this.VISIT_ID', 'ref.ID')))
					->configureJoinType(Join::TYPE_INNER)
				,
			)
			->where('RUN.AUTHOR_ID', RunRepository::SHARED_AUTHOR_ID)
			->where($this->liveVisit('VISIT.'))
			->where($onDateOrIssued)
		;
	}

	/**
	 * The live visits without a stop on their date and not removed from it. A visit has one stop at most.
	 */
	private function freeVisitsQuery(): Query
	{
		$withoutStopOnDate = $this->anyOf()
			->whereNull('STOP.ID')
			->whereColumn('STOP.DELIVERY_DATE', '<>', 'VISIT_DATE')
		;

		return VisitTable::query()
			->registerRuntimeField(
				(new Reference('STOP', StopTable::class, Join::on('this.ID', 'ref.VISIT_ID')))
					->configureJoinType(Join::TYPE_LEFT)
				,
			)
			->registerRuntimeField(
				(new Reference(
					'EXCLUSION',
					StopExclusionTable::class,
					Join::on('this.ID', 'ref.VISIT_ID')->whereColumn('ref.DELIVERY_DATE', 'this.VISIT_DATE'),
				))
					->configureJoinType(Join::TYPE_LEFT)
				,
			)
			->where($this->liveVisit(''))
			->where($withoutStopOnDate)
			->whereNull('EXCLUSION.ID')
		;
	}

	/**
	 * A visit is live while it is active and tied to its activity in CRM: the day takes a visit without one as deleted.
	 */
	private function liveVisit(string $prefix): ConditionTree
	{
		return Query::filter()
			->where($prefix . 'STATE', VisitRepository::STATE_ACTIVE)
			->where($prefix . 'IS_ACTIVITY_DELETED', 'N')
			->whereNotNull($prefix . 'ACTIVITY_ID')
		;
	}

	/**
	 * An empty filter joining its conditions by OR: logic() is a getter and a setter at once, a chain after it loses
	 * the type of the tree.
	 */
	private function anyOf(): ConditionTree
	{
		$filter = Query::filter();
		$filter->logic(ConditionTree::LOGIC_OR);

		return $filter;
	}

	private function limitDates(Query $query, string $column, ?Date $from, ?Date $to): void
	{
		if ($from !== null)
		{
			$query->where($column, '>=', $from);
		}
		if ($to !== null)
		{
			$query->where($column, '<=', $to);
		}
	}
}
