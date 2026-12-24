<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Model\Delivery\RouteFixTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\RunTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\StopExclusionTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\StopTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\VisitTable;

/**
 * A lean projection of day rows for the filter. The counters use their own live-visit projection.
 *
 * @phpstan-type FilterPoint array{
 *     date: string, stopId: ?int, visitId: ?int, activityId: ?int, runId: ?int,
 *     dealId: int, clientType: string, clientId: int, address: string, longitude: ?float, latitude: ?float,
 *     windowFrom: ?int, windowTo: ?int, driverId: ?int, isPinned: bool, isIssued: bool,
 *     deliveryStatus: ?string, isDeleted: bool, isCancelled: bool,
 *     planArrival?: ?int, planDeparture?: ?int, fixedDayTo?: ?int, fixedTravelMode?: ?string,
 * }
 */
class VisitFilterRepository
{
	/** @return \Generator<int, list<FilterPoint>> */
	public function eachPortion(?Date $from, ?Date $to, int $limit, bool $withRouting = false): \Generator
	{
		yield from $this->readPortions(fn (): Query => $this->stops($withRouting), 'DELIVERY_DATE', $from, $to, $limit);
		yield from $this->readPortions($this->freeVisits(...), 'VISIT_DATE', $from, $to, $limit);
	}

	/**
	 * @param \Closure(): Query $select
	 * @return \Generator<int, list<FilterPoint>>
	 */
	private function readPortions(\Closure $select, string $dateColumn, ?Date $from, ?Date $to, int $limit): \Generator
	{
		$lastDate = null;
		$lastId = 0;
		do
		{
			$query = $select()
				->setOrder([$dateColumn => 'ASC', 'ID' => 'ASC'])
				->setLimit($limit)
			;
			if ($lastDate !== null)
			{
				$remaining = Query::filter();
				$remaining->logic('or');
				$remaining->where($dateColumn, '>', $lastDate)
					->where(Query::filter()->where($dateColumn, $lastDate)->where('ID', '>', $lastId))
				;
				$query->where($dateColumn, '>=', $lastDate)->where($remaining);
			}
			elseif ($from !== null)
			{
				$query->where($dateColumn, '>=', $from);
			}
			if ($to !== null)
			{
				$query->where($dateColumn, '<=', $to);
			}

			$portion = [];
			foreach ($query->fetchAll() as $row)
			{
				$lastDate = $row[$dateColumn];
				$lastId = (int)$row['ID'];
				$portion[] = $this->point($row, $dateColumn);
			}
			if ($portion !== [])
			{
				yield $portion;
			}
		}
		while (count($portion) === $limit);
	}

	private function stops(bool $withRouting): Query
	{
		$query = StopTable::query()
			->registerRuntimeField(
				(new Reference('RUN', RunTable::class, Join::on('this.RUN_ID', 'ref.ID')))
					->configureJoinType(Join::TYPE_INNER),
			)
			->registerRuntimeField(new Reference(
				'VISIT',
				VisitTable::class,
				Join::on('this.VISIT_ID', 'ref.ID')->where('ref.STATE', VisitRepository::STATE_ACTIVE),
			))
			->where('RUN.AUTHOR_ID', RunRepository::SHARED_AUTHOR_ID)
			->setSelect([
				'ID', 'DELIVERY_DATE', 'RUN_ID', 'ADDRESS', 'LATITUDE', 'LONGITUDE',
				'WINDOW_FROM', 'WINDOW_TO', 'DRIVER_ID', 'IS_PINNED', 'ISSUE_ID', 'DELIVERY_STATUS',
				'DEAL_ID', 'CLIENT_TYPE', 'CLIENT_ID', 'VISIT_ID',
				'VISIT_DEAL_ID' => 'VISIT.DEAL_ID', 'VISIT_CLIENT_TYPE' => 'VISIT.CLIENT_TYPE',
				'VISIT_CLIENT_ID' => 'VISIT.CLIENT_ID', 'VISIT_ACTIVITY_ID' => 'VISIT.ACTIVITY_ID',
				'VISIT_CANCELLED_BY' => 'VISIT.CANCELLED_BY', 'VISIT_IS_ACTIVITY_DELETED' => 'VISIT.IS_ACTIVITY_DELETED',
			])
		;

		if ($withRouting)
		{
			$query->registerRuntimeField(
				(new Reference(
					'ROUTE_FIX',
					RouteFixTable::class,
					Join::on('this.RUN_ID', 'ref.RUN_ID')->whereColumn('this.DRIVER_ID', 'ref.DRIVER_ID'),
				))->configureJoinType(Join::TYPE_LEFT),
			)
				->addSelect('PLAN_ARRIVAL')
				->addSelect('PLAN_DEPARTURE')
				->addSelect('ROUTE_FIX.DAY_TO', 'FIXED_DAY_TO')
				->addSelect('ROUTE_FIX.PROFILE', 'FIXED_TRAVEL_MODE')
			;
		}

		return $query;
	}

	private function freeVisits(): Query
	{
		return VisitTable::query()
			->registerRuntimeField(new Reference(
				'STOP',
				StopTable::class,
				Join::on('this.ID', 'ref.VISIT_ID')->whereColumn('ref.DELIVERY_DATE', 'this.VISIT_DATE'),
			))
			->registerRuntimeField(new Reference(
				'EXCLUSION',
				StopExclusionTable::class,
				Join::on('this.ID', 'ref.VISIT_ID')->whereColumn('ref.DELIVERY_DATE', 'this.VISIT_DATE'),
			))
			->where('STATE', VisitRepository::STATE_ACTIVE)
			->whereNull('STOP.ID')
			->whereNull('EXCLUSION.ID')
			->setSelect([
				'ID', 'VISIT_DATE', 'DEAL_ID', 'CLIENT_TYPE', 'CLIENT_ID', 'ADDRESS', 'LATITUDE', 'LONGITUDE',
				'WINDOW_FROM', 'WINDOW_TO', 'VISIT_ACTIVITY_ID' => 'ACTIVITY_ID',
				'VISIT_CANCELLED_BY' => 'CANCELLED_BY', 'VISIT_IS_ACTIVITY_DELETED' => 'IS_ACTIVITY_DELETED',
			])
		;
	}

	/** @return FilterPoint */
	private function point(array $row, string $dateColumn): array
	{
		$isStop = $dateColumn === 'DELIVERY_DATE';
		$visitId = $isStop ? $this->nullableInt($row['VISIT_ID']) : (int)$row['ID'];
		$activityId = $this->nullableInt($row['VISIT_ACTIVITY_ID']);

		$point = [
			'date' => $row[$dateColumn]->format('Y-m-d'),
			'stopId' => $isStop ? (int)$row['ID'] : null,
			'visitId' => $visitId,
			'activityId' => $activityId,
			'runId' => $this->nullableInt($row['RUN_ID'] ?? null),
			'dealId' => (int)($row['VISIT_DEAL_ID'] ?? $row['DEAL_ID']),
			'clientType' => (string)($row['VISIT_CLIENT_TYPE'] ?? $row['CLIENT_TYPE']),
			'clientId' => (int)($row['VISIT_CLIENT_ID'] ?? $row['CLIENT_ID']),
			'address' => (string)$row['ADDRESS'],
			'latitude' => $row['LATITUDE'] === null ? null : (float)$row['LATITUDE'],
			'longitude' => $row['LONGITUDE'] === null ? null : (float)$row['LONGITUDE'],
			'windowFrom' => $this->nullableInt($row['WINDOW_FROM']),
			'windowTo' => $this->nullableInt($row['WINDOW_TO']),
			'driverId' => $this->nullableInt($row['DRIVER_ID'] ?? null),
			'isPinned' => (bool)($row['IS_PINNED'] ?? false),
			'isIssued' => ($row['ISSUE_ID'] ?? null) !== null,
			'deliveryStatus' => $row['DELIVERY_STATUS'] ?? null,
			'isDeleted' => $visitId !== null && ($activityId === null || $row['VISIT_IS_ACTIVITY_DELETED'] === 'Y'),
			'isCancelled' => $row['VISIT_CANCELLED_BY'] !== null,
		];

		if (array_key_exists('PLAN_DEPARTURE', $row))
		{
			$point += [
				'planArrival' => $this->nullableInt($row['PLAN_ARRIVAL']),
				'planDeparture' => $this->nullableInt($row['PLAN_DEPARTURE']),
				'fixedDayTo' => $this->nullableInt($row['FIXED_DAY_TO']),
				'fixedTravelMode' => isset($row['FIXED_TRAVEL_MODE']) ? (string)$row['FIXED_TRAVEL_MODE'] : null,
			];
		}

		return $point;
	}

	private function nullableInt(mixed $value): ?int
	{
		return $value === null ? null : (int)$value;
	}
}
