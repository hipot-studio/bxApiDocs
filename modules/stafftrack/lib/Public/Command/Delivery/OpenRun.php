<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;

/**
 * Opens the runs of the caller on a date: the ones he already has there, otherwise new ones. A logist has one set of
 * runs per date, another logist has his own on the same date (AC-025). A date that is over in the time zone of the
 * caller cannot be opened.
 */
class OpenRun
{
	private readonly RunRepository $repository;

	public function __construct(protected readonly int $userId)
	{
		$this->repository = new RunRepository();
	}

	/**
	 * @return Result data `runId` — the runs of the caller on the date; error {@see DeliveryErrorCode::DATE_PAST}
	 */
	public function execute(Date $date): Result
	{
		$result = new Result();

		if ($date->format('Y-m-d') < $this->today()->format('Y-m-d'))
		{
			return $result->addError(new Error('The date is past', DeliveryErrorCode::DATE_PAST));
		}

		$run = $this->repository->find($date, $this->userId);

		return $result->setData(['runId' => $run['id'] ?? $this->create($date)]);
	}

	/**
	 * Today in the time zone of the caller.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	private function create(Date $date): int
	{
		try
		{
			return $this->repository->create($date, $this->userId);
		}
		catch (SqlQueryException $exception)
		{
			// A parallel request of the caller opened the date first, and the unique key refused the second runs.
			$run = $this->repository->find($date, $this->userId);
			if ($run === null)
			{
				throw $exception;
			}

			return $run['id'];
		}
	}
}
