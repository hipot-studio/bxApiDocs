<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverDayOffImpact;
use Bitrix\StaffTrack\Internal\Service\Delivery\PastDateRule;
use Bitrix\StaffTrack\Public\Command\Delivery\SetDriverDayOff;

/**
 * What «does not work» on dates would do to the stops of the driver in the shared runs of each date, before
 * {@see SetDriverDayOff::executeOn()} is asked: the stops it expects, the unissued ones it frees, the issued ones it
 * returns to the plan and the marked ones that stay with the driver.
 *
 * @phpstan-type DayOffImpact array{
 *     date: string,
 *     expectedStopIds: list<int>,
 *     freeCount: int,
 *     returnCount: int,
 *     keepCount: int,
 *     removeCount: int,
 *     version: string,
 * }
 */
class DriverDayOffProvider
{
	private const DATE_FORMAT = 'Y-m-d';

	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @param list<Date> $dates
	 * @return Result data `{dates: list<DayOffImpact>}`, one entry per date, the dates `Y-m-d` going up;
	 *     `expectedStopIds` — the stops of the driver that are not marked, by identifier, as
	 *     {@see SetDriverDayOff::executeOn()} expects them; a date without runs has none; error
	 *     {@see DeliveryErrorCode::DATE_PAST} when a date is earlier than today of the user
	 */
	public function impact(int $driverId, array $dates): Result
	{
		$result = new Result();

		$byDay = [];
		foreach ($dates as $date)
		{
			$byDay[$date->format(self::DATE_FORMAT)] = $date;
		}
		ksort($byDay);

		$today = $this->today();
		$pastDateRule = new PastDateRule();
		foreach ($byDay as $date)
		{
			$refusal = $pastDateRule->refusal($date, $today);
			if ($refusal !== null)
			{
				return $result->addError($refusal);
			}
		}

		$stopsByDate = (new StopRepository())->listDriverImpactByDates($driverId, array_values($byDay));
		$visitIds = [];
		foreach ($stopsByDate as $stops)
		{
			foreach ($stops as $stop)
			{
				if ($stop['visitId'] !== null && $stop['deliveryStatus'] === null)
				{
					$visitIds[] = $stop['visitId'];
				}
			}
		}
		$states = (new VisitRepository())->listActiveStatesByIds($visitIds);
		$impacts = [];
		foreach (array_keys($byDay) as $day)
		{
			$impacts[] = ['date' => $day] + DriverDayOffImpact::forDriver($stopsByDate[$day] ?? [], $driverId, $states);
		}

		return $result->setData(['dates' => $impacts]);
	}

	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}
}
