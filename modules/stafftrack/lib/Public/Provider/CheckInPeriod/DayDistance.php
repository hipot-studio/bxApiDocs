<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\CheckInPeriod;

final class DayDistance
{
	public function __construct(
		public readonly string $date,
		public readonly int $meters,
		public readonly int $pointCount,
		public readonly bool $hasRemovedGeo,
		public readonly bool $isClosed,
		public readonly int $longestGapSec,
	)
	{
	}
}
