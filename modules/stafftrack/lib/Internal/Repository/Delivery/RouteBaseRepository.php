<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\ORM\Data\Result;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Model\Delivery\RouteBaseTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\RunTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\StopTable;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\BaseMode;

/**
 * The bases of an issued route as they were at the issue: the start, the gates before a stop and the finish of a
 * driver in a run. The snapshot of a new issue replaces the earlier one.
 *
 * The repository neither validates nor opens a transaction: both belong to the command that writes.
 *
 * @phpstan-type RouteBaseRow array{
 *     kind: 'start'|'gate'|'finish',
 *     sort: int,
 *     beforeStopId: ?int,
 *     baseId: int,
 *     mode: BaseMode,
 *     title: string,
 *     address: ?string,
 *     latitude: float,
 *     longitude: float,
 *     planAt: ?int,
 * }
 */
class RouteBaseRepository
{
	private const COLUMNS = [
		'RUN_ID', 'DRIVER_ID', 'KIND', 'SORT', 'BEFORE_STOP_ID', 'BASE_ID', 'MODE', 'TITLE', 'ADDRESS', 'LATITUDE',
		'LONGITUDE', 'PLAN_AT',
	];
	private const READ_CHUNK = 500;
	private const WRITE_CHUNK = 100;

	/**
	 * @param list<RouteBaseRow> $rows
	 * @throws PersistenceException
	 */
	public function replace(int $runId, int $driverId, int $issueId, array $rows): void
	{
		$this->replaceMany($runId, $issueId, [$driverId => $rows]);
	}

	/**
	 * @param array<int, list<RouteBaseRow>> $rowsByDriver
	 * @throws PersistenceException
	 */
	public function replaceMany(int $runId, int $issueId, array $rowsByDriver): void
	{
		$connection = RouteBaseTable::getEntity()->getConnection();
		$tableName = RouteBaseTable::getTableName();
		foreach (array_chunk(array_keys($rowsByDriver), self::WRITE_CHUNK) as $driverIds)
		{
			$connection->queryExecute(
				"DELETE FROM $tableName WHERE RUN_ID = " . $runId
				. ' AND DRIVER_ID IN (' . implode(', ', array_map('intval', $driverIds)) . ')',
			);
		}

		$records = [];
		foreach ($rowsByDriver as $driverId => $rows)
		{
			foreach ($rows as $row)
			{
				$records[] = [
					'RUN_ID' => $runId,
					'DRIVER_ID' => $driverId,
					'ISSUE_ID' => $issueId,
					'KIND' => $row['kind'],
					'SORT' => $row['sort'],
					'BEFORE_STOP_ID' => $row['beforeStopId'],
					'BASE_ID' => $row['baseId'],
					'MODE' => $row['mode']->value,
					'TITLE' => $row['title'],
					'ADDRESS' => $row['address'],
					'LATITUDE' => $row['latitude'],
					'LONGITUDE' => $row['longitude'],
					'PLAN_AT' => $row['planAt'],
				];
			}
		}
		foreach (array_chunk($records, self::WRITE_CHUNK) as $chunk)
		{
			$this->check(RouteBaseTable::addMulti($chunk, true), 'add bases to the routes');
		}
	}

	/**
	 * @return list<RouteBaseRow> by SORT
	 */
	public function listByRunDriver(int $runId, int $driverId): array
	{
		$rows = RouteBaseTable::query()
			->setSelect(self::COLUMNS)
			->where('RUN_ID', $runId)
			->where('DRIVER_ID', $driverId)
			->setOrder(['SORT' => 'ASC', 'ID' => 'ASC'])
			->fetchAll()
		;

		return array_values(array_map($this->present(...), $rows));
	}

	/**
	 * @param list<int> $runIds
	 * @return array<int, array<int, list<RouteBaseRow>>> run id => driver id => rows by SORT
	 */
	public function listByRuns(array $runIds): array
	{
		$byRun = [];
		foreach (array_chunk(array_values(array_unique(array_map('intval', $runIds))), self::READ_CHUNK) as $chunk)
		{
			$rows = RouteBaseTable::query()
				->setSelect(self::COLUMNS)
				->whereIn('RUN_ID', $chunk)
				->setOrder(['RUN_ID' => 'ASC', 'DRIVER_ID' => 'ASC', 'SORT' => 'ASC', 'ID' => 'ASC'])
				->exec()
			;
			while ($row = $rows->fetch())
			{
				$byRun[(int)$row['RUN_ID']][(int)$row['DRIVER_ID']][] = $this->present($row);
			}
		}

		return $byRun;
	}

	/**
	 * The routes of the base that are still open: a pair of a run and a driver with a row of the base, on the date
	 * or later, whose driver has at least one issued stop on the date of the run.
	 */
	public function countOpenRoutes(int $baseId, Date $from): int
	{
		return RouteBaseTable::query()
			->registerRuntimeField(
				(new Reference('RUN', RunTable::class, Join::on('this.RUN_ID', 'ref.ID')))
					->configureJoinType(Join::TYPE_INNER),
			)
			->registerRuntimeField(
				(new Reference('ISSUED_STOP', StopTable::class, Join::on('this.DRIVER_ID', 'ref.DRIVER_ID')))
					->configureJoinType(Join::TYPE_INNER),
			)
			->setSelect(['RUN_ID', 'DRIVER_ID'])
			->where('BASE_ID', $baseId)
			->where('RUN.RUN_DATE', '>=', $from)
			->whereColumn('ISSUED_STOP.DELIVERY_DATE', 'RUN.RUN_DATE')
			->whereNotNull('ISSUED_STOP.ISSUE_ID')
			->setGroup(['RUN_ID', 'DRIVER_ID'])
			->exec()
			->getSelectedRowsCount()
		;
	}

	/**
	 * @return RouteBaseRow
	 */
	private function present(array $row): array
	{
		return [
			'kind' => match ((string)$row['KIND'])
			{
				'gate' => 'gate',
				'finish' => 'finish',
				default => 'start',
			},
			'sort' => (int)$row['SORT'],
			'beforeStopId' => $row['BEFORE_STOP_ID'] === null ? null : (int)$row['BEFORE_STOP_ID'],
			'baseId' => (int)$row['BASE_ID'],
			'mode' => BaseMode::tryFrom((string)$row['MODE']) ?? BaseMode::Start,
			'title' => (string)$row['TITLE'],
			'address' => $row['ADDRESS'] === null ? null : (string)$row['ADDRESS'],
			'latitude' => (float)$row['LATITUDE'],
			'longitude' => (float)$row['LONGITUDE'],
			'planAt' => $row['PLAN_AT'] === null ? null : (int)$row['PLAN_AT'],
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
