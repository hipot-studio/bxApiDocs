<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Model\Delivery\DriverDayOffTable;

/**
 * The «does not work on this day» marks of the drivers: one row per driver and day.
 *
 * The repository neither validates nor opens a transaction: both belong to the command that writes.
 */
class DriverDayOffRepository
{
	public function mark(Date $date, int $driverId, int $userId): void
	{
		$connection = $this->connection();
		$created = new DateTime();
		$queries = $connection->getSqlHelper()->prepareMerge(
			DriverDayOffTable::getTableName(),
			['DELIVERY_DATE', 'DRIVER_ID'],
			[
				'DELIVERY_DATE' => $date,
				'DRIVER_ID' => $driverId,
				'CREATED_BY' => $userId,
				'DATE_CREATE' => $created,
			],
			['CREATED_BY' => $userId, 'DATE_CREATE' => $created],
		);

		foreach ($queries as $query)
		{
			$connection->queryExecute($query);
		}
	}

	public function unmark(Date $date, int $driverId): void
	{
		$sqlHelper = $this->connection()->getSqlHelper();

		$this->connection()->queryExecute(
			'DELETE FROM ' . DriverDayOffTable::getTableName()
			. ' WHERE DELIVERY_DATE = ' . $sqlHelper->convertToDbDate($date)
			. ' AND DRIVER_ID = ' . $driverId,
		);
	}

	/**
	 * @param int[] $driverIds all the marked drivers of the day when empty
	 * @return array<int, true>
	 */
	public function listOn(Date $date, array $driverIds = []): array
	{
		$query = DriverDayOffTable::query()
			->setSelect(['DRIVER_ID'])
			->where('DELIVERY_DATE', $date)
		;

		if ($driverIds !== [])
		{
			$query->whereIn('DRIVER_ID', array_values(array_unique(array_map('intval', $driverIds))));
		}

		$marked = [];
		foreach ($query->fetchAll() as $row)
		{
			$marked[(int)$row['DRIVER_ID']] = true;
		}

		return $marked;
	}

	/**
	 * @param int[] $driverIds all the marked drivers when empty
	 * @return array<int, list<string>> driver id => his marked dates `Y-m-d` from the date on, the date included,
	 *     in ascending order
	 */
	public function listFrom(Date $from, array $driverIds = []): array
	{
		$query = DriverDayOffTable::query()
			->setSelect(['DRIVER_ID', 'DELIVERY_DATE'])
			->where('DELIVERY_DATE', '>=', $from)
			->setOrder(['DELIVERY_DATE' => 'ASC', 'DRIVER_ID' => 'ASC'])
		;

		if ($driverIds !== [])
		{
			$query->whereIn('DRIVER_ID', array_values(array_unique(array_map('intval', $driverIds))));
		}

		$dates = [];
		foreach ($query->fetchAll() as $row)
		{
			$dates[(int)$row['DRIVER_ID']][] = $row['DELIVERY_DATE']->format('Y-m-d');
		}

		return $dates;
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}
}
