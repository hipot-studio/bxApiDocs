<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Error;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/**
 * @phpstan-import-type StoredStop from StopRepository
 */
class DriverGroupOrder
{
	/**
	 * @param list<StoredStop> $runStops
	 * @return list<StoredStop>
	 */
	public function current(array $runStops, int $driverId): array
	{
		return (new ListOrder())->sort(array_values(array_filter(
			$runStops,
			static fn (array $stop): bool => $stop['driverId'] === $driverId,
		)));
	}

	/**
	 * @param list<StoredStop> $runStops
	 * @return list<int> the drivers of the stops, by id
	 */
	public function driverIds(array $runStops): array
	{
		$driverIds = [];
		foreach ($runStops as $stop)
		{
			if ($stop['driverId'] !== null)
			{
				$driverIds[$stop['driverId']] = $stop['driverId'];
			}
		}
		sort($driverIds);

		return $driverIds;
	}

	/**
	 * @param list<StoredStop> $current
	 * @param list<int> $stopIds
	 * @param list<int> $expectedStopIds
	 * @param list<int> $addedStopIds
	 */
	public function check(array $current, array $stopIds, array $expectedStopIds, array $addedStopIds = []): ?Error
	{
		$currentIds = array_column($current, 'id');

		if ($currentIds !== $expectedStopIds || !$this->isPermutation($stopIds, [...$currentIds, ...$addedStopIds]))
		{
			return new Error('The stops are changed by another operation', DeliveryErrorCode::STOP_CHANGED);
		}

		return null;
	}

	/**
	 * @param list<int> $stopIds
	 * @param list<int> $expectedIds
	 */
	private function isPermutation(array $stopIds, array $expectedIds): bool
	{
		sort($stopIds);
		sort($expectedIds);

		return $stopIds === $expectedIds;
	}
}
