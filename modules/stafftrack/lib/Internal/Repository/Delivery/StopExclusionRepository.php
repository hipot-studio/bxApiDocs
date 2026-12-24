<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Model\Delivery\StopExclusionTable;

class StopExclusionRepository
{
	public function exclude(int $activityId, Date $date, int $userId): void
	{
		$connection = $this->connection();
		$created = new DateTime();
		$queries = $connection->getSqlHelper()->prepareMerge(
			StopExclusionTable::getTableName(),
			['VISIT_ID'],
			[
				'VISIT_ID' => $activityId,
				'DELIVERY_DATE' => $date,
				'CREATED_BY' => $userId,
				'DATE_CREATE' => $created,
			],
			['DELIVERY_DATE' => $date, 'CREATED_BY' => $userId, 'DATE_CREATE' => $created],
		);

		foreach ($queries as $query)
		{
			$connection->queryExecute($query);
		}
	}

	/**
	 * @param int[]|null $activityIds
	 * @return array<int, true>
	 */
	public function activityIdsOn(Date $date, ?array $activityIds = null): array
	{
		$query = StopExclusionTable::query()
			->setSelect(['VISIT_ID'])
			->where('DELIVERY_DATE', $date)
		;

		if ($activityIds !== null)
		{
			$activityIds = array_values(array_unique(array_map('intval', $activityIds)));
			if ($activityIds === [])
			{
				return [];
			}

			$query->whereIn('VISIT_ID', $activityIds);
		}

		$ids = [];
		foreach ($query->fetchAll() as $row)
		{
			$ids[(int)$row['VISIT_ID']] = true;
		}

		return $ids;
	}

	/**
	 * @return array<string, list<int>>
	 */
	public function listFrom(Date $from): array
	{
		$rows = StopExclusionTable::query()
			->setSelect(['VISIT_ID', 'DELIVERY_DATE'])
			->where('DELIVERY_DATE', '>=', $from)
			->setOrder(['DELIVERY_DATE' => 'ASC', 'VISIT_ID' => 'ASC'])
			->fetchAll()
		;

		$byDate = [];
		foreach ($rows as $row)
		{
			$byDate[$row['DELIVERY_DATE']->format('Y-m-d')][] = (int)$row['VISIT_ID'];
		}

		return $byDate;
	}

	/**
	 * @param int[] $ids
	 * @return array<int, array{date: Date, createdBy: int}>
	 */
	public function getByActivityIds(array $ids): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		if ($ids === [])
		{
			return [];
		}

		$rows = StopExclusionTable::query()
			->setSelect(['VISIT_ID', 'DELIVERY_DATE', 'CREATED_BY'])
			->whereIn('VISIT_ID', $ids)
			->fetchAll()
		;

		$exclusions = [];
		foreach ($rows as $row)
		{
			$exclusions[(int)$row['VISIT_ID']] = [
				'date' => $row['DELIVERY_DATE'],
				'createdBy' => (int)$row['CREATED_BY'],
			];
		}

		return $exclusions;
	}

	public function deleteByActivity(int $activityId): void
	{
		$this->connection()->queryExecute(
			'DELETE FROM ' . StopExclusionTable::getTableName() . ' WHERE VISIT_ID = ' . $activityId,
		);
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}
}
