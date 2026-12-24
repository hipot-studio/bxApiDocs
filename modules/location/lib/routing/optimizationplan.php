<?php

namespace Bitrix\Location\Routing;

final class OptimizationPlan
{
	/**
	 * @param array<int, list<int>> $routes vehicle id => job ids in order
	 * @param list<int> $unassignedJobIds
	 * @param array<int, list<array{type: 'job'|'pickup'|'delivery', id: int}>> $steps vehicle id => steps in order
	 * @param list<int> $unassignedShipmentIds
	 */
	public function __construct(
		private readonly array $routes,
		private readonly array $unassignedJobIds,
		private readonly array $steps = [],
		private readonly array $unassignedShipmentIds = [],
	)
	{
	}

	/**
	 * @return array<int, list<int>>
	 */
	public function getRoutes(): array
	{
		return $this->routes;
	}

	/**
	 * @return list<int>
	 */
	public function getUnassignedJobIds(): array
	{
		return $this->unassignedJobIds;
	}

	/**
	 * @return array<int, list<array{type: 'job'|'pickup'|'delivery', id: int}>>
	 */
	public function getSteps(): array
	{
		return $this->steps;
	}

	/**
	 * @return list<int>
	 */
	public function getUnassignedShipmentIds(): array
	{
		return $this->unassignedShipmentIds;
	}
}
