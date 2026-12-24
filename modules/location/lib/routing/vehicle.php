<?php

namespace Bitrix\Location\Routing;

final class Vehicle
{
	/**
	 * @param ?array{int, int} $timeWindow seconds from midnight
	 */
	public function __construct(
		private readonly int $id,
		private readonly ?int $startIndex,
		private readonly ?int $endIndex,
		private readonly ?array $timeWindow,
		private readonly TravelProfile $profile = TravelProfile::Car,
	)
	{
	}

	public function getId(): int
	{
		return $this->id;
	}

	public function getStartIndex(): ?int
	{
		return $this->startIndex;
	}

	public function getEndIndex(): ?int
	{
		return $this->endIndex;
	}

	/**
	 * @return ?array{int, int}
	 */
	public function getTimeWindow(): ?array
	{
		return $this->timeWindow;
	}

	public function getProfile(): TravelProfile
	{
		return $this->profile;
	}
}
