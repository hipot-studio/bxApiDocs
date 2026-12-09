<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

final readonly class CheckInFocus
{
	public function __construct(
		public int $checkInId,
		public int $employeeId,
		public float $lat,
		public float $lon,
		public string $address,
		public int $timestamp,
		public int $timezoneOffset,
		public string $dateCreate,
		public bool $isToday,
		public CheckInFocusScope $scope = CheckInFocusScope::Route,
		public string $description = '',
	)
	{
	}

	/**
	 * @param array<int, array> $markers
	 */
	public function findMarkerId(array $markers): ?int
	{
		foreach ($markers as $marker)
		{
			if (($marker['checkInId'] ?? null) === $this->checkInId && isset($marker['id']))
			{
				return (int)$marker['id'];
			}
		}

		return null;
	}
}
