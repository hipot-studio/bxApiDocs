<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\OptimizationRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\PastDateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;

/**
 * «Отменить» and «Вернуть прежний» of an optimized order (PRD SC-4 п. 4, AC-19): the stops of the driver go back to
 * the places they had before it, while they are as the order left them. Any logist undoes it, after a reload as well.
 */
class UndoRouteOptimization
{
	private readonly OptimizationRepository $optimizations;
	private readonly StopRepository $stopRepository;
	private readonly RunRepository $runRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->optimizations = new OptimizationRepository();
		$this->stopRepository = new StopRepository();
		$this->runRepository = new RunRepository();
	}

	/**
	 * @return Result data `runId`
	 */
	public function execute(int $id): Result
	{
		$result = new Result();
		$optimization = $this->optimizations->get($id);
		if ($optimization === null || $optimization['prevOrder'] === null)
		{
			return $result->addError(
				new Error('The order is not optimized', DeliveryErrorCode::OPTIMIZATION_NOT_FOUND),
			);
		}

		$refusal = (new PastDateRule())->refusal($optimization['date'], $this->today());
		if ($refusal !== null)
		{
			return $result->addError($refusal);
		}

		$run = $this->runRepository->findShared($optimization['date']);
		if ($run === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		$runId = $run['id'];
		if (!$this->lockRuns($runId))
		{
			return $result->addError(new Error('The runs are held by another operation', DeliveryErrorCode::BUSY));
		}

		$this->useMasterOnly(true);
		try
		{
			$isUndone = $this->undoHeld($id, $runId);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->unlockRuns($runId);
		}

		if (!$isUndone)
		{
			return $result->addError(
				new Error('The route is changed since the order', DeliveryErrorCode::OPTIMIZATION_ROUTE_CHANGED),
			);
		}

		RunChangeNotifier::getInstance()->addDates($optimization['date']);

		return $result->setData(['runId' => $runId]);
	}

	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runRepository->lock($runId);
	}

	protected function unlockRuns(int $runId): void
	{
		$this->runRepository->unlock($runId);
	}

	private function undoHeld(int $id, int $runId): bool
	{
		$optimization = $this->optimizations->get($id);
		if (
			$optimization === null
			|| $optimization['status'] !== OptimizationRepository::STATUS_APPLIED
			|| $optimization['prevOrder'] === null
		)
		{
			return false;
		}

		$driverId = $optimization['driverId'];
		if ($this->stopRepository->driverFingerprint($runId, $driverId) !== $optimization['appliedFingerprint'])
		{
			return false;
		}

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->stopRepository->restoreSortPlaces($runId, $driverId, $optimization['prevOrder']);
			$isUndone = $this->optimizations->undo($id);
			if ($isUndone)
			{
				$connection->commitTransaction();
			}
			else
			{
				$connection->rollbackTransaction();
			}
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();
			throw $exception;
		}

		return $isUndone;
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
