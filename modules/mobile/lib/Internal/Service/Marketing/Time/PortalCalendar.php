<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Time;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;

/**
 * The calendar conditions are read in: days, weekdays and the clock of the portal zone
 * (`main/default_time_zone`), the zone the send window of the series is counted in. Reading the day
 * boundary in the server zone instead puts the day of a condition one day off on every portal whose
 * offset moves it across server midnight.
 *
 * The zone is the one of the portal and not the one of whoever is authorized: the offset is taken
 * through CTimeZone directly rather than through DateTime::toUserTime(), which resolves the personal
 * zone of the current user. The agent runs without a user and would get the portal zone either way,
 * but a dev page runs under an administrator, and a preview must show the day the agent will decide on.
 */
class PortalCalendar
{
	private const WALL_CLOCK_FORMAT = 'Y-m-d\TH:i';
	private const SECONDS_PER_DAY = 86400;

	/**
	 * The same moment expressed in the portal calendar: the date, the weekday and the clock of the
	 * result are the portal ones, its timestamp is no longer the moment it came from.
	 */
	public function toCalendarTime(DateTime $moment): DateTime
	{
		$moment = (clone $moment)->setDefaultTimeZone();
		$offset = \CTimeZone::getTimezoneOffset('', $moment);

		return $offset === 0
			? $moment
			: $moment->add(($offset < 0 ? '-' : '') . 'PT' . abs($offset) . 'S')
		;
	}

	/**
	 * The moment the next day of the portal starts, a Unix timestamp. The midnight is built in the portal
	 * zone itself, so its offset is the one of the next day: a shift of the clock that night does not move
	 * it by the shift, as a midnight moved back by the offset of the current moment would be.
	 */
	public function nextDayAt(DateTime $moment): int
	{
		return (clone $moment)
			->setTimeZone($this->getPortalZone())
			->setTime(0, 0, 0)
			->add('1 day')
			->getTimestamp()
		;
	}

	/**
	 * The moment a wall clock of the portal names, a Unix timestamp. A minute the clocks skip names the first
	 * moment after the gap, a minute they repeat names its first passage.
	 *
	 * @param string $wallClock BannerDefinition::MOMENT_FORMAT, 'Y-m-d\TH:i'
	 * @throws \InvalidArgumentException when the wall clock is not a minute of a real day in that format
	 */
	public function momentOf(string $wallClock): int
	{
		$utc = new \DateTimeZone('UTC');
		$parsed = \DateTimeImmutable::createFromFormat('!' . self::WALL_CLOCK_FORMAT, $wallClock, $utc);
		if ($parsed === false || $parsed->format(self::WALL_CLOCK_FORMAT) !== $wallClock)
		{
			throw new \InvalidArgumentException('Not a wall clock of the portal: "' . $wallClock . '".');
		}

		$zone = $this->getPortalZone();
		$naive = $parsed->getTimestamp();
		$transitions = $zone->getTransitions($naive - self::SECONDS_PER_DAY, $naive + self::SECONDS_PER_DAY);
		$offsets = array_unique(array_column($transitions, 'offset'));

		$passages = array_filter(
			array_map(static fn(int $offset): int => $naive - $offset, $offsets),
			static fn(int $moment): bool => (new \DateTimeImmutable('@' . $moment))
				->setTimezone($zone)
				->format(self::WALL_CLOCK_FORMAT) === $wallClock,
		);
		if ($passages !== [])
		{
			return min($passages);
		}

		for ($i = 1, $count = count($transitions); $i < $count; $i++)
		{
			$at = $transitions[$i]['ts'];
			if ($at + $transitions[$i - 1]['offset'] <= $naive && $naive < $at + $transitions[$i]['offset'])
			{
				return $at;
			}
		}

		throw new \InvalidArgumentException('No moment of the portal shows "' . $wallClock . '".');
	}

	public function day(DateTime $moment): string
	{
		return $this->toCalendarTime($moment)->format('Y-m-d');
	}

	/**
	 * ISO-8601 day of the week: 1 for Monday through 7 for Sunday.
	 */
	public function weekday(DateTime $moment): int
	{
		return (int)$this->toCalendarTime($moment)->format('N');
	}

	/**
	 * The zone of the portal, the server one while the zones are off.
	 */
	private function getPortalZone(): \DateTimeZone
	{
		$timezone = \CTimeZone::OptionEnabled()
			? Option::get('main', 'default_time_zone', '')
			: '';

		if ($timezone !== '')
		{
			try
			{
				return new \DateTimeZone($timezone);
			}
			catch (\Exception)
			{
				// An invalid portal zone falls back to the server calendar, as in CTimeZone.
			}
		}

		return new \DateTimeZone(date_default_timezone_get());
	}
}
