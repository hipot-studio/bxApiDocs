<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverAssigner;

/**
 * The goal "even". A stop with a window goes to the candidate with the fewest stops on the date whose windows
 * overlap it; on a tie, and for a stop without a window, to the one with the fewest stops on the date; then to the
 * first of them in the order of the drivers. Windows are half-open: 10-12 and 12-14 do not overlap, a stop without
 * a window overlaps any. The load of a driver is his stops kept and the stops of the scope placed to him before.
 * The order of the visits stays the rule of the list, an order by route of the candidates goes back to it.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type PointCandidates from CandidatePool
 * @phpstan-import-type Placement from DistributionPlan
 */
class EvenGoal implements DistributionGoal
{
	/**
	 * @param array<int, array{from: int, to: int}> $windows shift boundaries in seconds on the planner clock
	 */
	public function __construct(private readonly array $windows = [], private readonly ?int $notBefore = null)
	{
	}

	public function place(array $scope, array $fixed, CandidatePool $pool): DistributionPlan
	{
		$stopsByDriver = [];
		foreach ($fixed as $stop)
		{
			if ($stop['driverId'] !== null)
			{
				$stopsByDriver[$stop['driverId']][] = $stop;
			}
		}

		$placements = [];
		$candidates = [];
		foreach ($scope as $stop)
		{
			$pointCandidates = $pool->forPoint($stop['latitude'], $stop['longitude']);
			if ($pointCandidates['driverIds'] !== [])
			{
				$pointCandidates['driverIds'] = array_values(array_filter(
					$pointCandidates['driverIds'],
					fn (int $id): bool => $this->canVisit($stop, $id),
				));
				if ($pointCandidates['driverIds'] === [])
				{
					$pointCandidates['status'] = CandidatePool::STATUS_ALL_ABSENT;
				}
			}
			$candidates += array_fill_keys($pointCandidates['driverIds'], true);

			$placement = $this->choose($stop, $pointCandidates, $stopsByDriver);
			$placements[$stop['id']] = $placement;
			if ($placement['driverId'] !== null)
			{
				$stopsByDriver[$placement['driverId']][] = $stop;
			}
		}

		$candidateDriverIds = array_values(
			array_filter($pool->orderedDriverIds(), static fn (int $driverId): bool => isset($candidates[$driverId])),
		);

		return new DistributionPlan(
			placements: $placements,
			resetRouteDriverIds: $candidateDriverIds,
			candidateDriverIds: $candidateDriverIds,
		);
	}

	/** @param StoredStop $stop */
	private function canVisit(array $stop, int $driverId): bool
	{
		$shift = $this->windows[$driverId] ?? null;
		if ($shift === null)
		{
			return true;
		}

		$start = max($shift['from'], $this->notBefore ?? $shift['from']);

		return $start < $shift['to']
			&& ($stop['windowFrom'] === null || $shift['to'] > $stop['windowFrom'] * 60)
			&& ($stop['windowTo'] === null || $start <= $stop['windowTo'] * 60)
		;
	}

	/**
	 * @param StoredStop $stop
	 * @param PointCandidates $candidates
	 * @param array<int, list<StoredStop>> $stopsByDriver
	 * @return Placement
	 */
	private function choose(array $stop, array $candidates, array $stopsByDriver): array
	{
		$driverIds = $candidates['driverIds'];
		if ($driverIds === [])
		{
			$reasonCode = $candidates['status'] === CandidatePool::STATUS_ALL_ABSENT ? null : $candidates['status'];

			return $this->placement(null, $reasonCode, []);
		}

		if (count($driverIds) === 1)
		{
			return $this->placement($driverIds[0], DriverAssigner::REASON_SINGLE, $candidates['zoneByDriver']);
		}

		if ($this->hasWindow($stop))
		{
			$driverIds = $this->fewest(
				$driverIds,
				fn (int $driverId): int => $this->countOverlapping($stop, $stopsByDriver[$driverId] ?? []),
			);
		}

		if (count($driverIds) > 1)
		{
			$driverIds = $this->fewest(
				$driverIds,
				static fn (int $driverId): int => count($stopsByDriver[$driverId] ?? []),
			);
		}

		$reasonCode = count($driverIds) === 1 ? DriverAssigner::REASON_FEWER_POINTS : DriverAssigner::REASON_QUEUE;

		return $this->placement($driverIds[0], $reasonCode, $candidates['zoneByDriver']);
	}

	/**
	 * @param non-empty-list<int> $driverIds
	 * @param callable(int): int $countOf
	 * @return list<int> the drivers with the lowest count in the given order, at least one
	 */
	private function fewest(array $driverIds, callable $countOf): array
	{
		$counts = [];
		foreach ($driverIds as $driverId)
		{
			$counts[$driverId] = $countOf($driverId);
		}

		return array_keys($counts, min($counts), true);
	}

	/**
	 * @param StoredStop $stop
	 * @param list<StoredStop> $stops
	 */
	private function countOverlapping(array $stop, array $stops): int
	{
		$count = 0;
		foreach ($stops as $other)
		{
			if (!$this->hasWindow($other) || $this->windowsOverlap($stop, $other))
			{
				$count++;
			}
		}

		return $count;
	}

	/**
	 * @param StoredStop $left
	 * @param StoredStop $right
	 */
	private function windowsOverlap(array $left, array $right): bool
	{
		return
			($left['windowFrom'] ?? 0) < ($right['windowTo'] ?? DistributionScope::DAY_END)
			&& ($right['windowFrom'] ?? 0) < ($left['windowTo'] ?? DistributionScope::DAY_END)
		;
	}

	/**
	 * @param StoredStop $stop
	 */
	private function hasWindow(array $stop): bool
	{
		return $stop['windowFrom'] !== null || $stop['windowTo'] !== null;
	}

	/**
	 * @param array<int, int> $zoneByDriver
	 * @return Placement
	 */
	private function placement(?int $driverId, ?string $reasonCode, array $zoneByDriver): array
	{
		return [
			'driverId' => $driverId,
			'reasonCode' => $reasonCode,
			'reasonZoneId' => $driverId === null ? null : $zoneByDriver[$driverId],
			'reasonValue' => null,
		];
	}
}
