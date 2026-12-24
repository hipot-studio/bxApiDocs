<?php

namespace Bitrix\Location\Routing;

final class ShipmentStep
{
	/**
	 * @param list<array{int, int}> $timeWindows seconds from midnight
	 */
	public function __construct(
		private readonly int $placeIndex,
		private readonly int $serviceSeconds,
		private readonly array $timeWindows,
	)
	{
	}

	public function getPlaceIndex(): int
	{
		return $this->placeIndex;
	}

	public function getServiceSeconds(): int
	{
		return $this->serviceSeconds;
	}

	/**
	 * @return list<array{int, int}>
	 */
	public function getTimeWindows(): array
	{
		return $this->timeWindows;
	}
}
