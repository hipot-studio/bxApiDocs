<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/**
 * @phpstan-import-type StoredStop from StopRepository
 */
class IssuedGroupTail
{
	/**
	 * @param list<StoredStop> $groupStops
	 * @return list<int>|null
	 */
	public function order(array $groupStops, int $newStopId): ?array
	{
		$present = [];
		$hasIssued = false;
		foreach ($groupStops as $stop)
		{
			if ($stop['id'] === $newStopId)
			{
				continue;
			}

			$present[] = $stop;
			$hasIssued = $hasIssued || $stop['issueId'] !== null;
		}

		if (!$hasIssued)
		{
			return null;
		}

		return [...array_column((new ListOrder())->sort($present, true), 'id'), $newStopId];
	}
}
