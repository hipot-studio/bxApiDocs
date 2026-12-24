<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverAssigner;
use Bitrix\StaffTrack\Internal\Service\Delivery\ListOrder;

/**
 * The goal "on time". A stop takes the candidate and the place in his route where it is in time, every stop of the
 * route in time stays in time, a late one gets no more late and the day fits, with the least growth of the way; then
 * the first driver in the order of the drivers, then the earliest place. Failing that, the place under the same rule
 * for the route and the day with the least lateness of the stop, then by the same order. Failing that, the stop gets
 * no driver: it does not fit the day of any candidate. A stop far from a road gets no driver either (PRD Р34): without
 * the time of the way any place would take it for free.
 *
 * The route of a driver is his stops kept: with issued ones, the order of the list, and a stop goes after the issued
 * ones and the ones with a manual place; otherwise the route a goal built before, or the rule of the list in place of
 * a manual or no order. Each driver is driven in his own day.
 *
 * The plan gives the route of every candidate of the scope as his stops that are not issued in the order of the
 * visits; a late stop gets its lateness in the final route rounded up to five minutes.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type Placement from DistributionPlan
 * @phpstan-type Place array{driverId: int, position: int, lateness: int}
 * @phpstan-type Choice array{place: Place, reasonCode: string}
 */
class OnTimeGoal implements DistributionGoal
{
	public const REASON_ON_TIME = 'on_time';
	public const REASON_LATE = 'late';
	public const REASON_DAY_OVERFLOW = 'day_overflow';

	private const LATENESS_STEP_MINUTES = 5;

	/** @var array<int, list<StoredStop>> the route of every driver with stops, by driver */
	private array $routes = [];
	/** @var array<int, int> */
	private array $keptCounts = [];
	/** @var array<int, int> unpositioned stops at the end of each route that a selection cannot move */
	private array $keptTailCounts = [];
	/** @var array<int, int> */
	private array $routeOffsets = [];

	/** @param array<int, RouteTimeline> $driverTimelines */
	public function __construct(
		private readonly RouteTimeline $timeline,
		private readonly DriverDays $days,
		private readonly bool $keepsFixedPositions = false,
		private readonly array $driverTimelines = [],
	)
	{
	}

	public function place(array $scope, array $fixed, CandidatePool $pool): DistributionPlan
	{
		$this->startRoutes($fixed);

		$placements = [];
		$shiftOverflowStopIds = [];
		$latenessByStop = [];
		$candidates = [];
		foreach ($scope as $stop)
		{
			$pointCandidates = $pool->forPoint($stop['latitude'], $stop['longitude']);
			$driverIds = array_values(array_filter(
				$pointCandidates['driverIds'],
				fn (int $id): bool => !$this->timelineFor($id)->isFarFromRoad($stop),
			));
			if ($driverIds === [] && $pointCandidates['driverIds'] !== [])
			{
				$placements[$stop['id']] = $this->placement(null, DriverAssigner::REASON_FAR_FROM_ROAD, null);

				continue;
			}

			$candidates += array_fill_keys($driverIds, true);
			if ($driverIds === [])
			{
				$reasonCode = $pointCandidates['status'] === CandidatePool::STATUS_ALL_ABSENT
					? null
					: $pointCandidates['status']
				;
				$placements[$stop['id']] = $this->placement(null, $reasonCode, null);

				continue;
			}

			$shiftOverflow = false;
			$choice = $this->choose($stop, $driverIds, $shiftOverflow);
			if ($choice === null)
			{
				$placements[$stop['id']] = $this->placement(null, self::REASON_DAY_OVERFLOW, null);
				if ($shiftOverflow)
				{
					$shiftOverflowStopIds[] = $stop['id'];
				}

				continue;
			}

			$place = $choice['place'];
			$this->routes[$place['driverId']] ??= [];
			array_splice($this->routes[$place['driverId']], $place['position'], 0, [$stop]);
			$placements[$stop['id']] = $this->placement(
				$place['driverId'],
				$choice['reasonCode'],
				$pointCandidates['zoneByDriver'][$place['driverId']],
			);
			if ($choice['reasonCode'] === self::REASON_LATE)
			{
				$latenessByStop[$stop['id']] = $place['lateness'];
			}
		}

		$candidateDriverIds = array_values(
			array_filter($pool->orderedDriverIds(), static fn (int $driverId): bool => isset($candidates[$driverId])),
		);

		return new DistributionPlan(
			placements: $this->withLateness($placements, $latenessByStop),
			routes: $this->routesOf($candidateDriverIds),
			candidateDriverIds: $candidateDriverIds,
			freeDriverIds: $this->freeOf($candidateDriverIds),
			routeOffsets: array_intersect_key($this->routeOffsets, array_flip($candidateDriverIds)),
			shiftOverflowStopIds: $shiftOverflowStopIds,
		);
	}

	/**
	 * Chooses the driver and the place of a stop among its candidates.
	 *
	 * @param StoredStop $stop
	 * @param non-empty-list<int> $driverIds the candidates of the point of the stop in the order of the drivers
	 * @return Choice|null null when the stop fits the day of none of them
	 */
	protected function choose(array $stop, array $driverIds, bool &$shiftOverflow): ?array
	{
		$place = $this->bestPlace($stop, $driverIds, false, $shiftOverflow);
		if ($place !== null)
		{
			return ['place' => $place, 'reasonCode' => self::REASON_ON_TIME];
		}

		$place = $this->bestPlace($stop, $driverIds, true, $shiftOverflow);
		if ($place !== null)
		{
			return ['place' => $place, 'reasonCode' => self::REASON_LATE];
		}

		return null;
	}

	/**
	 * Finds the place of the stop among the routes of the drivers: the least lateness of the stop, the least growth
	 * of the way, the first driver, the earliest place. The stops of the route in time stay in time, the late ones get
	 * no more late, the day fits.
	 *
	 * @param StoredStop $stop
	 * @param list<int> $driverIds in the order of the drivers
	 * @param bool $allowsLate whether the stop may be late; otherwise only the places where it is in time
	 * @return Place|null
	 */
	protected function bestPlace(array $stop, array $driverIds, bool $allowsLate, bool &$shiftOverflow): ?array
	{
		$best = null;
		$bestKey = null;
		foreach ($driverIds as $order => $driverId)
		{
			$route = $this->routes[$driverId] ?? [];
			$lastPosition = count($route) - ($this->keptTailCounts[$driverId] ?? 0);
			$insertions = $this->timelineFor($driverId)->insertions(
				$route,
				$stop,
				$this->keptCounts[$driverId] ?? 0,
				$this->days->for($driverId),
				$lastPosition,
				$shiftOverflow,
			);
			foreach ($insertions as $insertion)
			{
				if (!$allowsLate && $insertion['lateness'] > 0)
				{
					continue;
				}

				$key = [$insertion['lateness'], $insertion['addedTravel'], $order, $insertion['position']];
				if ($bestKey === null || $key < $bestKey)
				{
					$bestKey = $key;
					$best = [
						'driverId' => $driverId,
						'position' => $insertion['position'],
						'lateness' => $insertion['lateness'],
					];
				}
			}
		}

		return $best;
	}

	private function timelineFor(int $driverId): RouteTimeline
	{
		return $this->driverTimelines[$driverId] ?? $this->timeline;
	}

	/**
	 * Whether the driver has stops on the date: kept or placed so far.
	 */
	protected function hasStops(int $driverId): bool
	{
		return ($this->routes[$driverId] ?? []) !== [];
	}

	/**
	 * @param list<int> $candidateDriverIds
	 * @return list<int> the candidates the plan names free; this goal names none
	 */
	protected function freeOf(array $candidateDriverIds): array
	{
		return [];
	}

	/**
	 * @param list<StoredStop> $fixed
	 */
	private function startRoutes(array $fixed): void
	{
		$stopsByDriver = [];
		foreach ($fixed as $stop)
		{
			if ($stop['driverId'] !== null)
			{
				$stopsByDriver[$stop['driverId']][] = $stop;
			}
		}

		$listOrder = new ListOrder();
		$this->routes = [];
		$this->keptCounts = [];
		$this->keptTailCounts = [];
		$this->routeOffsets = [];
		foreach ($stopsByDriver as $driverId => $stops)
		{
			if ($this->keepsFixedPositions)
			{
				// A numbered stop goes after issued and positioned stops and before the unpositioned tail.
				$unpositioned = array_filter(
					$stops,
					static fn (array $stop): bool => $stop['issueId'] === null && $stop['sort'] === null,
				);
				$this->routes[$driverId] = $listOrder->sort($stops);
				$this->keptTailCounts[$driverId] = count($unpositioned);
				$this->keptCounts[$driverId] = count($stops) - $this->keptTailCounts[$driverId];
				$this->routeOffsets[$driverId] = (int)max([0, ...array_column($stops, 'sort')]);

				continue;
			}

			$issued = [];
			$notIssued = [];
			$hasManualOrder = false;
			foreach ($stops as $stop)
			{
				if ($stop['issueId'] !== null)
				{
					$issued[] = $stop;
				}
				else
				{
					$notIssued[] = $stop;
					$hasManualOrder = $hasManualOrder || $stop['sortSource'] === StopRepository::SORT_SOURCE_MANUAL;
				}
			}

			if ($issued === [])
			{
				$this->routes[$driverId] = $listOrder->sort($notIssued, !$hasManualOrder);
				$this->keptCounts[$driverId] = 0;

				continue;
			}

			$kept = array_values(array_filter(
				$stops,
				static fn (array $stop): bool => $stop['issueId'] !== null
					|| ($stop['sort'] !== null && $stop['sortSource'] !== StopRepository::SORT_SOURCE_ROUTE),
			));
			$this->routes[$driverId] = $listOrder->sort($stops);
			$this->keptCounts[$driverId] = count($kept);
			$this->routeOffsets[$driverId] = (int)max([0, ...array_column($kept, 'sort')]);
		}
	}

	/**
	 * @param list<int> $driverIds
	 * @return array<int, list<int>> the stops that are not issued in the order of the visits, by driver
	 */
	private function routesOf(array $driverIds): array
	{
		$routes = [];
		foreach ($driverIds as $driverId)
		{
			$route = $this->routes[$driverId] ?? [];
			$keptCount = $this->keptCounts[$driverId] ?? 0;
			$length = count($route) - $keptCount - ($this->keptTailCounts[$driverId] ?? 0);
			$routes[$driverId] = array_column(array_slice($route, $keptCount, $length), 'id');
		}

		return $routes;
	}

	/**
	 * Gives every late stop its lateness in the final route: a stop placed later may come before it, but not make it
	 * more late.
	 *
	 * @param array<int, Placement> $placements
	 * @param array<int, int> $latenessByStop the lateness the late stops were placed with
	 * @return array<int, Placement>
	 */
	private function withLateness(array $placements, array $latenessByStop): array
	{
		$latenessByDriver = [];
		foreach ($latenessByStop as $stopId => $placedLateness)
		{
			$placement = $placements[$stopId];
			$driverId = (int)$placement['driverId'];
			$latenessByDriver[$driverId] ??= $this->timelineFor($driverId)->simulate(
				$this->routes[$driverId],
				$this->days->for($driverId),
			)['lateness'];

			$lateness = max($placedLateness, $latenessByDriver[$driverId][$stopId]);
			$placement['reasonValue'] = intdiv(
				$lateness + self::LATENESS_STEP_MINUTES - 1,
				self::LATENESS_STEP_MINUTES,
			) * self::LATENESS_STEP_MINUTES;
			$placements[$stopId] = $placement;
		}

		return $placements;
	}

	/**
	 * @return Placement
	 */
	private function placement(?int $driverId, ?string $reasonCode, ?int $reasonZoneId): array
	{
		return [
			'driverId' => $driverId,
			'reasonCode' => $reasonCode,
			'reasonZoneId' => $reasonZoneId,
			'reasonValue' => null,
		];
	}
}
