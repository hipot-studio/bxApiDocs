<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

/**
 * @phpstan-type CountedStop array{visitId: int|null, driverId: int|null, issued: bool}
 */
class PointCount
{
	/**
	 * @param list<int> $activityIdsOnDate
	 * @param list<CountedStop> $stopsOfDate
	 * @param list<int> $deletedActivityIds
	 * @param list<int> $excludedActivityIds
	 * @param array<int, bool> $inactiveUnassignedActivityIds
	 * @return array{points: int, unassigned: int}
	 */
	public function count(
		array $activityIdsOnDate,
		array $stopsOfDate,
		array $deletedActivityIds,
		array $excludedActivityIds = [],
		array $inactiveUnassignedActivityIds = [],
	): array
	{
		$summary = $this->summarize(
			$activityIdsOnDate,
			$stopsOfDate,
			$deletedActivityIds,
			$excludedActivityIds,
			$inactiveUnassignedActivityIds,
		);

		return ['points' => $summary['points'], 'unassigned' => $summary['unassigned']];
	}

	/**
	 * @param list<int> $activityIdsOnDate
	 * @param list<CountedStop> $stopsOfDate
	 * @param list<int> $deletedActivityIds
	 * @param list<int> $excludedActivityIds
	 * @param array<int, bool> $inactiveUnassignedActivityIds
	 * @return array{points: int, unassigned: int, unissued: int, driverIds: list<int>}
	 */
	public function summarize(
		array $activityIdsOnDate,
		array $stopsOfDate,
		array $deletedActivityIds,
		array $excludedActivityIds = [],
		array $inactiveUnassignedActivityIds = [],
	): array
	{
		$deleted = array_fill_keys($deletedActivityIds, true);
		$excluded = array_fill_keys($excludedActivityIds, true);

		$stops = [];
		foreach ($stopsOfDate as $stop)
		{
			$activityId = $stop['visitId'];
			if ($activityId !== null && $activityId > 0)
			{
				$stops[$activityId] = $stop;
			}
		}

		$points = [];
		foreach ($activityIdsOnDate as $activityId)
		{
			$stop = $stops[$activityId] ?? null;
			if (
				isset($deleted[$activityId])
				|| ($stop === null && isset($excluded[$activityId]))
				|| (
					($inactiveUnassignedActivityIds[$activityId] ?? false)
					&& $stop !== null
					&& $stop['driverId'] === null
					&& !$stop['issued']
				)
			)
			{
				continue;
			}

			$points[$activityId] = $stop;
		}

		foreach ($stops as $activityId => $stop)
		{
			if ($stop['issued'] && !array_key_exists($activityId, $points) && !isset($deleted[$activityId]))
			{
				$points[$activityId] = $stop;
			}
		}

		$unassigned = 0;
		$unissued = 0;
		$driverIds = [];
		foreach ($points as $stop)
		{
			if ($stop === null || !$stop['issued'])
			{
				$unissued++;
			}

			if ($stop === null || ($stop['driverId'] ?? 0) <= 0)
			{
				$unassigned++;
			}
			else
			{
				$driverIds[$stop['driverId']] = true;
			}
		}

		return [
			'points' => count($points),
			'unassigned' => $unassigned,
			'unissued' => $unissued,
			'driverIds' => array_keys($driverIds),
		];
	}
}
