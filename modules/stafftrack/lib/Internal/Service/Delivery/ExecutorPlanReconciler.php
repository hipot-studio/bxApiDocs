<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorPlanRevisionRepository;

/** @phpstan-import-type Snapshot from ExecutorPlanRevisionRepository */
final class ExecutorPlanReconciler
{
	private const SCAN_LIMIT = 100;
	private const BATCH_SIZE = 25;
	private const RESCAN_INTERVAL_SECONDS = 300;

	public function __construct(private readonly ExecutorPlanPublisher $publisher = new ExecutorPlanPublisher())
	{
	}

	/** @return Snapshot|null */
	public function current(int $actorId, Date $date): ?array
	{
		return (new ExecutorPlanRevisionRepository())->current($actorId, $date);
	}

	/** @return Snapshot|null */
	public function reconcile(int $actorId, Date $date): ?array
	{
		return $this->reconcileBatch([$actorId], $date)[$actorId] ?? null;
	}

	/**
	 * @param list<int> $actorIds
	 * @return array<int, Snapshot>
	 */
	private function reconcileBatch(array $actorIds, Date $date): array
	{
		$connection = Application::getConnection();
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$connection->startTransaction();
			try
			{
				$snapshots = $this->publisher->publishBatch($actorIds, $date);
				$connection->commitTransaction();

				return $snapshots;
			}
			catch (\Throwable $error)
			{
				$connection->rollbackTransaction();

				throw $error;
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function onTrackedPlan(int $actorId, Date $date): ?int
	{
		$day = $date->format('Y-m-d');
		$today = $this->publisher->calendar()->today();
		if ($day < $today)
		{
			return null;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			if ($this->current($actorId, $date) === null)
			{
				return null;
			}

			$snapshot = $this->reconcile($actorId, $date);

			return $day === $today ? ($snapshot['effectId'] ?? null) : null;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/** @return list<int> */
	public function onDates(Date ...$dates): array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$revisions = new ExecutorPlanRevisionRepository();
			$at = DateTime::createFromTimestamp($this->publisher->calendar()->timestamp());
			$today = $this->publisher->calendar()->today();
			$dueBefore = $dates === []
				? DateTime::createFromTimestamp($at->getTimestamp() - self::RESCAN_INTERVAL_SECONDS)
				: null
			;
			$tracked = $revisions->tracked(new Date($today, 'Y-m-d'), array_values($dates), self::SCAN_LIMIT, $dueBefore);
			$byDate = [];
			foreach ($tracked as $plan)
			{
				$byDate[$plan['date']->format('Y-m-d')][$plan['actorId']] = $plan['id'];
			}

			$dueToday = [];
			foreach ($byDate as $day => $planIds)
			{
				$date = new Date($day, 'Y-m-d');
				foreach (array_chunk($planIds, self::BATCH_SIZE, true) as $batch)
				{
					$snapshots = $this->reconcileTrackedBatch($batch, $date);
					$revisions->markScanned(array_values(array_diff_key($batch, $snapshots)), $at);
					if ($day === $today)
					{
						array_push($dueToday, ...array_column($snapshots, 'effectId'));
					}
				}
			}

			return $dueToday;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * @param array<int, int> $planIds Revision row IDs keyed by executor ID.
	 * @return array<int, Snapshot>
	 */
	private function reconcileTrackedBatch(array $planIds, Date $date): array
	{
		if (count($planIds) > 1)
		{
			try
			{
				return $this->reconcileBatch(array_keys($planIds), $date);
			}
			catch (\Throwable $exception)
			{
				ExecutorEffectLog::failure('plans:' . $date->format('Y-m-d'), $exception::class);
			}
		}

		$snapshots = [];
		foreach ($planIds as $actorId => $id)
		{
			try
			{
				$snapshot = $this->reconcile($actorId, $date);
				if ($snapshot !== null)
				{
					$snapshots[$actorId] = $snapshot;
				}
			}
			catch (\Throwable $exception)
			{
				ExecutorEffectLog::failure('plan:' . $id, $exception::class);
			}
		}

		return $snapshots;
	}
}
