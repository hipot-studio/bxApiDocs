<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\CheckInPeriod;

final class PeriodDistance
{
	/**
	 * @param list<DayDistance> $days
	 */
	public function __construct(
		public readonly int $userId,
		public readonly LocalPeriod $period,
		public readonly int $totalMeters,
		public readonly array $days,
	)
	{
	}
}
