<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;

/**
 * The number of the stops a zone gave a driver to that the deletion of the zone warns about: the stops of the runs of
 * every author from today on in the time zone of the user that are neither issued nor pinned.
 *
 * The number is a snapshot read without a lock. The zone itself is not checked: a zone that has no such stops, stored
 * or not, counts zero.
 */
class ZoneStopCountProvider
{
	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @return Result data `stopCount`; errors {@see DeliveryErrorCode::ZONE_INVALID}
	 */
	public function count(int $zoneId): Result
	{
		$result = new Result();

		if ($zoneId <= 0)
		{
			return $result->addError(new Error('The zone is invalid', DeliveryErrorCode::ZONE_INVALID));
		}

		return $result->setData([
			'stopCount' => $this->stopRepository()->countAwaitingOfZoneFrom($zoneId, $this->today()),
		]);
	}

	protected function stopRepository(): StopRepository
	{
		return new StopRepository();
	}

	/**
	 * Today in the time zone of the user.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}
}
