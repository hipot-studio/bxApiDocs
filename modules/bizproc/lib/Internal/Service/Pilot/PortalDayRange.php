<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Pilot;

use Bitrix\Main\Type\DateTime;
use CTimeZone;

/**
 * The moments a period of calendar days of the portal is bounded by - the pair of
 * {@see \Bitrix\Bizproc\Internal\Service\StartStat\PortalDate}, which answers the opposite question:
 * which day a moment belongs to.
 *
 * Both days given belong to the period, so it is half-open in moments: it opens at the midnight of its
 * first day and stops at the midnight that opens the day after its last one. The days are the days of
 * the portal and never the days of whoever asks: a report of a period is about the portal, and two
 * viewers of two zones have to read one period out of the same pair of days.
 */
final class PortalDayRange
{
	private const DAY_PATTERN = '/^\d{4}-\d{2}-\d{2}$/D';

	private function __construct(
		private readonly string $firstDay,
		private readonly string $lastDay,
	)
	{
	}

	/**
	 * A period of two calendar days of the portal, both of them included. Null while either value names
	 * no day of the calendar; a period given the other way round is built all the same and answers
	 * {@see self::isReversed()}, so the caller can tell the two cases apart in its own message.
	 */
	public static function ofDays(mixed $firstDay, mixed $lastDay): ?self
	{
		$first = self::dayOf($firstDay);
		$last = self::dayOf($lastDay);

		if ($first === null || $last === null)
		{
			return null;
		}

		return new self($first, $last);
	}

	public function firstDay(): string
	{
		return $this->firstDay;
	}

	public function lastDay(): string
	{
		return $this->lastDay;
	}

	/** The period runs backwards: the day it begins with is later than the day it ends with. */
	public function isReversed(): bool
	{
		return $this->firstDay > $this->lastDay;
	}

	/** The first moment of the period, included. */
	public function from(): DateTime
	{
		return self::dayStart($this->firstDay);
	}

	/** The first moment after the period, excluded. */
	public function until(): DateTime
	{
		return self::dayStart(self::nextDay($this->lastDay));
	}

	private static function dayOf(mixed $value): ?string
	{
		$day = trim((string)$value);
		if (preg_match(self::DAY_PATTERN, $day) !== 1)
		{
			return null;
		}

		[$year, $month, $date] = array_map('intval', explode('-', $day));

		return checkdate($month, $date, $year) ? $day : null;
	}

	private static function nextDay(string $day): string
	{
		return date('Y-m-d', strtotime($day . ' +1 day'));
	}

	/**
	 * The midnight the given calendar day of the portal opens with. The offset belongs to the day itself
	 * and not to the moment of the question: a period read in November has to keep the boundaries the
	 * days of March had, or a report of one day would carry an hour of its neighbour.
	 *
	 * Two steps, because the offset is asked about a moment while the moment is what is being looked for:
	 * the midnight of the server names the day closely enough to read the offset that day really had, and
	 * the second reading lands on the midnight of the portal. A day a transition shortens or lengthens
	 * keeps its own boundaries this way instead of getting a fixed 24 hours.
	 */
	private static function dayStart(string $day): DateTime
	{
		$serverMidnight = (new DateTime($day . ' 00:00:00', 'Y-m-d H:i:s'))->getTimestamp();
		$approximate = $serverMidnight - self::portalOffsetAt($serverMidnight);

		return DateTime::createFromTimestamp($serverMidnight - self::portalOffsetAt($approximate));
	}

	private static function portalOffsetAt(int $moment): int
	{
		return CTimeZone::getTimezoneOffset('', DateTime::createFromTimestamp($moment));
	}
}
