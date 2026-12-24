<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

/**
 * What a goal of the distribution gives the stops of the scope. A stop without a driver keeps the reason there is
 * none, or none when every driver of the zones of its point is absent.
 *
 * @phpstan-type Placement array{
 *     driverId: int|null,
 *     reasonCode: string|null,
 *     reasonZoneId: int|null,
 *     reasonValue: int|null,
 * }
 */
final class DistributionPlan
{
	/**
	 * @param array<int, Placement> $placements by identifier of the stop of the scope
	 * @param array<int, list<int>> $routes the order of the visits by driver, given by the goals that build routes
	 * @param list<int> $resetRouteDriverIds the drivers whose order by route goes back to the rule of the list
	 * @param list<int> $candidateDriverIds the candidates of the stops of the scope in the order of the drivers
	 * @param list<int> $freeDriverIds the candidates of the scope left without stops, given by the goals that name them
	 * @param array<int, int> $routeOffsets
	 * @param list<int> $shiftOverflowStopIds unassigned stops rejected at the end of a shift
	 */
	public function __construct(
		public readonly array $placements,
		public readonly array $routes = [],
		public readonly array $resetRouteDriverIds = [],
		public readonly array $candidateDriverIds = [],
		public readonly array $freeDriverIds = [],
		public readonly array $routeOffsets = [],
		public readonly array $shiftOverflowStopIds = [],
	)
	{
	}
}
