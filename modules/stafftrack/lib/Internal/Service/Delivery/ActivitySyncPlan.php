<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;

/**
 * @phpstan-import-type DeliveryActivity from DeliveryActivitySource
 * @phpstan-type SyncedStop array{
 *     id: int,
 *     runId: int,
 *     visitId: int|null,
 *     dealId: int,
 *     clientType: string,
 *     clientId: int,
 *     address: string,
 *     latitude: float|null,
 *     longitude: float|null,
 *     windowFrom: int|null,
 *     windowTo: int|null,
 *     comment: string,
 *     issueId: int|null,
 * }
 * @phpstan-type SyncPlan array{
 *     insert: list<DeliveryActivity>,
 *     refresh: list<array{stopId: int, activity: DeliveryActivity}>,
 *     moveOut: list<array{stopId: int, date: Date, activity: DeliveryActivity}>,
 *     moveIn: list<array{stopId: int, fromRunId: int, activity: DeliveryActivity}>,
 * }
 */
class ActivitySyncPlan
{
	private const COORDINATE_EPSILON = 1e-9;

	/**
	 * @param list<DeliveryActivity> $activitiesOnDate
	 * @param array<int, SyncedStop> $stopsByActivity
	 * @param array<int, DeliveryActivity> $foreignActivities
	 * @param array<int, true> $excludedOnDate
	 * @return SyncPlan
	 */
	public function plan(
		Date $date,
		int $runId,
		array $activitiesOnDate,
		array $stopsByActivity,
		array $foreignActivities,
		array $excludedOnDate = [],
	): array
	{
		$plan = ['insert' => [], 'refresh' => [], 'moveOut' => [], 'moveIn' => []];
		$stops = $this->indexByOwnActivity($stopsByActivity);
		$dateKey = $date->format('Y-m-d');

		$activityIdsOnDate = [];
		foreach ($activitiesOnDate as $activity)
		{
			$activityId = $activity['activityId'];
			$activityIdsOnDate[$activityId] = true;
			$stop = $stops[$activityId] ?? null;

			if ($stop === null)
			{
				if (!isset($excludedOnDate[$activityId]))
				{
					$plan['insert'][] = $activity;
				}

				continue;
			}

			if ($stop['issueId'] !== null)
			{
				continue;
			}

			if ($stop['runId'] !== $runId)
			{
				$plan['moveIn'][] = ['stopId' => $stop['id'], 'fromRunId' => $stop['runId'], 'activity' => $activity];
			}
			elseif (!$this->isSameSnapshot($stop, $activity))
			{
				$plan['refresh'][] = ['stopId' => $stop['id'], 'activity' => $activity];
			}
		}

		foreach ($stops as $activityId => $stop)
		{
			if (
				isset($activityIdsOnDate[$activityId])
				|| $stop['runId'] !== $runId
				|| $stop['issueId'] !== null
			)
			{
				continue;
			}

			$activity = $foreignActivities[$activityId] ?? null;
			if ($activity === null || $activity['activityId'] !== $activityId)
			{
				continue;
			}

			if ($activity['date']->format('Y-m-d') !== $dateKey)
			{
				$plan['moveOut'][] = ['stopId' => $stop['id'], 'date' => $activity['date'], 'activity' => $activity];
			}
		}

		return $plan;
	}

	/**
	 * @param array<int, SyncedStop> $stopsByActivity
	 * @return array<int, SyncedStop>
	 */
	private function indexByOwnActivity(array $stopsByActivity): array
	{
		$stops = [];
		foreach ($stopsByActivity as $stop)
		{
			$activityId = $stop['visitId'];
			if ($activityId !== null && $activityId > 0)
			{
				$stops[$activityId] = $stop;
			}
		}

		return $stops;
	}

	/**
	 * @param SyncedStop $stop
	 * @param DeliveryActivity $activity
	 */
	public function isSameSnapshot(array $stop, array $activity): bool
	{
		return $stop['dealId'] === $activity['dealId']
			&& $stop['clientType'] === $activity['clientType']
			&& $stop['clientId'] === $activity['clientId']
			&& $stop['address'] === $activity['address']
			&& $stop['windowFrom'] === $activity['windowFrom']
			&& $stop['windowTo'] === $activity['windowTo']
			&& $stop['comment'] === $activity['comment']
			&& $this->isSameCoordinate($stop['latitude'], $activity['latitude'])
			&& $this->isSameCoordinate($stop['longitude'], $activity['longitude'])
		;
	}

	private function isSameCoordinate(?float $stored, ?float $actual): bool
	{
		if ($stored === null || $actual === null)
		{
			return $stored === $actual;
		}

		return abs($stored - $actual) < self::COORDINATE_EPSILON;
	}
}
