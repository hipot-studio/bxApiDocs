<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverGroupOrder;
use Bitrix\StaffTrack\Internal\Service\Delivery\PastDateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\SheetNumbers;

class ReorderStops
{
	private readonly StopRepository $stopRepository;
	private readonly RunRepository $runRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->stopRepository = new StopRepository();
		$this->runRepository = new RunRepository();
	}

	/**
	 * @param list<int> $stopIds
	 * @param list<int> $expectedStopIds
	 * @return Result data `runId`
	 */
	public function execute(int $runId, int $driverId, array $stopIds, array $expectedStopIds): Result
	{
		$result = new Result();

		if ($driverId <= 0)
		{
			return $result->addError(new Error('The driver is not valid', DeliveryErrorCode::DRIVER_INVALID));
		}

		$run = $this->runRepository->get($runId);
		if ($run === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		$refusal = (new PastDateRule())->refusal($run['date'], $this->today());
		if ($refusal !== null)
		{
			return $result->addError($refusal);
		}

		if (!$this->lockRuns($runId))
		{
			return $result->addError(new Error('The runs are held by another operation', DeliveryErrorCode::BUSY));
		}

		$this->useMasterOnly(true);
		try
		{
			$error = $this->reorderHeld(
				$runId,
				$driverId,
				array_map('intval', array_values($stopIds)),
				array_map('intval', array_values($expectedStopIds)),
			);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->runRepository->unlock($runId);
		}

		if ($error !== null)
		{
			return $result->addError($error);
		}

		RunChangeNotifier::getInstance()->addExecutorPlanChange($driverId, $run['date']);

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

	/**
	 * @param list<int> $stopIds
	 * @param list<int> $expectedStopIds
	 */
	private function reorderHeld(int $runId, int $driverId, array $stopIds, array $expectedStopIds): ?Error
	{
		$groupOrder = new DriverGroupOrder();
		$runStops = $this->stopRepository->listByRun($runId);
		$current = $groupOrder->current($runStops, $driverId);

		$error = $groupOrder->check($current, $stopIds, $expectedStopIds);
		if ($error !== null)
		{
			return $error;
		}

		$this->saveOrder($runId, $driverId, $stopIds, (new SheetNumbers())->missingIssuedNumbers($runStops));

		return null;
	}

	/**
	 * @param list<int> $stopIds
	 * @param array<int, int> $missingIssuedNumbers
	 */
	private function saveOrder(int $runId, int $driverId, array $stopIds, array $missingIssuedNumbers): void
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->stopRepository->fillIssuedNumbers($runId, $missingIssuedNumbers);
			$this->stopRepository->setOrder($runId, $driverId, $stopIds, StopRepository::SORT_SOURCE_MANUAL);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
