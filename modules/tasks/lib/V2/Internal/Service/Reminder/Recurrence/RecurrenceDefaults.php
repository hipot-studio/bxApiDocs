<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence;

use Bitrix\Main\Config\Option;
use Bitrix\Tasks\V2\Internal\Repository\UserRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;

final class RecurrenceDefaults
{
	private const WEEK_DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

	public function __construct(
		private readonly UserRepositoryInterface $userRepository,
	)
	{
	}

	public function forUser(int $userId, ?int $timestamp = null): array
	{
		return self::forTimeZoneId(
			$this->userRepository->getTimeZoneId($userId),
			$timestamp,
		);
	}

	public static function forTimeZoneId(
		?string $timeZoneId,
		?int $timestamp = null,
		?string $defaultTimeZoneId = null,
	): array
	{
		$timeZoneId = self::normalizeTimeZoneId($timeZoneId, $defaultTimeZoneId);
		$date = (new DateTimeImmutable('@' . ($timestamp ?? time())))
			->setTimezone(new DateTimeZone($timeZoneId))
		;

		return [
			'startDate' => $date->format('Y-m-d'),
			'time' => $date->format('H:i'),
			'timeZoneId' => $timeZoneId,
			'weekDays' => [self::WEEK_DAYS[(int)$date->format('N') - 1]],
			'monthDay' => (int)$date->format('j'),
		];
	}

	public static function normalizeTimeZoneId(?string $timeZoneId, ?string $defaultTimeZoneId = null): string
	{
		if (self::isTimeZoneId($timeZoneId))
		{
			return (string)$timeZoneId;
		}

		$defaultTimeZoneId ??= Option::get('main', 'default_time_zone', '');
		if (self::isTimeZoneId($defaultTimeZoneId))
		{
			return (string)$defaultTimeZoneId;
		}

		$serverTimeZoneId = date_default_timezone_get();

		return self::isTimeZoneId($serverTimeZoneId) ? $serverTimeZoneId : 'UTC';
	}

	private static function isTimeZoneId(?string $timeZoneId): bool
	{
		if ($timeZoneId === null || $timeZoneId === '')
		{
			return false;
		}

		static $ianaTimeZones = null;
		$ianaTimeZones ??= array_fill_keys(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);

		return isset($ianaTimeZones[$timeZoneId]);
	}
}
