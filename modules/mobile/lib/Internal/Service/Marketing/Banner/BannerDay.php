<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Banner;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Mobile\Internal\Service\Marketing\Time\PortalCalendar;

/**
 * The day of the portal the banners count in: the state of the day, a showing and a refusal for the day
 * all belong to the day of the portal calendar, never to the day of the server, and the client waits until
 * the moment the next one starts.
 */
final class BannerDay
{
	public const FORMAT = 'Y-m-d';

	private readonly PortalCalendar $calendar;
	/** @var \Closure(): DateTime the current moment */
	private readonly \Closure $now;

	/**
	 * @param (\Closure(): DateTime)|null $now the current moment; the clock of the server when not given
	 */
	public function __construct(?PortalCalendar $calendar = null, ?\Closure $now = null)
	{
		$this->calendar = $calendar ?? new PortalCalendar();
		$this->now = $now ?? static fn(): DateTime => new DateTime();
	}

	public function now(): DateTime
	{
		return ($this->now)();
	}

	/**
	 * @return array{day: string, nextDayAt: int} the day of the portal, Y-m-d, and the moment its next day
	 *     starts, a Unix timestamp
	 */
	public function info(?DateTime $moment = null): array
	{
		$moment ??= $this->now();

		return ['day' => $this->dayOf($moment), 'nextDayAt' => $this->nextDayAt($moment)];
	}

	public function date(?DateTime $moment = null): Date
	{
		return new Date($this->dayOf($moment ?? $this->now()), self::FORMAT);
	}

	public function dayOf(DateTime $moment): string
	{
		return $this->calendar->toCalendarTime($moment)->format(self::FORMAT);
	}

	/**
	 * The midnight after the day of the portal as a real moment, with the offset of the portal at that
	 * midnight.
	 */
	public function nextDayAt(DateTime $moment): int
	{
		return $this->calendar->nextDayAt($moment);
	}
}
