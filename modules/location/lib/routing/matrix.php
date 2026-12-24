<?php

namespace Bitrix\Location\Routing;

final class Matrix
{
	/**
	 * @param list<list<?int>> $durations seconds
	 * @param list<list<?int>> $distances meters
	 * @param list<?float> $sourceSnaps
	 * @param list<?float> $destinationSnaps
	 */
	public function __construct(
		private readonly array $durations,
		private readonly array $distances,
		private readonly array $sourceSnaps,
		private readonly array $destinationSnaps,
	)
	{
	}

	public function getDuration(int $i, int $j): ?int
	{
		return $this->durations[$i][$j] ?? null;
	}

	public function getDistance(int $i, int $j): ?int
	{
		return $this->distances[$i][$j] ?? null;
	}

	public function getSourceSnapDistance(int $i): ?float
	{
		return $this->sourceSnaps[$i] ?? null;
	}

	public function getDestinationSnapDistance(int $j): ?float
	{
		return $this->destinationSnaps[$j] ?? null;
	}

	public function getSourcesCount(): int
	{
		return count($this->durations);
	}

	public function getDestinationsCount(): int
	{
		return count($this->durations[0] ?? []);
	}
}
