<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\ZoneRemovalRule;

/**
 * The number of the stops a zone gave a driver to that the deletion of the zone warns about: the stops of the shared
 * runs from today on in the time zone of the user that are neither issued nor pinned and that the deletion leaves
 * without a driver by {@see ZoneRemovalRule}. A stop of a visit the manager cancelled while it stays in its run keeps
 * its driver, as the deletion leaves it, and is not counted.
 *
 * The number is a snapshot read without a lock. The zone itself is not checked: a zone that has no such stops, stored
 * or not, counts zero.
 *
 * @phpstan-import-type AwaitingStop from StopRepository
 * @phpstan-import-type StoredZone from ZoneRepository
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

		$stops = $this->withoutCancelled($this->stopRepository()->listAwaitingOfZoneFrom($zoneId, $this->today()));
		if ($stops === [])
		{
			return $result->setData(['stopCount' => 0]);
		}

		$removal = (new ZoneRemovalRule())->split($stops, $this->otherZones($zoneId));

		return $result->setData(['stopCount' => count($removal['unassign'])]);
	}

	protected function stopRepository(): StopRepository
	{
		return new StopRepository();
	}

	protected function visitRepository(): VisitRepository
	{
		return new VisitRepository();
	}

	/**
	 * Today in the time zone of the user.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	/**
	 * The stops without the ones of the visits the manager cancelled, the visits read in one reading.
	 *
	 * @param list<AwaitingStop> $stops
	 * @return list<AwaitingStop>
	 */
	private function withoutCancelled(array $stops): array
	{
		$visitIds = [];
		foreach ($stops as $stop)
		{
			if ($stop['visitId'] !== null)
			{
				$visitIds[] = $stop['visitId'];
			}
		}

		if ($visitIds === [])
		{
			return $stops;
		}

		$states = $this->visitRepository()->listActiveStatesByIds($visitIds);
		$awaiting = [];
		foreach ($stops as $stop)
		{
			if ($stop['visitId'] === null || !($states[$stop['visitId']]['isCancelled'] ?? false))
			{
				$awaiting[] = $stop;
			}
		}

		return $awaiting;
	}

	/**
	 * @return list<StoredZone>
	 */
	private function otherZones(int $zoneId): array
	{
		return array_values(array_filter(
			(new ZoneRepository())->listAll(),
			static fn (array $zone): bool => $zone['id'] !== $zoneId,
		));
	}
}
