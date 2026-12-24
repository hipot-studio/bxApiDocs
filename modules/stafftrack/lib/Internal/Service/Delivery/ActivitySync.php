<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopExclusionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;

/**
 * @phpstan-import-type DeliveryActivity from DeliveryActivitySource
 * @phpstan-import-type SyncPlan from ActivitySyncPlan
 * @phpstan-type SelectedMove array{stopId: int, driverId: int, fromDate: Date, activity: DeliveryActivity}
 */
class ActivitySync
{
	public const REASON_ADDRESS_NOT_FOUND = 'address_not_found';

	public function __construct(
		private readonly DeliveryActivitySource $source,
		private readonly RunRepository $runs,
		private readonly StopRepository $stops,
		private readonly StopExclusionRepository $exclusions,
	)
	{
	}

	public function sync(int $runId, Date $date): bool
	{
		$synced = true;

		if ($this->lockRuns($runId))
		{
			$this->useMasterOnly(true);
			try
			{
				$plan = $this->plan($runId, $date);
				$this->applyOnDate($runId, $date, $plan);
			}
			finally
			{
				$this->useMasterOnly(false);
				$this->unlockRuns($runId);
			}
		}
		else
		{
			$synced = false;
			$plan = $this->plan($runId, $date);
		}

		foreach ($plan['moveOut'] as $move)
		{
			$synced = $this->moveOut($move['stopId'], $runId, $date, $move['activity']) && $synced;
		}

		return $synced;
	}

	/**
	 * Reconciles selected stops after releasing the source run lock.
	 *
	 * @param list<SelectedMove> $moves
	 */
	public function moveSelectedStops(int $runId, array $moves): bool
	{
		$synced = true;
		foreach ($moves as $move)
		{
			$synced = $this->moveOut(
				$move['stopId'],
				$runId,
				$move['fromDate'],
				$move['activity'],
				$move['driverId'],
			) && $synced;
		}

		return $synced;
	}

	/**
	 * Refreshes only selected driverless stops that are still on this date. Date changes are left to the regular sync.
	 *
	 * @param non-empty-list<int> $stopIds
	 * @return bool|null false when the run is busy; null when none of the selected stops belongs to it
	 */
	public function syncSelectedStops(int $runId, Date $date, array $stopIds): ?bool
	{
		if (!$this->lockRuns($runId))
		{
			return false;
		}

		$this->useMasterOnly(true);
		try
		{
			$selected = array_intersect_key(
				array_column($this->stops->listByRun($runId), null, 'id'),
				array_fill_keys($stopIds, true),
			);
			if ($selected === [])
			{
				return null;
			}

			$stopsByActivity = [];
			foreach ($selected as $stop)
			{
				if (
					$stop['visitId'] !== null
					&& $stop['driverId'] === null
					&& $stop['issueId'] === null
					&& !$stop['isPinned']
				)
				{
					$stopsByActivity[$stop['visitId']] = $stop;
				}
			}

			if ($stopsByActivity !== [])
			{
				$activitiesOnDate = array_values(array_filter(
					$this->source->getByIds(array_keys($stopsByActivity)),
					static fn (array $activity): bool => !($activity['isCancelled'] ?? false)
						&& !($activity['isActivityDeleted'] ?? false)
						&& $activity['date']->format('Y-m-d') === $date->format('Y-m-d'),
				));
				$plan = (new ActivitySyncPlan())->plan($date, $runId, $activitiesOnDate, $stopsByActivity, []);
				$refreshed = false;
				foreach ($plan['refresh'] as $refresh)
				{
					$refreshed = $this->stops->refreshUnassignedSnapshot(
						$refresh['stopId'],
						$runId,
						$refresh['activity'],
					) || $refreshed;
				}

				if ($refreshed)
				{
					RunChangeNotifier::getInstance()->addDates($date);
				}
			}
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->unlockRuns($runId);
		}

		return true;
	}

	/**
	 * Puts the stop of one activity on its date under the lock of the shared runs of that date. The caller read the
	 * activity before the lock, so it is read again under it: CRM may have cancelled or deleted it, or its date may
	 * have changed, while the runs were awaited. An activity the source no longer gives gets no stop, and its unissued
	 * stop in these runs goes. An activity on another date is left to the sync of that date: whoever changed the date
	 * syncs it there, and the opening of that date puts it there otherwise.
	 *
	 * @param DeliveryActivity $activity the activity as the caller read it; its date gives the runs to lock
	 * @return bool false when the runs are held by another operation or the date of the activity changed meanwhile:
	 *     nothing is changed then
	 */
	public function syncActivity(array $activity): bool
	{
		$activityId = $activity['activityId'];
		$date = $activity['date'];
		$runId = $this->runs->findOrCreateShared($date);
		if ($runId === null || !$this->lockRuns($runId))
		{
			return false;
		}

		$this->useMasterOnly(true);
		try
		{
			$heldActivity = $this->source->getByIds([$activityId])[$activityId] ?? null;
			if ($heldActivity === null)
			{
				$this->removeStopOfGoneActivity($activityId, $runId);

				return true;
			}

			if ($heldActivity['date']->format('Y-m-d') !== $date->format('Y-m-d'))
			{
				return false;
			}

			$plan = (new ActivitySyncPlan())->plan(
				$date,
				$runId,
				[$heldActivity],
				$this->stops->listByActivityIds([$activityId]),
				[],
				$this->exclusions->activityIdsOn($date, [$activityId]),
			);
			$this->applyOnDate($runId, $date, $plan);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->unlockRuns($runId);
		}

		return true;
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runs->lock($runId);
	}

	protected function unlockRuns(int $runId): void
	{
		$this->runs->unlock($runId);
	}

	/**
	 * @return SyncPlan
	 */
	private function plan(int $runId, Date $date): array
	{
		$activitiesOnDate = $this->source->listOnDate($date);

		$stopsByActivity = $this->stops->listByActivityIds(array_column($activitiesOnDate, 'activityId'));
		foreach ($this->stops->listByRun($runId) as $stop)
		{
			if ($stop['visitId'] !== null)
			{
				$stopsByActivity[$stop['visitId']] = $stop;
			}
		}

		$foreignIds = array_diff(
			array_keys($stopsByActivity),
			array_column($activitiesOnDate, 'activityId'),
		);
		$foreignActivities = $foreignIds === [] ? [] : $this->source->getByIds(array_values($foreignIds));

		return (new ActivitySyncPlan())->plan(
			$date,
			$runId,
			$activitiesOnDate,
			$stopsByActivity,
			$foreignActivities,
			$this->exclusions->activityIdsOn($date),
		);
	}

	/**
	 * @param SyncPlan $plan
	 */
	private function applyOnDate(int $runId, Date $date, array $plan): void
	{
		$changedDates = [];
		if ($plan['insert'] !== [] || $plan['refresh'] !== [] || $plan['moveIn'] !== [])
		{
			$changedDates[] = $date;
		}

		foreach ($plan['insert'] as $activity)
		{
			$this->insert($runId, $activity);
		}

		foreach ($plan['refresh'] as $refresh)
		{
			$this->stops->refreshSnapshot($refresh['stopId'], $refresh['activity']);
		}

		$movedFromRunIds = [];
		foreach ($plan['moveIn'] as $move)
		{
			if ($this->stops->moveActivityStop($move['stopId'], $move['fromRunId'], $runId, $move['activity']))
			{
				$movedFromRunIds[] = $move['fromRunId'];
			}
		}

		if ($movedFromRunIds !== [])
		{
			array_push($changedDates, ...array_values($this->runs->datesByIds($movedFromRunIds)));
		}

		RunChangeNotifier::getInstance()->addDates(...$changedDates);
	}

	/**
	 * An unissued stop of a cancelled or deleted activity leaves the held runs, as its release would take it: no sync
	 * touches it later. An issued stop stays with its driver. The deletion holds only while the stop stays an unissued
	 * one of these runs: their lock does not keep a stop that operations of other runs take; such a stop is left to
	 * them.
	 */
	private function removeStopOfGoneActivity(int $activityId, int $runId): void
	{
		$stop = $this->stops->listByActivityIds([$activityId])[$activityId] ?? null;
		if ($stop !== null && $stop['runId'] === $runId && $stop['issueId'] === null)
		{
			$this->stops->deleteIf($stop['id'], $runId);
		}
	}

	/**
	 * @param DeliveryActivity $activity
	 */
	private function insert(int $runId, array $activity): void
	{
		$hasCoordinates = $activity['latitude'] !== null && $activity['longitude'] !== null;

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->stops->addFromActivity(
				$runId,
				$activity,
				$hasCoordinates ? null : self::REASON_ADDRESS_NOT_FOUND,
			);
			$this->exclusions->deleteByActivity($activity['activityId']);
			$connection->commitTransaction();
		}
		catch (SqlQueryException $exception)
		{
			$connection->rollbackTransaction();
			if ($this->stops->listByActivityIds([$activity['activityId']]) === [])
			{
				throw $exception;
			}
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	/**
	 * @param DeliveryActivity $activity
	 */
	private function moveOut(
		int $stopId,
		int $fromRunId,
		Date $fromDate,
		array $activity,
		?int $expectedDriverId = null,
	): bool
	{
		$targetRunId = $this->runs->findOrCreateShared($activity['date']);
		if ($targetRunId === null || !$this->lockRuns($targetRunId))
		{
			return false;
		}

		try
		{
			$isMoved = $this->stops->moveActivityStop($stopId, $fromRunId, $targetRunId, $activity, $expectedDriverId);
		}
		finally
		{
			$this->unlockRuns($targetRunId);
		}

		if ($isMoved)
		{
			RunChangeNotifier::getInstance()->addDates($fromDate, $activity['date']);
		}

		return true;
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
