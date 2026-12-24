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
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\PastDateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\CancelledVisitRelease;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\UnissuedStopRelease;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;

/**
 * Takes the driver off the stops he has not been issued: they go to «No driver». A stop whose visit the manager
 * cancelled leaves the deliveries instead ({@see CancelledVisitRelease}).
 */
class UnassignDriver
{
	private readonly StopRepository $stopRepository;
	private readonly RunRepository $runRepository;
	private readonly VisitRepository $visitRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->stopRepository = new StopRepository();
		$this->runRepository = new RunRepository();
		$this->visitRepository = new VisitRepository();
	}

	/**
	 * @param list<int> $expectedStopIds
	 * @return Result data `runId`, `unassigned` — the number of the stops taken from the driver, the released ones
	 *     included
	 */
	public function execute(int $runId, int $driverId, array $expectedStopIds): Result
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
			$unassigned = $this->unassignHeld($runId, $driverId, array_map('intval', array_values($expectedStopIds)));
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->runRepository->unlock($runId);
		}

		if ($unassigned === null)
		{
			return $result->addError(
				new Error('The stops are changed by another operation', DeliveryErrorCode::STOP_CHANGED),
			);
		}

		if ($unassigned > 0)
		{
			RunChangeNotifier::getInstance()->addDates($run['date']);
		}

		return $result->setData(['runId' => $runId, 'unassigned' => $unassigned]);
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runRepository->lock($runId);
	}

	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	protected function visitJournal(): VisitJournal
	{
		return new VisitJournal();
	}

	protected function cancelledVisitRelease(): CancelledVisitRelease
	{
		return new CancelledVisitRelease(stops: $this->stopRepository);
	}

	/**
	 * @param list<int> $expectedStopIds
	 */
	private function unassignHeld(int $runId, int $driverId, array $expectedStopIds): ?int
	{
		$stops = array_values(array_filter(
			$this->stopRepository->listByRun($runId),
			static fn (array $stop): bool => $stop['driverId'] === $driverId && $stop['issueId'] === null,
		));

		$expectedStopIds = array_values(array_unique($expectedStopIds));
		sort($expectedStopIds);
		if (array_column($stops, 'id') !== $expectedStopIds)
		{
			return null;
		}

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$unassigned = (new UnissuedStopRelease(
				$this->stopRepository,
				$this->visitRepository,
				$this->visitJournal(),
				$this->cancelledVisitRelease(),
			))->release($runId, $driverId, $stops, $this->userId);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return $unassigned;
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
