<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

final class TimingReason
{
	private const PORTAL_HOURS_PREFIX = 'portal_hours_';
	private const CODES = [
		OnTimeGoal::REASON_ON_TIME,
		OnTimeGoal::REASON_LATE,
		OnTimeGoal::REASON_DAY_OVERFLOW,
		FewerCarsGoal::REASON_FEWER_CARS,
		FewerCarsGoal::REASON_OTHERS_LATE,
	];

	public static function fromPortalHours(?string $code): ?string
	{
		return self::requiresScheduleAccess($code) ? self::PORTAL_HOURS_PREFIX . $code : $code;
	}

	public static function requiresScheduleAccess(?string $code): bool
	{
		return in_array($code, self::CODES, true);
	}

	public static function displayCode(string $storedCode): string
	{
		if (str_starts_with($storedCode, self::PORTAL_HOURS_PREFIX))
		{
			return substr($storedCode, strlen(self::PORTAL_HOURS_PREFIX));
		}

		return $storedCode;
	}
}
