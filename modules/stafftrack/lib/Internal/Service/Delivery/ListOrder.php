<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\StaffTrack\Internal\Geo\Distance;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/**
 * @phpstan-import-type SheetStop from StopRepository
 */
class ListOrder
{
	/** A window with an end only lasts from the start of the day. */
	private const DAY_START = 0;

	/**
	 * Returns the stops in the order of the list.
	 *
	 * @template T of SheetStop
	 * @param list<T> $stops
	 * @return list<T>
	 */
	public function sort(array $stops, bool $keepsManualOrder = true): array
	{
		$positioned = [];
		$issuedByIssue = [];
		$notIssued = [];
		foreach ($stops as $stop)
		{
			$issueId = $stop['issueId'];
			if ($keepsManualOrder && $this->hasManualPosition($stop))
			{
				$positioned[] = $stop;
			}
			elseif ($issueId === null)
			{
				$notIssued[] = $stop;
			}
			else
			{
				$issuedByIssue[$issueId][] = $stop;
			}
		}
		ksort($issuedByIssue);

		$sorted = $this->sortByPosition($positioned);
		foreach ([...array_values($issuedByIssue), $notIssued] as $part)
		{
			array_push($sorted, ...$this->sortPart($part, $keepsManualOrder));
		}

		return $sorted;
	}

	/**
	 * @param SheetStop $stop
	 */
	private function hasManualPosition(array $stop): bool
	{
		return $stop['sort'] !== null && $stop['sortSource'] !== StopRepository::SORT_SOURCE_ROUTE;
	}

	/**
	 * @template T of SheetStop
	 * @param list<T> $stops
	 * @return list<T>
	 */
	private function sortPart(array $stops, bool $keepsManualOrder): array
	{
		if (!$keepsManualOrder)
		{
			return $this->sortByRule($stops);
		}

		$positioned = [];
		$rest = [];
		foreach ($stops as $stop)
		{
			$sort = $stop['sort'];
			if ($sort !== null)
			{
				$positioned[] = $stop;
			}
			else
			{
				$rest[] = $stop;
			}
		}

		return [...$this->sortByPosition($positioned), ...$this->sortByRule($rest)];
	}

	/**
	 * @template T of SheetStop
	 * @param list<T> $stops
	 * @return list<T>
	 */
	private function sortByPosition(array $stops): array
	{
		usort(
			$stops,
			static fn (array $left, array $right): int
				=> [$left['sort'], $left['id']] <=> [$right['sort'], $right['id']],
		);

		return $stops;
	}

	/**
	 * @template T of SheetStop
	 * @param list<T> $stops
	 * @return list<T>
	 */
	private function sortByRule(array $stops): array
	{
		usort($stops, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);

		$withWindow = [];
		$located = [];
		$unlocated = [];
		foreach ($stops as $stop)
		{
			$latitude = $stop['latitude'];
			$longitude = $stop['longitude'];
			if ($this->hasWindow($stop))
			{
				$withWindow[] = $stop;
			}
			elseif ($latitude !== null && $longitude !== null)
			{
				$located[] = [$stop, $latitude, $longitude];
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
	 * @param SheetStop $stop
	 */
	private function hasWindow(array $stop): bool
	{
		return $stop['windowFrom'] !== null || $stop['windowTo'] !== null;
	}

	/**
	 * @param SheetStop $stop
	 * @return array{int, int}
	 */
	private static function windowKey(array $stop): array
	{
		return [$stop['windowFrom'] ?? self::DAY_START, $stop['id']];
	}

	/**
	 * @template T of SheetStop
	 * @param list<array{T, float, float}> $located stops with their coordinates, by identifier
	 * @param array{float, float}|null $start the point the chain starts from; the first stop starts it when null
	 * @return list<T>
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
	 * @param non-empty-array<int, array{SheetStop, float, float}> $located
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
	 * @param list<SheetStop> $stops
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
