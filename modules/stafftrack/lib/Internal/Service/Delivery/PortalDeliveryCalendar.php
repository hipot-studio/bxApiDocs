<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Config\Option;

final class PortalDeliveryCalendar
{
	private readonly \DateTimeImmutable $now;
	private readonly \DateTimeZone $timezone;

	public function __construct(?\DateTimeImmutable $now = null, ?\DateTimeZone $timezone = null)
	{
		$this->now = $now ?? new \DateTimeImmutable();
		$this->timezone = $timezone ?? $this->portalTimezone();
	}

	public function timestamp(): int
	{
		return $this->now->getTimestamp();
	}

	public function today(): string
	{
		return $this->now->setTimezone($this->timezone)->format('Y-m-d');
	}

	public function yesterday(): string
	{
		return $this->now->setTimezone($this->timezone)->modify('-1 day')->format('Y-m-d');
	}

	public function dateAt(int $timestamp): string
	{
		return $this->dateTimeAt($timestamp)->format('Y-m-d');
	}

	public function dateTimeAt(int $timestamp): \DateTimeImmutable
	{
		return (new \DateTimeImmutable('@' . $timestamp))->setTimezone($this->timezone);
	}

	public function planNotificationTime(string $date): int
	{
		return $date <= $this->today()
			? $this->timestamp()
			: (new \DateTimeImmutable($date . ' 08:00:00', $this->timezone))->getTimestamp()
		;
	}

	public function isValidDate(string $date): bool
	{
		$parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->timezone);

		return $parsed !== false && $parsed->format('Y-m-d') === $date;
	}

	private function portalTimezone(): \DateTimeZone
	{
		if (\CTimeZone::OptionEnabled())
		{
			$name = Option::get('main', 'default_time_zone', '');
			if ($name !== '')
			{
				try
				{
					return new \DateTimeZone($name);
				}
				catch (\Exception)
				{
				}
			}
		}

		return new \DateTimeZone(date_default_timezone_get());
	}
}
