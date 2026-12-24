<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office\DayStart;

final readonly class OfficeZoneMatch
{
	/** @param array{id: int, latitude: float, longitude: float, geoRadius: int}|null $office */
	public function __construct(
		public ZoneMatch $match,
		public ?array $office = null,
	)
	{
	}
}
