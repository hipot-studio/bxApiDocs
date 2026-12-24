<?php

namespace Bitrix\Sender\Dispatch;

use Bitrix\Main\Config\Option;
use Bitrix\Main\UserTable;

/**
 * Clock of the schedule author.
 *
 * A wall clock is a \DateTime in UTC that shows the date and time of the author clock:
 * calendar arithmetic on it is not affected by DST switches of any time zone.
 */
final class ScheduleClock
{
	private const UTC = 'UTC';

	private \DateTimeZone $zone;
	private int $shift;

	/**
	 * @param \DateTimeZone $zone Time zone of the author clock.
	 * @param int $shift Fixed shift of the clock from the zone, in seconds.
	 */
	private function __construct(\DateTimeZone $zone, int $shift = 0)
	{
		$this->zone = $zone;
		$this->shift = $shift;
	}

	/**
	 * Clock shifted from the server one by a fixed offset.
	 *
	 * @param int $seconds Offset in seconds.
	 * @return self
	 */
	public static function createByOffset(int $seconds): self
	{
		return new self(self::getServerZone(), $seconds);
	}

	/**
	 * Clock of the time zone.
	 *
	 * @param \DateTimeZone $zone Time zone.
	 * @return self
	 */
	public static function createByZone(\DateTimeZone $zone): self
	{
		return new self($zone);
	}

	/**
	 * Clock of the user, resolved as \CTimeZone::GetOffset($userId, true) does.
	 *
	 * @param int|null $userId User ID.
	 * @return self
	 */
	public static function createForUser(?int $userId): self
	{
		$userId = (int)$userId;

		return self::createForUsers([$userId])[$userId];
	}

	/**
	 * Clocks of the users by one query, resolved as \CTimeZone::GetOffset($userId, true) does.
	 *
	 * @param int[] $userIds User IDs.
	 * @return self[] Clocks by user ID.
	 */
	public static function createForUsers(array $userIds): array
	{
		$userIds = array_unique(array_map('intval', $userIds));
		$clocks = array_fill_keys($userIds, self::createByOffset(0));
		if (!\CTimeZone::OptionEnabled())
		{
			return $clocks;
		}

		$foreignIds = [];
		foreach ($userIds as $userId)
		{
			if (!$userId)
			{
				continue;
			}

			if (self::isCurrentUser($userId))
			{
				$clocks[$userId] = self::createByZoneName(self::getCurrentUserZoneName());
			}
			else
			{
				$foreignIds[] = $userId;
				$clocks[$userId] = self::createByZoneName('');
			}
		}

		if (!$foreignIds)
		{
			return $clocks;
		}

		$users = UserTable::getList([
			'select' => ['ID', 'TIME_ZONE', 'TIME_ZONE_OFFSET'],
			'filter' => ['@ID' => $foreignIds],
		]);
		while ($user = $users->fetch())
		{
			$zoneName = (string)$user['TIME_ZONE'];
			$clocks[(int)$user['ID']] = $zoneName === ''
				? self::createByOffset((int)$user['TIME_ZONE_OFFSET'])
				: self::createByZoneName($zoneName)
			;
		}

		return $clocks;
	}

	/**
	 * Offset of the clock from the server one at the moment.
	 *
	 * @param int $timestamp Moment.
	 * @return int Offset in seconds.
	 */
	public function getOffset(int $timestamp): int
	{
		return $this->getUtcOffset($timestamp) - self::getServerZone()->getOffset(new \DateTime('@' . $timestamp));
	}

	/**
	 * Wall clock of the author at the moment.
	 *
	 * @param int $timestamp Moment.
	 * @return \DateTime
	 */
	public function getWallClock(int $timestamp): \DateTime
	{
		return (new \DateTime('@' . ($timestamp + $this->getUtcOffset($timestamp))))
			->setTimezone(new \DateTimeZone(self::UTC))
		;
	}

	/**
	 * Moment the author clock shows the wall clock.
	 *
	 * A wall clock skipped by a DST switch is moved forward, as PHP does it.
	 *
	 * @param \DateTime $wallClock Wall clock.
	 * @return int Timestamp.
	 */
	public function getTimestamp(\DateTime $wallClock): int
	{
		$zoneClock = gmdate('Y-m-d H:i:s', $wallClock->getTimestamp() - $this->shift);

		return (new \DateTime($zoneClock, $this->zone))->getTimestamp();
	}

	private function getUtcOffset(int $timestamp): int
	{
		return $this->zone->getOffset(new \DateTime('@' . $timestamp)) + $this->shift;
	}

	private static function createByZoneName(string $zoneName): self
	{
		if ($zoneName === '')
		{
			$zoneName = (string)Option::get('main', 'default_time_zone', '');
		}

		if ($zoneName === '')
		{
			return self::createByOffset(0);
		}

		try
		{
			return self::createByZone(new \DateTimeZone($zoneName));
		}
		catch (\Exception)
		{
			return self::createByOffset(0);
		}
	}

	private static function isCurrentUser(int $userId): bool
	{
		global $USER;

		return is_object($USER) && (int)$USER->GetID() === $userId;
	}

	private static function getCurrentUserZoneName(): string
	{
		global $USER;

		$zoneName = (string)$USER->GetParam('TIME_ZONE');
		if ($zoneName === '' && \CTimeZone::IsAutoTimeZone($USER->GetParam('AUTO_TIME_ZONE')))
		{
			$zoneName = (string)\CTimeZone::getTzCookie();
		}

		return $zoneName;
	}

	private static function getServerZone(): \DateTimeZone
	{
		return new \DateTimeZone(date_default_timezone_get());
	}
}
