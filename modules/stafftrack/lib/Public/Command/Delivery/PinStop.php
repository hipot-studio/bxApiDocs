<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ActivitySync;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\PastDateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;

/**
 * "Pin" and "Back to auto" of a stop: the driver of the stop stays, a distribution does not change the driver of
 * a pinned stop. An unpinned stop waits for the next distribution with the reason {@see self::REASON_UNPINNED}; the
 * address not found on the map outlives both.
 *
 * @phpstan-import-type StoredStop from StopRepository
 */
class PinStop
{
	public const REASON_UNPINNED = 'unpinned';

	private readonly StopRepository $stopRepository;
	private readonly RunRepository $runRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->stopRepository = new StopRepository();
		$this->runRepository = new RunRepository();
	}

	/**
	 * Pins the stop to the driver the user saw or unpins it.
	 *
	 * @return Result data `runId`
	 */
	public function execute(int $stopId, int $expectedDriverId, bool $isPinned): Result
	{
		$result = new Result();

		$stop = $this->stopRepository->get($stopId);
		if ($stop === null)
		{
			return $result->addError(new Error('The stop is not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		if ($expectedDriverId <= 0)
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
			$pinned = $this->pinHeld($stopId, $runId, $expectedDriverId, $isPinned);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->runRepository->unlock($runId);
		}

		if ($pinned instanceof Error)
		{
			return $result->addError($pinned);
		}

		if ($pinned)
		{
			RunChangeNotifier::getInstance()->addViewDates($stop['deliveryDate']);
		}

		return $result->setData(['runId' => $runId]);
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

	private function pinHeld(int $stopId, int $runId, int $driverId, bool $isPinned): Error|bool
	{
		$stop = $this->stopRepository->get($stopId);
		if ($stop === null || $stop['runId'] !== $runId || $stop['driverId'] !== $driverId)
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

		if ($stop['isPinned'] === $isPinned)
		{
			return false;
		}

		$reasonCode = false;
		if (!$isPinned)
		{
			$reasonCode = $stop['reasonCode'] === ActivitySync::REASON_ADDRESS_NOT_FOUND
				? ActivitySync::REASON_ADDRESS_NOT_FOUND
				: self::REASON_UNPINNED
			;
		}

		if (!$this->stopRepository->pinIf($stopId, $runId, $driverId, $isPinned, $reasonCode))
		{
			return new Error('The stop is changed by another operation', DeliveryErrorCode::STOP_CHANGED);
		}

		return true;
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
