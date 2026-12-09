<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;

/**
 * Removes a stop from the runs, whoever their author is (AC-025). An issued stop stays: the sheet of its driver
 * is already handed out. The stop is checked and removed under the lock of its runs ({@see RunRepository::lock()}),
 * the one an issue holds, so an issue running at the same time cannot fix a stop that is being removed.
 */
class RemoveStop
{
	private readonly StopRepository $repository;
	private readonly RunRepository $runRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->repository = new StopRepository();
		$this->runRepository = new RunRepository();
	}

	/**
	 * @return Result data `runId` — the runs the stop was removed from; errors
	 *     {@see DeliveryErrorCode::STOP_ISSUED}, {@see DeliveryErrorCode::RUN_NOT_FOUND} when there is no such stop,
	 *     {@see DeliveryErrorCode::BUSY}
	 */
	public function execute(int $stopId): Result
	{
		$result = new Result();

		$stop = $this->repository->get($stopId);
		if ($stop === null)
		{
			return $result->addError(new Error('The stop is not found', DeliveryErrorCode::RUN_NOT_FOUND));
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
			return $this->removeHeld($stopId);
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

	/**
	 * The stop is read again: an issue or a removal that held the runs before may have fixed or removed it.
	 */
	private function removeHeld(int $stopId): Result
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

		$this->repository->delete($stopId);

		return $result->setData(['runId' => $stop['runId']]);
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
