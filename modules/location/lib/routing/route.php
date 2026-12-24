<?php

namespace Bitrix\Location\Routing;

final class Route
{
	/**
	 * @param list<RouteLeg> $legs
	 */
	public function __construct(
		private readonly int $distance,
		private readonly int $duration,
		private readonly array $legs,
	)
	{
	}

	public function getDistance(): int
	{
		return $this->distance;
	}

	public function getDuration(): int
	{
		return $this->duration;
	}

	/**
	 * @return list<RouteLeg>
	 */
	public function getLegs(): array
	{
		return $this->legs;
	}
}
