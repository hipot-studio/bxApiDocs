<?php

namespace Bitrix\Location\Routing;

final class RouteLeg
{
	public function __construct(
		private readonly int $distance,
		private readonly int $duration,
		private readonly ?string $polyline = null,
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
	 * Polyline of precision 6 for this leg.
	 */
	public function getPolyline(): ?string
	{
		return $this->polyline;
	}
}
