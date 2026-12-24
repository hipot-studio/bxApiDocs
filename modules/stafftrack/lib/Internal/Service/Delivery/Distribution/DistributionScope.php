<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

use Bitrix\Main\ArgumentException;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/**
 * The stops of a date a distribution places. A stop is automatic when it has a driver and is neither issued nor
 * pinned; it is unsuitable when its driver is not a candidate of its point. The default scope takes the stops without
 * a driver and the unsuitable ones, the other scope takes every stop that is neither issued nor pinned. A selection
 * limits either scope to the chosen stops without a driver. Stops of deleted activities are left out entirely.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-type ScopeCounts array{new: int, all: int, pinned: int, issued: int, distributed: int}
 */
class DistributionScope
{
	public const NEW = 'new';
	public const ALL = 'all';

	/** A window without an end runs to the end of the day, in minutes from midnight. */
	public const DAY_END = 1440;

	/**
	 * Splits the stops of a date into the ones the scope places and the ones that stay as they are, and counts them
	 * for the dialog of the distribution.
	 *
	 * @param list<StoredStop> $stops
	 * @param array<int, true> $deletedActivityIds
	 * @param list<int> $selectedStopIds the stops the logist picked, empty for the whole scope
	 * @return array{scope: list<StoredStop>, fixed: list<StoredStop>, counts: ScopeCounts} scope in the order the
	 *     stops are placed: with a window by its end, then by its start, then by identifier; then without a window by
	 *     identifier. The counts do not depend on the scope: new and all are the sizes of both scopes, distributed are
	 *     the automatic stops with a suitable driver
	 * @throws ArgumentException
	 */
	public function split(
		array $stops,
		array $deletedActivityIds,
		CandidatePool $pool,
		string $scope,
		array $selectedStopIds = [],
	): array
	{
		if ($scope !== self::NEW && $scope !== self::ALL)
		{
			throw new ArgumentException('Unknown scope of distribution: ' . $scope, 'scope');
		}

		$selected = $selectedStopIds === [] ? null : array_fill_keys($selectedStopIds, true);

		$counts = ['new' => 0, 'all' => 0, 'pinned' => 0, 'issued' => 0, 'distributed' => 0];
		$placed = [];
		$fixed = [];
		foreach ($stops as $stop)
		{
			$activityId = $stop['visitId'];
			if ($activityId !== null && isset($deletedActivityIds[$activityId]))
			{
				continue;
			}

			if ($stop['issueId'] !== null)
			{
				$counts['issued']++;
				$fixed[] = $stop;
			}
			elseif ($stop['isPinned'])
			{
				$counts['pinned']++;
				$fixed[] = $stop;
			}
			elseif ($stop['driverId'] !== null && $pool->keepsAssignment($stop['driverId']))
			{
				$counts['distributed']++;
				$fixed[] = $stop;
			}
			elseif ($stop['driverId'] === null || !$this->isSuitable($stop, $pool))
			{
				$counts['new']++;
				$counts['all']++;
				$this->place($stop, $selected, $placed, $fixed);
			}
			else
			{
				$counts['distributed']++;
				$counts['all']++;
				if ($scope === self::ALL)
				{
					$this->place($stop, $selected, $placed, $fixed);
				}
				else
				{
					$fixed[] = $stop;
				}
			}
		}

		usort($placed, $this->compareForPlacing(...));

		return ['scope' => $placed, 'fixed' => $fixed, 'counts' => $counts];
	}

	/**
	 * @param StoredStop $stop
	 * @param array<int, true>|null $selected
	 * @param list<StoredStop> $placed
	 * @param list<StoredStop> $fixed
	 */
	private function place(array $stop, ?array $selected, array &$placed, array &$fixed): void
	{
		if ($selected === null || ($stop['driverId'] === null && isset($selected[$stop['id']])))
		{
			$placed[] = $stop;
		}
		else
		{
			$fixed[] = $stop;
		}
	}

	/**
	 * @param StoredStop $stop
	 */
	private function isSuitable(array $stop, CandidatePool $pool): bool
	{
		$candidates = $pool->forPoint($stop['latitude'], $stop['longitude']);

		return isset($candidates['zoneByDriver'][$stop['driverId']]);
	}

	/**
	 * @param StoredStop $left
	 * @param StoredStop $right
	 */
	private function compareForPlacing(array $left, array $right): int
	{
		$leftHasWindow = $left['windowFrom'] !== null || $left['windowTo'] !== null;
		$rightHasWindow = $right['windowFrom'] !== null || $right['windowTo'] !== null;
		if ($leftHasWindow !== $rightHasWindow)
		{
			return $leftHasWindow ? -1 : 1;
		}

		if (!$leftHasWindow)
		{
			return $left['id'] <=> $right['id'];
		}

		return
			[$left['windowTo'] ?? self::DAY_END, $left['windowFrom'] ?? 0, $left['id']]
			<=> [$right['windowTo'] ?? self::DAY_END, $right['windowFrom'] ?? 0, $right['id']]
		;
	}
}
