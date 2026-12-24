<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;

final class RouteClock
{
	public static function secondsInZone(Date $date, DateTime $instant, \DateTimeZone $zone): int
	{
		$timestamp = $instant->getTimestamp();
		$midnight = new \DateTimeImmutable($date->format('Y-m-d'), new \DateTimeZone('UTC'));

		return $timestamp + $zone->getOffset(new \DateTimeImmutable('@' . $timestamp)) - $midnight->getTimestamp();
	}

	/**
	 * Wall-clock seconds on the route date, in the planning user's time zone.
	 * Negative values are possible when the route was issued before that date.
	 */
	public static function seconds(Date $date, DateTime $instant, int $userId): int
	{
		$offset = (int)\CTimeZone::GetOffset($userId, false, $instant);
		$serverDay = new \DateTimeImmutable($date->format('Y-m-d'), new \DateTimeZone('UTC'));
		$serverTime = (new \DateTimeImmutable('@' . $instant->getTimestamp()))
			->setTimezone(new \DateTimeZone(date_default_timezone_get()));

		return $instant->getTimestamp() + $serverTime->getOffset() + $offset - $serverDay->getTimestamp();
	}
}
