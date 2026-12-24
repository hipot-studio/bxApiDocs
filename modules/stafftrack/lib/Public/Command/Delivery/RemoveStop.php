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
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\PastDateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\CancelledVisitRelease;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;

/**
 * Removes a stop from the runs, whoever their author is (AC-025). An issued stop stays: the sheet of its driver
 * is already handed out. The stop is checked and removed under the lock of its runs ({@see RunRepository::lock()}),
 * the one an issue holds, so an issue running at the same time cannot fix a stop that is being removed. A sync moves
 * a stop to the runs of another date under the lock of those runs alone, so a stop that left the held runs is not
 * removed: the removal is refused as busy and changes nothing.
 *
 * «Take off the date» of a stop whose visit the manager cancelled takes the visit off the deliveries instead of
 * excluding it from the date ({@see CancelledVisitRelease}), on a past date as well.
 *
 * @phpstan-import-type StoredStop from StopRepository
 */
class RemoveStop
{
	private readonly StopRepository $repository;
	private readonly RunRepository $runRepository;
	private readonly StopExclusionRepository $exclusionRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->repository = new StopRepository();
		$this->runRepository = new RunRepository();
		$this->exclusionRepository = new StopExclusionRepository();
	}

	/**
	 * @param (\Closure(): void)|null $whileHeld a change that goes together with the removal: it is made in the
	 *     transaction of the removal under the lock of the runs, and not at all when the stop stays
	 * @return Result data `runId` — the runs the stop was removed from; errors
	 *     {@see DeliveryErrorCode::STOP_ISSUED}, {@see DeliveryErrorCode::RUN_NOT_FOUND} when there is no such stop,
	 *     {@see DeliveryErrorCode::BUSY} when the runs are held or the stop moved to other runs, nothing is changed
	 *     then, {@see DeliveryErrorCode::DATE_PAST} when the stop of a past date is excluded, unless its visit is
	 *     cancelled
	 */
	public function execute(int $stopId, bool $isExcluded = true, ?\Closure $whileHeld = null): Result
	{
		$result = new Result();

		$stop = $this->repository->get($stopId);
		if ($stop === null)
		{
			return $result->addError(new Error('The stop is not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		// A removal without the exclusion releases a visit cancelled or deleted in CRM; it is not an edit of the date.
		// Nor is the removal of a stop whose visit the manager cancelled: the visit leaves the deliveries.
		$pastRefusal = $isExcluded ? (new PastDateRule())->refusal($stop['deliveryDate'], $this->today()) : null;
		if ($pastRefusal !== null && !$this->cancelledVisitRelease()->isCancelled($stop))
		{
			return $result->addError($pastRefusal);
		}

		$runId = $stop['runId'];
		if (!$this->lockRuns($runId))
		{
			return $result->addError(new Error('The runs are held by another operation', DeliveryErrorCode::BUSY));
		}

		// Taking a lock switches the pool back off the master, and a replica a moment behind would still show the
		// stop as an operation that held the runs just before has left it.
		$this->useMasterOnly(true);

		try
		{
			return $this->removeHeld($stopId, $runId, $isExcluded, $whileHeld, $pastRefusal);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->runRepository->unlock($runId);
		}
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runRepository->lock($runId);
	}

	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	protected function activitySource(): DeliveryActivitySource
	{
		return DeliveryActivitySourceFactory::create();
	}

	protected function visitJournal(): VisitJournal
	{
		return new VisitJournal();
	}

	protected function cancelledVisitRelease(): CancelledVisitRelease
	{
		return new CancelledVisitRelease(stops: $this->repository);
	}

	/**
	 * The stop is read again: an issue or a removal that held the runs before may have fixed or removed it, and a sync
	 * may have moved it to other runs. It is deleted only while it stays in the held runs.
	 *
	 * @param Error|null $pastRefusal the refusal of the past date the cancel of the visit lifted before the lock: a
	 *     visit restored meanwhile gets it
	 */
	private function removeHeld(
		int $stopId,
		int $runId,
		bool $isExcluded,
		?\Closure $whileHeld,
		?Error $pastRefusal,
	): Result
	{
		$result = new Result();

		$stop = $this->repository->get($stopId);
		if ($stop === null)
		{
			return $result->addError(new Error('The stop is not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		if ($stop['issueId'] !== null)
		{
			return $result->addError(new Error('The stop is issued', DeliveryErrorCode::STOP_ISSUED));
		}

		if ($stop['runId'] !== $runId)
		{
			return $result->addError($this->moved());
		}

		if ($isExcluded && $this->releaseCancelled($stop, $whileHeld))
		{
			RunChangeNotifier::getInstance()->addDates($stop['deliveryDate']);

			return $result->setData(['runId' => $runId]);
		}

		if ($pastRefusal !== null)
		{
			return $result->addError($pastRefusal);
		}

		if ($isExcluded && $this->isActivityLive($stop))
		{
			$isDeleted = $this->excludeAndDelete($stop, $runId, $whileHeld);
		}
		elseif ($whileHeld === null)
		{
			$isDeleted = $this->repository->deleteIf($stopId, $runId);
		}
		else
		{
			$isDeleted = $this->deleteWith($stopId, $runId, $whileHeld);
		}

		if (!$isDeleted)
		{
			return $result->addError($this->moved());
		}

		RunChangeNotifier::getInstance()->addDates($stop['deliveryDate']);

		return $result->setData(['runId' => $runId]);
	}

	/**
	 * @param StoredStop $stop
	 */
	private function isActivityLive(array $stop): bool
	{
		$activityId = $stop['visitId'];
		if ($activityId === null)
		{
			return false;
		}

		return isset($this->activitySource()->getByIds([$activityId])[$activityId]);
	}

	/**
	 * @param StoredStop $stop the stop read under the lock
	 * @param (\Closure(): void)|null $whileHeld
	 * @return bool false when the visit of the stop is not cancelled or the stop left the runs: nothing is written then
	 */
	private function releaseCancelled(array $stop, ?\Closure $whileHeld): bool
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$isReleased = $this->cancelledVisitRelease()->releaseIfCancelled($stop, $this->userId);
			if ($isReleased && $whileHeld !== null)
			{
				$whileHeld();
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return $isReleased;
	}

	/**
	 * @param StoredStop $stop
	 * @param (\Closure(): void)|null $whileHeld
	 * @return bool false when the stop left the runs: nothing is written then
	 */
	private function excludeAndDelete(array $stop, int $runId, ?\Closure $whileHeld): bool
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$isDeleted = $this->repository->deleteIf($stop['id'], $runId);
			if ($isDeleted)
			{
				$this->exclusionRepository->exclude((int)$stop['visitId'], $stop['deliveryDate'], $this->userId);
				$this->visitJournal()->record(
					(int)$stop['visitId'],
					VisitJournal::TYPE_EXCLUDED,
					['date' => $stop['deliveryDate']->format('Y-m-d')],
					$this->userId,
				);
				if ($whileHeld !== null)
				{
					$whileHeld();
				}
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return $isDeleted;
	}

	/**
	 * @param \Closure(): void $whileHeld
	 * @return bool false when the stop left the runs: the change is not made then
	 */
	private function deleteWith(int $stopId, int $runId, \Closure $whileHeld): bool
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$isDeleted = $this->repository->deleteIf($stopId, $runId);
			if ($isDeleted)
			{
				$whileHeld();
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return $isDeleted;
	}

	private function moved(): Error
	{
		return new Error('The stop moved to other runs while it was removed', DeliveryErrorCode::BUSY);
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
