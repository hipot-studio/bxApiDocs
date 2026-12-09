<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;

/**
 * Deletes a delivery zone together with its drivers. The stops the zone placed are left as they are.
 *
 * A zone that is not stored is deleted already: a repeat after a lost answer or a zone another user deleted is
 * a success, not a refusal.
 */
class DeleteZone
{
	private readonly ZoneRepository $repository;

	public function __construct(protected readonly int $userId)
	{
		$this->repository = new ZoneRepository();
	}

	/**
	 * @return Result data `zoneId` — the zone that is gone; error {@see DeliveryErrorCode::ZONE_INVALID} when
	 *     the identifier is not positive
	 */
	public function execute(int $zoneId): Result
	{
		$result = new Result();

		if ($zoneId <= 0)
		{
			return $result->addError(new Error('The zone is invalid', DeliveryErrorCode::ZONE_INVALID));
		}

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->repository->delete($zoneId);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return $result->setData(['zoneId' => $zoneId]);
	}
}
