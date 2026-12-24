<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopExclusionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ActivitySync;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;

/**
 * Takes an activity CRM cancelled or deleted off the dates. An issued stop stays.
 *
 * The cancel or the deletion of the activity itself is passed as a change that goes together with the release.
 * A sync puts the stop of a live activity on its date under the lock of the shared runs of that date
 * ({@see ActivitySync}), so the stop is removed and the change is made under that lock in one transaction: a sync
 * either runs before and its stop goes, or runs after and no longer finds the activity live. A stop still in the
 * runs of another date requires a second lock on a separate connection for MySQL 5.6.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type StoredVisit from VisitRepository
 */
class ReleaseActivity
{
	/** The releases of an activity whose date keeps changing under them before the refusal. */
	private const RELEASE_ATTEMPTS = 3;

	private readonly StopRepository $stopRepository;
	private readonly StopExclusionRepository $exclusionRepository;
	private readonly RunRepository $runRepository;
	private readonly VisitRepository $visitRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->stopRepository = new StopRepository();
		$this->exclusionRepository = new StopExclusionRepository();
		$this->runRepository = new RunRepository();
		$this->visitRepository = new VisitRepository();
	}

	/**
	 * @param (\Closure(): void)|null $whileHeld the change to make with the release
	 * @param (\Closure(?StoredStop, ?StoredVisit): ((\Closure(): void)|null))|null $prepareRelease
	 *     Returning null leaves the activity and stop in place.
	 * @param (\Closure(?StoredVisit): bool)|null $whileRetained changes a visit whose stop must stay in the run.
	 * @return Result data `runId` — the runs the stop was removed from, null if no stop was removed
	 */
	public function execute(
		int $activityId,
		?\Closure $whileHeld = null,
		bool $keepAssigned = true,
		?\Closure $prepareRelease = null,
		?\Closure $whileRetained = null,
	): Result
	{
		if ($prepareRelease === null && $whileHeld !== null)
		{
			$prepareRelease = static fn (): \Closure => $whileHeld;
		}

		if ($prepareRelease !== null)
		{
			return $this->releaseWith($activityId, $prepareRelease, $keepAssigned, $whileRetained);
		}

		$this->exclusionRepository->deleteByActivity($activityId);

		$stop = $this->stopRepository->listByActivityIds([$activityId])[$activityId] ?? null;
		if ($stop === null)
		{
			return (new Result())->setData(['runId' => null]);
		}

		$result = $this->removeStop()->execute($stop['id'], isExcluded: false);
		if ($this->isStopGone($result))
		{
			return (new Result())->setData(['runId' => null]);
		}

		return $result;
	}

	protected function removeStop(): RemoveStop
	{
		return new RemoveStop($this->userId);
	}

	protected function activitySource(): DeliveryActivitySource
	{
		return DeliveryActivitySourceFactory::create();
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runRepository->lock($runId);
	}

	protected function unlockRuns(int $runId): void
	{
		$this->runRepository->unlock($runId);
	}

	/**
	 * @param \Closure(?StoredStop, ?StoredVisit): ((\Closure(): void)|null) $prepareRelease
	 * @param (\Closure(?StoredVisit): bool)|null $whileRetained
	 */
	private function releaseWith(
		int $activityId,
		\Closure $prepareRelease,
		bool $keepAssigned,
		?\Closure $whileRetained,
	): Result
	{
		for ($attempt = 1; $attempt <= self::RELEASE_ATTEMPTS; $attempt++)
		{
			$date = $this->activityDate($activityId);
			$runId = $date === null
				? $this->stopOf($activityId)['runId'] ?? null
				: $this->runRepository->findOrCreateShared($date)
			;

			if ($date !== null && $runId === null)
			{
				return $this->busy('The date is held by another operation');
			}

			$released = $this->changeHeld($activityId, $runId, $date, $prepareRelease, $keepAssigned, $whileRetained);
			if ($released !== null)
			{
				return $released;
			}
		}

		return $this->busy('The activity moved to another date while it was released');
	}

	/**
	 * @param \Closure(?StoredStop, ?StoredVisit): ((\Closure(): void)|null) $prepareRelease
	 * @param (\Closure(?StoredVisit): bool)|null $whileRetained
	 */
	private function changeHeld(
		int $activityId,
		?int $runId,
		?Date $date,
		\Closure $prepareRelease,
		bool $keepAssigned,
		?\Closure $whileRetained,
	): ?Result
	{
		if ($runId !== null && !$this->lockRuns($runId))
		{
			return $this->busy('The runs are held by another operation');
		}

		$this->useMasterOnly(true);
		$nestedRunId = null;
		try
		{
			$stop = $this->stopOf($activityId);
			if ($runId === null && $stop !== null)
			{
				return null;
			}

			if ($stop !== null && $stop['runId'] !== $runId)
			{
				if (!$this->runRepository->lockNested($stop['runId']))
				{
					return $this->busy('The runs are held by another operation');
				}

				$nestedRunId = $stop['runId'];
				$stop = $this->stopOf($activityId);
				if ($stop === null || $stop['runId'] !== $nestedRunId)
				{
					return null;
				}
			}

			$heldDate = $this->activityDate($activityId);
			if ($heldDate !== null && $date?->format('Y-m-d') !== $heldDate->format('Y-m-d'))
			{
				return null;
			}

			return $this->releaseHeld(
				$activityId,
				$date,
				$nestedRunId ?? $runId,
				$prepareRelease,
				$keepAssigned,
				$whileRetained,
			);
		}
		finally
		{
			$this->useMasterOnly(false);
			if ($nestedRunId !== null)
			{
				$this->runRepository->unlockNested($nestedRunId);
			}
			if ($runId !== null)
			{
				$this->unlockRuns($runId);
			}
		}
	}

	/**
	 * @param \Closure(?StoredStop, ?StoredVisit): ((\Closure(): void)|null) $prepareRelease
	 * @param (\Closure(?StoredVisit): bool)|null $whileRetained
	 */
	private function releaseHeld(
		int $activityId,
		?Date $date,
		?int $stopRunId,
		\Closure $prepareRelease,
		bool $keepAssigned,
		?\Closure $whileRetained,
	): Result
	{
		$changedDates = [];
		$retainedStopChanged = null;
		$released = $this->inTransaction(function () use (
			$activityId,
			$date,
			$stopRunId,
			$prepareRelease,
			$keepAssigned,
			$whileRetained,
			&$changedDates,
			&$retainedStopChanged,
		): Result {
			// The CRM transaction may have read the stop before either run lock was taken.
			$stop = $this->stopRepository->getByVisitForUpdate($activityId);
			if ($stop !== null && $stop['runId'] !== $stopRunId)
			{
				// Retry in a new transaction rather than acquiring a run lock while holding a foreign stop row.
				return $this->busy('The stop moved to other runs while it was released');
			}

			$visit = $this->visitRepository->getForUpdate($activityId);
			if (
				$visit !== null
				&& $visit['state'] === VisitRepository::STATE_ACTIVE
				&& $visit['date']->format('Y-m-d') !== $date?->format('Y-m-d')
			)
			{
				return $this->busy('The activity moved to another date while it was released');
			}

			if ($stop !== null && ($stop['issueId'] !== null || ($keepAssigned && $stop['driverId'] !== null)))
			{
				if ($whileRetained === null)
				{
					$error = $stop['issueId'] !== null
						? new Error('The stop is issued', DeliveryErrorCode::STOP_ISSUED)
						: new Error('The stop got a driver', DeliveryErrorCode::STOP_CHANGED)
					;

					return (new Result())->addError($error);
				}

				if ($whileRetained($visit))
				{
					$retainedStopChanged = $stop;
				}

				return (new Result())->setData(['runId' => $stop['runId'], 'isReleased' => false]);
			}

			$change = $prepareRelease($stop, $visit);
			if ($change === null)
			{
				return (new Result())->setData(['runId' => null, 'isReleased' => false]);
			}

			if ($stop !== null && !$this->stopRepository->deleteIf($stop['id'], $stop['runId']))
			{
				return $this->busy('The stop moved to other runs while it was released');
			}

			$this->exclusionRepository->deleteByActivity($activityId);
			$change();
			$changedDates = array_filter([$date, $stop['deliveryDate'] ?? null]);

			return (new Result())->setData(['runId' => $stop['runId'] ?? null]);
		});
		if ($retainedStopChanged !== null)
		{
			RunChangeNotifier::getInstance()->addStopChange($retainedStopChanged);
		}
		elseif ($changedDates !== [])
		{
			RunChangeNotifier::getInstance()->addDates(...$changedDates);
		}

		return $released;
	}

	private function activityDate(int $activityId): ?Date
	{
		return $this->activitySource()->getByIds([$activityId])[$activityId]['date'] ?? null;
	}

	/** @return StoredStop|null */
	private function stopOf(int $activityId): ?array
	{
		return $this->stopRepository->listByActivityIds([$activityId])[$activityId] ?? null;
	}

	/**
	 * @template T
	 * @param \Closure(): T $change
	 * @return T
	 */
	private function inTransaction(\Closure $change): mixed
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$changed = $change();
			$connection->commitTransaction();

			return $changed;
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	private function busy(string $message): Result
	{
		return (new Result())->addError(new Error($message, DeliveryErrorCode::BUSY));
	}

	private function isStopGone(Result $result): bool
	{
		return $result->getErrorCollection()->getErrorByCode(DeliveryErrorCode::RUN_NOT_FOUND) !== null;
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
