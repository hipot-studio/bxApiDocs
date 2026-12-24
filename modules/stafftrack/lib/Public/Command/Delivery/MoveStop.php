<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Intranet\UserService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ActivitySync;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryAnalytics;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverGroupOrder;
use Bitrix\StaffTrack\Internal\Service\Delivery\PastDateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\SheetNumbers;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\CancelledVisitRelease;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;

/**
 * Moves a stop to the group of a driver, who pins it and is set by the logist, or to «No driver». A stop whose visit
 * the manager cancelled leaves the deliveries in «No driver» ({@see CancelledVisitRelease}).
 *
 * @phpstan-import-type StoredStop from StopRepository
 */
class MoveStop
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
	 */
	public function execute(
		int $stopId,
		int $driverId,
		int $expectedDriverId,
		array $stopIds,
		array $expectedStopIds,
	): Result
	{
		$result = new Result();

		$stop = $this->stopRepository->get($stopId);
		if ($stop === null)
		{
			return $result->addError(new Error('The stop is not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		if ($driverId < 0)
		{
			return $result->addError(new Error('The driver is not valid', DeliveryErrorCode::DRIVER_INVALID));
		}

		$refusal = (new PastDateRule())->refusal($stop['deliveryDate'], $this->today());
		if ($refusal !== null)
		{
			return $result->addError($refusal);
		}

		$runId = $stop['runId'];
		if (!$this->lockRuns($runId))
		{
			return $result->addError(new Error('The runs are held by another operation', DeliveryErrorCode::BUSY));
		}

		$this->useMasterOnly(true);
		try
		{
			$change = $this->moveHeld(
				$stopId,
				$runId,
				$driverId > 0 ? $driverId : null,
				$expectedDriverId > 0 ? $expectedDriverId : null,
				array_map('intval', array_values($stopIds)),
				array_map('intval', array_values($expectedStopIds)),
			);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->unlockRuns($runId);
		}

		if ($change instanceof Error)
		{
			return $result->addError($change);
		}

		RunChangeNotifier::getInstance()->addDates($stop['deliveryDate']);

		if ($change)
		{
			$this->analytics()->driverChanged($this->userId, DeliveryAnalytics::HOW_MOVE);
		}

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

	protected function activitySource(): DeliveryActivitySource
	{
		return DeliveryActivitySourceFactory::create();
	}

	protected function visitJournal(): VisitJournal
	{
		return new VisitJournal();
	}

	protected function isIntranetUser(int $id): bool
	{
		return UserService::isIntranetUser($id);
	}

	protected function analytics(): DeliveryAnalytics
	{
		return new DeliveryAnalytics();
	}

	protected function cancelledVisitRelease(): CancelledVisitRelease
	{
		return new CancelledVisitRelease(stops: $this->stopRepository);
	}

	/**
	 * @param list<int> $stopIds
	 * @param list<int> $expectedStopIds
	 * @return Error|bool true when the stop that moved had the driver a distribution gave it
	 */
	private function moveHeld(
		int $stopId,
		int $runId,
		?int $driverId,
		?int $expectedDriverId,
		array $stopIds,
		array $expectedStopIds,
	): Error|bool
	{
		$stop = $this->stopRepository->get($stopId);
		if ($stop === null || $stop['runId'] !== $runId)
		{
			return new Error('The stop is changed by another operation', DeliveryErrorCode::STOP_CHANGED);
		}

		if ($stop['issueId'] !== null)
		{
			return new Error('The stop is issued', DeliveryErrorCode::STOP_ISSUED);
		}

		if ($this->isActivityDeleted($stop))
		{
			return new Error('The delivery activity is deleted', DeliveryErrorCode::ACTIVITY_DELETED);
		}

		if ($driverId !== null && !$this->isIntranetUser($driverId))
		{
			return new Error('The driver is not valid', DeliveryErrorCode::DRIVER_INVALID);
		}

		if ($stop['driverId'] !== $expectedDriverId || $driverId === $expectedDriverId)
		{
			return new Error('The stop is changed by another operation', DeliveryErrorCode::STOP_CHANGED);
		}

		if ($driverId === null && $this->release($stop))
		{
			return false;
		}

		$runStops = $this->stopRepository->listByRun($runId);
		if ($driverId !== null)
		{
			$groupOrder = new DriverGroupOrder();
			$error = $groupOrder->check(
				$groupOrder->current($runStops, $driverId),
				$stopIds,
				$expectedStopIds,
				[$stopId],
			);
			if ($error !== null)
			{
				return $error;
			}
		}

		$reasonCode = $stop['reasonCode'] === ActivitySync::REASON_ADDRESS_NOT_FOUND
			? ActivitySync::REASON_ADDRESS_NOT_FOUND
			: null
		;

		return
			$this->save(
				$stopId,
				$runId,
				$expectedDriverId,
				$driverId,
				$reasonCode,
				$stopIds,
				$stop['visitId'],
				(new SheetNumbers())->missingIssuedNumbers($runStops),
			)
			?? ($stop['driverId'] !== null && !$stop['isPinned'])
		;
	}

	/**
	 * @param list<int> $stopIds
	 * @param array<int, int> $missingIssuedNumbers
	 */
	private function save(
		int $stopId,
		int $runId,
		?int $expectedDriverId,
		?int $driverId,
		?string $reasonCode,
		array $stopIds,
		?int $visitId,
		array $missingIssuedNumbers,
	): ?Error
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->stopRepository->fillIssuedNumbers($runId, $missingIssuedNumbers);
			if (
				!$this->stopRepository->changeDriverIf(
					$stopId,
					$runId,
					$expectedDriverId,
					$driverId,
					$reasonCode,
					isPinned: $driverId !== null,
					setBy: $this->userId,
				)
			)
			{
				$connection->rollbackTransaction();

				return new Error('The stop is changed by another operation', DeliveryErrorCode::STOP_CHANGED);
			}

			if ($driverId !== null)
			{
				$this->stopRepository->setOrder($runId, $driverId, $stopIds, StopRepository::SORT_SOURCE_MANUAL);
			}

			if ($visitId !== null && $driverId !== null)
			{
				// The logist moved the stop to another driver: the driver is assigned, an entry of the history.
				$this->visitJournal()->record(
					$visitId,
					VisitJournal::TYPE_DRIVER_ASSIGNED,
					['driverId' => $driverId],
					$this->userId,
				);
			}
			elseif ($visitId !== null)
			{
				// The copy of the visit in CRM shows no driver; a driver taken off is not an entry of the history.
				$this->visitJournal()->record($visitId, VisitJournal::TYPE_COPY, [], $this->userId);
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return null;
	}

	/**
	 * @param StoredStop $stop the stop read under the lock
	 * @return bool false when the visit of the stop is not cancelled: nothing is changed then
	 */
	private function release(array $stop): bool
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$isReleased = $this->cancelledVisitRelease()->releaseIfCancelled($stop, $this->userId);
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
	 */
	private function isActivityDeleted(array $stop): bool
	{
		$activityId = $stop['visitId'];
		if ($activityId === null)
		{
			return false;
		}

		return !isset($this->activitySource()->getByIds([$activityId])[$activityId]);
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
