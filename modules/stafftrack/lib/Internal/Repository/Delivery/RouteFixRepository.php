<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\ORM\Data\Result;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\StaffTrack\Internal\Model\Delivery\RouteFixTable;

/**
 * The route of a driver in a run as an issue fixed it (PRD Д-11): the base it starts from, its departure, end, way and
 * km, and whether the issue counted it by roads or by the straight line (Р33). Times are seconds from the midnight of
 * the date in the stored time zone. The fixation of a new issue of the route replaces the earlier one.
 *
 * The repository neither validates nor opens a transaction: both belong to the command that writes.
 *
 * @phpstan-type RouteFix array{
 *     baseId: ?int,
 *     start: ?int,
 *     end: int,
 *     meters: ?int,
 *     travelSeconds: int,
 *     source: string,
 *     issueId: int,
 *     mode?: string,
 *     dayTo?: ?int,
 *     timeZone?: ?string,
 * }
 */
class RouteFixRepository
{
	private const COLUMNS = [
		'DRIVER_ID', 'BASE_ID', 'START_AT', 'END_AT', 'DISTANCE_M', 'TRAVEL_SEC', 'SOURCE', 'ISSUE_ID', 'PROFILE',
		'DAY_TO', 'TIME_ZONE',
	];
	private const READ_BATCH = 1000;
	private const WRITE_CHUNK = 100;

	/**
	 * @param RouteFix $fix `source` — {@see StopRepository::PLAN_SOURCE_ROADS} or
	 *     {@see StopRepository::PLAN_SOURCE_STRAIGHT}
	 * @throws PersistenceException
	 */
	public function replace(int $runId, int $driverId, array $fix): void
	{
		$this->replaceMany($runId, [$driverId => $fix]);
	}

	/**
	 * @param array<int, RouteFix|null> $fixesByDriver Null removes the driver's prior fixation.
	 * @throws PersistenceException
	 */
	public function replaceMany(int $runId, array $fixesByDriver): void
	{
		$connection = RouteFixTable::getEntity()->getConnection();
		$tableName = RouteFixTable::getTableName();
		foreach (array_chunk(array_keys($fixesByDriver), self::WRITE_CHUNK) as $driverIds)
		{
			$connection->queryExecute(
				"DELETE FROM $tableName WHERE RUN_ID = " . $runId
				. ' AND DRIVER_ID IN (' . implode(', ', array_map('intval', $driverIds)) . ')',
			);
		}

		$records = [];
		foreach ($fixesByDriver as $driverId => $fix)
		{
			if ($fix === null)
			{
				continue;
			}

			$records[] = [
				'RUN_ID' => $runId,
				'DRIVER_ID' => $driverId,
				'BASE_ID' => $fix['baseId'],
				'START_AT' => $fix['start'],
				'END_AT' => $fix['end'],
				'DISTANCE_M' => $fix['meters'],
				'TRAVEL_SEC' => $fix['travelSeconds'],
				'SOURCE' => $fix['source'],
				'ISSUE_ID' => $fix['issueId'],
				'PROFILE' => $fix['mode'] ?? 'car',
				'DAY_TO' => $fix['dayTo'] ?? null,
				'TIME_ZONE' => $fix['timeZone'] ?? null,
			];
		}
		foreach (array_chunk($records, self::WRITE_CHUNK) as $chunk)
		{
			$this->check(RouteFixTable::addMulti($chunk, true), 'fix the routes in run ' . $runId);
		}
	}

	/**
	 * @throws PersistenceException
	 */
	public function delete(int $runId, int $driverId): void
	{
		$this->replaceMany($runId, [$driverId => null]);
	}

	/**
	 * @return array<int, RouteFix> driver id => the fixation of his route, by driver id
	 */
	public function listByRun(int $runId): array
	{
		return $this->listByRuns([$runId])[$runId] ?? [];
	}

	/**
	 * @param list<int> $runIds
	 * @return array<int, array<int, RouteFix>> route fixations by run id and driver id
	 */
	public function listByRuns(array $runIds): array
	{
		$fixes = [];
		foreach (array_chunk($runIds, self::READ_BATCH) as $batch)
		{
			$rows = RouteFixTable::query()
				->setSelect(['RUN_ID', ...self::COLUMNS])
				->whereIn('RUN_ID', $batch)
				->setOrder(['RUN_ID' => 'ASC', 'DRIVER_ID' => 'ASC'])
				->exec()
			;
			while ($row = $rows->fetch())
			{
				$fixes[(int)$row['RUN_ID']][(int)$row['DRIVER_ID']] = [
					'baseId' => $row['BASE_ID'] === null ? null : (int)$row['BASE_ID'],
					'start' => $row['START_AT'] === null ? null : (int)$row['START_AT'],
					'end' => (int)$row['END_AT'],
					'meters' => $row['DISTANCE_M'] === null ? null : (int)$row['DISTANCE_M'],
					'travelSeconds' => (int)$row['TRAVEL_SEC'],
					'source' => (string)$row['SOURCE'],
					'issueId' => (int)$row['ISSUE_ID'],
					'mode' => (string)$row['PROFILE'],
					'dayTo' => $row['DAY_TO'] === null ? null : (int)$row['DAY_TO'],
					'timeZone' => $row['TIME_ZONE'],
				];
			}
		}

		return $fixes;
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
