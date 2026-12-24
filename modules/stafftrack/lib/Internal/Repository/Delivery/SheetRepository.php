<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Model\Delivery\SheetTable;

/**
 * The prints of the route sheets of the drivers: one row per driver of a set of runs, which the last print overwrites.
 * The row keeps the latest issue among the stops that went to print, so an issue after it tells the paper is out of
 * date.
 *
 * The repository neither validates nor opens a transaction: both belong to the command that writes.
 *
 * @phpstan-type PrintedSheet array{issueId: int, printedAt: DateTime, leftAt: ?DateTime}
 */
class SheetRepository
{
	public function save(int $runId, int $driverId, int $issueId, int $userId, DateTime $at): void
	{
		$printFields = [
			'ISSUE_ID' => $issueId,
			'PRINTED_BY' => $userId,
			'PRINTED_AT' => $at,
		];

		$connection = $this->connection();
		$queries = $connection->getSqlHelper()->prepareMerge(
			SheetTable::getTableName(),
			['RUN_ID', 'DRIVER_ID'],
			['RUN_ID' => $runId, 'DRIVER_ID' => $driverId] + $printFields,
			$printFields,
		);

		foreach ($queries as $query)
		{
			$connection->queryExecute($query);
		}
	}

	/**
	 * Marks the sheets of the drivers as left. A driver without a printed sheet gets none: the print is what
	 * creates the row.
	 *
	 * @param int[] $driverIds
	 */
	public function markLeft(int $runId, array $driverIds, DateTime $at): void
	{
		$driverIds = array_values(array_unique(array_map('intval', $driverIds)));
		if ($driverIds === [])
		{
			return;
		}

		$connection = $this->connection();
		$connection->queryExecute(
			'UPDATE ' . SheetTable::getTableName()
			. ' SET LEFT_AT = ' . $connection->getSqlHelper()->convertToDbDateTime($at)
			. ' WHERE RUN_ID = ' . $runId
			. ' AND DRIVER_ID IN (' . implode(', ', $driverIds) . ')',
		);
	}

	/**
	 * @return array<int, PrintedSheet> by driver
	 */
	public function listByRun(int $runId): array
	{
		$rows = SheetTable::query()
			->setSelect(['DRIVER_ID', 'ISSUE_ID', 'PRINTED_AT', 'LEFT_AT'])
			->where('RUN_ID', $runId)
			->fetchAll()
		;

		$sheets = [];
		foreach ($rows as $row)
		{
			$sheets[(int)$row['DRIVER_ID']] = [
				'issueId' => (int)$row['ISSUE_ID'],
				'printedAt' => $row['PRINTED_AT'],
				'leftAt' => $row['LEFT_AT'],
			];
		}

		return $sheets;
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}
}
