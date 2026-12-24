<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\CheckInPeriod;

final class PeriodMarkerPage
{
	/**
	 * @param list<PeriodMarker> $markers
	 * @param PeriodMarkerPosition|null $next position of the last marker of the page when more markers follow it
	 */
	public function __construct(
		public readonly array $markers,
		public readonly ?PeriodMarkerPosition $next,
	)
	{
	}
}
