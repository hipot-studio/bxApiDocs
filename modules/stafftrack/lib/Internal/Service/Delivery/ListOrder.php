<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\StaffTrack\Internal\Geo\Distance;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/**
 * The order of the stops of a driver's list (AC-043): the stops with a window go by its start, the identifier on a
 * tie; the stops without a window follow, each next one the nearest to the stop before; the stops without a window
 * and without coordinates close the list by identifier. Overlapping windows are not checked.
 *
 * @phpstan-import-type StoredStop from StopRepository
 */
class ListOrder
{
	/** A window with an end only lasts from the start of the day. */
	private const DAY_START = 0;

	/**
	 * Returns the stops in the order of the list.
	 *
	 * @param list<StoredStop> $stops
	 * @return list<StoredStop>
	 */
	public function sort(array $stops): array
	{
		usort($stops, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);

		$withWindow = [];
		$located = [];
		$unlocated = [];
		foreach ($stops as $stop)
		{
			if ($stop['windowFrom'] !== null || $stop['windowTo'] !== null)
			{
				$withWindow[] = $stop;
			}
			elseif ($stop['latitude'] !== null && $stop['longitude'] !== null)
			{
				$located[] = [$stop, $stop['latitude'], $stop['longitude']];
			}
			else
			{
				$unlocated[] = $stop;
			}
		}

		usort(
			$withWindow,
			static fn (array $left, array $right): int => self::windowKey($left) <=> self::windowKey($right),
		);

		return [...$withWindow, ...$this->chainByProximity($located, $this->lastPointOf($withWindow)), ...$unlocated];
	}

	/**
	 * @param StoredStop $stop
	 * @return array{int, int}
	 */
	private static function windowKey(array $stop): array
	{
		return [$stop['windowFrom'] ?? self::DAY_START, $stop['id']];
	}

	/**
	 * @param list<array{StoredStop, float, float}> $located stops with their coordinates, by identifier
	 * @param array{float, float}|null $start the point the chain starts from; the first stop starts it when null
	 * @return list<StoredStop>
	 */
	private function chainByProximity(array $located, ?array $start): array
	{
		$chain = [];
		$current = $start;
		while ($located !== [])
		{
			$nextKey = $current === null ? array_key_first($located) : $this->nearestKey($located, $current);
			[$stop, $latitude, $longitude] = $located[$nextKey];
			unset($located[$nextKey]);

			$chain[] = $stop;
			$current = [$latitude, $longitude];
		}

		return $chain;
	}

	/**
	 * @param non-empty-array<int, array{StoredStop, float, float}> $located
	 * @param array{float, float} $point
	 * @return int the key of the nearest stop, the first one on a tie
	 */
	private function nearestKey(array $located, array $point): int
	{
		$nearestKey = array_key_first($located);
		$nearestDistance = INF;
		foreach ($located as $key => [, $latitude, $longitude])
		{
			$distance = Distance::inMeters($point[0], $point[1], $latitude, $longitude);
			if ($distance < $nearestDistance)
			{
				$nearestKey = $key;
				$nearestDistance = $distance;
			}
		}

		return $nearestKey;
	}

	/**
	 * @param list<StoredStop> $stops
	 * @return array{float, float}|null the point of the last stop that has coordinates
	 */
	private function lastPointOf(array $stops): ?array
	{
		foreach (array_reverse($stops) as $stop)
		{
			if ($stop['latitude'] !== null && $stop['longitude'] !== null)
			{
				return [$stop['latitude'], $stop['longitude']];
			}
		}

		return null;
	}
}
