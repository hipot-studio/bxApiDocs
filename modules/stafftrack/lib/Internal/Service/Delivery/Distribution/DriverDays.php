<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

/**
 * The working day of every driver for the goals that build routes: the driver's own day when he has one, the common
 * day otherwise. Where the days come from is the business of the caller, the goals only ask for a driver. With the
 * routing on every candidate has his own day: the bases of his route.
 */
final class DriverDays
{
	/**
	 * @param array<int, DayParams> $byDriver the own days of the drivers, by driver identifier
	 */
	public function __construct(
		private readonly DayParams $default,
		private readonly array $byDriver = [],
	)
	{
	}

	public function for(int $driverId): DayParams
	{
		return $this->byDriver[$driverId] ?? $this->default;
	}
}
