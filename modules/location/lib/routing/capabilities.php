<?php

namespace Bitrix\Location\Routing;

final class Capabilities
{
	public const LIMIT_TABLE_POINTS = 'tablePoints';
	public const LIMIT_ROUTE_WAYPOINTS = 'routeWaypoints';
	public const LIMIT_OPTIMIZE_JOBS = 'optimizeJobs';

	/**
	 * @param list<TravelProfile> $profiles
	 * @param array<string, int> $limits
	 */
	public function __construct(
		private readonly array $profiles,
		private readonly bool $optimization,
		private readonly array $limits,
	)
	{
	}

	/**
	 * @return list<TravelProfile>
	 */
	public function getProfiles(): array
	{
		return $this->profiles;
	}

	public function isOptimizationSupported(): bool
	{
		return $this->optimization;
	}

	public function getLimit(string $name): ?int
	{
		return $this->limits[$name] ?? null;
	}
}
