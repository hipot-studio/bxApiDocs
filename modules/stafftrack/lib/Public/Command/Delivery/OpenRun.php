<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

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

class OpenRun
{
	private readonly RunRepository $repository;

	public function __construct(protected readonly int $userId)
	{
		$this->repository = new RunRepository();
	}

	/**
	 * Syncs the shared runs of a date that is not past with its visits; a date without runs and without visits gets
	 * no runs and nothing is written.
	 *
	 * @return Result data `runId` (null when the date is empty or held before the first run), `synced`; error
	 *     {@see DeliveryErrorCode::DATE_PAST}
	 */
	public function execute(Date $date): Result
	{
		$result = new Result();

		if ($date->format('Y-m-d') < $this->today()->format('Y-m-d'))
		{
			return $result->addError(new Error('The date is past', DeliveryErrorCode::DATE_PAST));
		}

		$runId = $this->repository->findShared($date)['id'] ?? null;
		if ($runId === null)
		{
			if ($this->activitySource()->activityCountsByDates($date, $date, 1) === [])
			{
				return $result->setData(['runId' => null, 'synced' => true]);
			}

			$runId = $this->repository->findOrCreateShared($date);
			if ($runId === null)
			{
				return $result->setData(['runId' => null, 'synced' => false]);
			}
		}

		return $result->setData([
			'runId' => $runId,
			'synced' => $this->activitySync()->sync($runId, $date),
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
			$this->repository,
			new StopRepository(),
			new StopExclusionRepository(),
		);
	}
}
