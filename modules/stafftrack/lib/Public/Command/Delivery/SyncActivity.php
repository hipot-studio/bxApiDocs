<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopExclusionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ActivitySync;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;

/**
 * @phpstan-import-type StoredStop from StopRepository
 */
class SyncActivity
{
	private readonly StopRepository $stopRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->stopRepository = new StopRepository();
	}

	/**
	 * @return Result data `runId`, `stopId` — both null when the activity has no stop, `excluded`; errors
	 *     {@see DeliveryErrorCode::ACTIVITY_DELETED} when the source does not give the activity, also when CRM
	 *     cancelled or deleted it while the runs were awaited, {@see DeliveryErrorCode::DATE_PAST},
	 *     {@see DeliveryErrorCode::BUSY} when the runs are held or the date of the activity changed meanwhile:
	 *     nothing is changed, the sync of its date puts it there
	 */
	public function execute(int $activityId): Result
	{
		$result = new Result();

		$activity = $this->activitySource()->getByIds([$activityId])[$activityId] ?? null;
		if ($activity === null)
		{
			return $result->addError(new Error('The delivery activity is deleted', DeliveryErrorCode::ACTIVITY_DELETED));
		}

		if ($activity['date']->format('Y-m-d') < $this->today()->format('Y-m-d'))
		{
			return $result->addError(new Error('The date is past', DeliveryErrorCode::DATE_PAST));
		}

		if (!$this->activitySync()->syncActivity($activity))
		{
			return $result->addError(new Error('The runs are held by another operation', DeliveryErrorCode::BUSY));
		}

		$stop = $this->readStopFromMaster($activityId);
		if ($stop === null && !$this->isGivenOnMaster($activityId))
		{
			// CRM cancelled or deleted the activity while its runs were awaited: the sync gave it no stop.
			return $result->addError(
				new Error('The delivery activity is deleted', DeliveryErrorCode::ACTIVITY_DELETED),
			);
		}

		return $result->setData([
			'runId' => $stop['runId'] ?? null,
			'stopId' => $stop['id'] ?? null,
			'excluded' => $stop === null && $this->isExcludedOnMaster($activityId, $activity['date']),
		]);
	}

	protected function today(): Date
	{
		return Date::createFromTimestamp($this->now() + $this->timeZoneOffset());
	}

	protected function now(): int
	{
		return time();
	}

	protected function timeZoneOffset(): int
	{
		return \CTimeZone::GetOffset($this->userId);
	}

	protected function activitySource(): DeliveryActivitySource
	{
		return DeliveryActivitySourceFactory::create();
	}

	protected function activitySync(): ActivitySync
	{
		return new ActivitySync(
			$this->activitySource(),
			new RunRepository(),
			$this->stopRepository,
			new StopExclusionRepository(),
		);
	}

	/**
	 * @return StoredStop|null
	 */
	private function readStopFromMaster(int $activityId): ?array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $this->stopRepository->listByActivityIds([$activityId])[$activityId] ?? null;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function isGivenOnMaster(int $activityId): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return isset($this->activitySource()->getByIds([$activityId])[$activityId]);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function isExcludedOnMaster(int $activityId, Date $date): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return (new StopExclusionRepository())->activityIdsOn($date, [$activityId]) !== [];
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}
}
