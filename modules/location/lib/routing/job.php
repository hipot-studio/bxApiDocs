<?php

namespace Bitrix\Location\Routing;

final class Job
{
	/**
	 * @param list<array{int, int}> $timeWindows seconds from midnight
	 */
	public function __construct(
		private readonly int $id,
		private readonly int $placeIndex,
		private readonly int $serviceSeconds,
		private readonly array $timeWindows,
	)
	{
	}

	public function getId(): int
	{
		return $this->id;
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
