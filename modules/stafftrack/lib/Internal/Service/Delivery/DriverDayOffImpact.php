<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

final class DriverDayOffImpact
{
	/**
	 * @param list<array{id: int, driverId: ?int, visitId: ?int, issueId: ?int, deliveryStatus: ?string}> $stops
	 * @param array<int, array{isCancelled: bool}> $states
	 * @return array{expectedStopIds: list<int>, freeCount: int, returnCount: int, keepCount: int, removeCount: int, version: string}
	 */
	public static function forDriver(array $stops, int $driverId, array $states = []): array
	{
		$ids = [];
		$categories = [];
		$counts = ['free' => 0, 'return' => 0, 'keep' => 0, 'remove' => 0];
		foreach ($stops as $stop)
		{
			if ($stop['driverId'] !== $driverId)
			{
				continue;
			}

			$category = 'keep';
			if ($stop['deliveryStatus'] === null)
			{
				$ids[] = $stop['id'];
				$category = $stop['issueId'] === null ? 'free' : 'return';
				if ($stop['visitId'] !== null && ($states[$stop['visitId']]['isCancelled'] ?? false))
				{
					$category = 'remove';
				}
			}
			$categories[$stop['id']] = $category;
			$counts[$category]++;
		}

		ksort($categories, SORT_NUMERIC);

		return [
			'expectedStopIds' => $ids,
			'freeCount' => $counts['free'],
			'returnCount' => $counts['return'],
			'keepCount' => $counts['keep'],
			'removeCount' => $counts['remove'],
			'version' => hash('sha256', serialize($categories)),
		];
	}
}
