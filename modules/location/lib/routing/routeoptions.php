<?php

namespace Bitrix\Location\Routing;

final class RouteOptions
{
	public function __construct(
		private readonly bool $geometry = true,
		private readonly int $deadlineSeconds = 20,
		private readonly TravelProfile $profile = TravelProfile::Car,
	)
	{
	}

	public function isGeometryRequested(): bool
	{
		return $this->geometry;
	}

	public function getDeadlineSeconds(): int
	{
		return $this->deadlineSeconds;
	}

	public function getProfile(): TravelProfile
	{
		return $this->profile;
	}
}
