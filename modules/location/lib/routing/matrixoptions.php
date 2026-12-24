<?php

namespace Bitrix\Location\Routing;

final class MatrixOptions
{
	public function __construct(
		private readonly int $deadlineSeconds = 20,
		private readonly TravelProfile $profile = TravelProfile::Car,
	)
	{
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
