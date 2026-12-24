<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Service\WorkdayStart;

use Bitrix\Timeman\Helper\TimeHelper;
use Bitrix\Timeman\Model\Schedule\ScheduleCollection as LegacyScheduleCollection;
use Bitrix\Timeman\V2\Internal\Repository\RecordRepository;

/**
 * The start of the user's day of a fixed or flextime schedule or of no schedule at all, by its sources in order:
 * the history of the user's closed records, the shift start of the schedule, 05:00 while collecting data during
 * the first days of use, then 09:00. The start carries no lead: the caller decides on it when placing the start on
 * the local day through {@see toUtc()}.
 */
class DayStartResolver
{
	public const DATA_COLLECTION_START = 18000; // 05:00
	public const FALLBACK_START = 32400; // 09:00
	public const HISTORY_DAYS = 14;
	public const HISTORY_RANGE_PERCENT = 80;
	public const DATA_COLLECTION_DAYS = 7;

	private const SECONDS_PER_DAY = 86400;

	private readonly TimeHelper $timeHelper;

	public function __construct(
		private readonly RecordRepository $recordRepository,
	)
	{
		$this->timeHelper = TimeHelper::getInstance();
	}

	/**
	 * @param int $firstUseAt UTC timestamp the data collection of the user is counted from
	 * @param LegacyScheduleCollection $schedules the user's schedules loaded with their shifts
	 * @param bool $excludeAutoStarts leave the records started by the auto start out of the history: the auto
	 *                                start begins the day at the opening of its window, so its own starts would
	 *                                move the day start earlier day by day. The data collection is counted from
	 *                                $firstUseAt either way.
	 */
	public function resolve(
		int $userId,
		int $nowUtc,
		int $firstUseAt,
		LegacyScheduleCollection $schedules,
		bool $excludeAutoStarts = false,
	): DayStart
	{
		$historyRangeStart = $this->historyRangeStartSeconds($userId, $nowUtc, $excludeAutoStarts);
		if ($historyRangeStart !== null)
		{
			return new DayStart(DayStart::BASIS_HISTORY, $historyRangeStart);
		}

		$scheduleStartSeconds = $this->scheduleStartSeconds($schedules);
		if ($scheduleStartSeconds !== null)
		{
			return new DayStart(DayStart::BASIS_SCHEDULE, $scheduleStartSeconds);
		}

		if ($nowUtc < $firstUseAt + self::DATA_COLLECTION_DAYS * self::SECONDS_PER_DAY)
		{
			return new DayStart(DayStart::BASIS_DATA_COLLECTION, self::DATA_COLLECTION_START);
		}

		return new DayStart(DayStart::BASIS_DEFAULT, self::FALLBACK_START);
	}

	/**
	 * UTC timestamp of the start on the local day containing $nowUtc, $leadSeconds earlier but not earlier than the
	 * start of that day. The start of every source is set on the wall clock of the local day: on a DST transition
	 * day it neither slips into the previous day nor shifts by an hour.
	 */
	public function toUtc(DayStart $start, int $nowUtc, \DateTimeZone $tz, int $leadSeconds): int
	{
		return $this->localDayTimeUtc($nowUtc, $tz, max(0, $start->secondsOfDay - $leadSeconds));
	}

	/**
	 * Start of the narrowest range of the time of day holding HISTORY_RANGE_PERCENT of the local starts of the
	 * user's closed records over HISTORY_DAYS, so that rare early and late starts fall outside it. Of the ranges
	 * of equal width the earlier one is taken. Null when there are no closed records in the window.
	 */
	private function historyRangeStartSeconds(int $userId, int $nowUtc, bool $excludeAutoStarts): ?int
	{
		$fromTs = $nowUtc - self::HISTORY_DAYS * self::SECONDS_PER_DAY;
		$rows = $this->recordRepository->getClosedStartTimestampsByUserAndRange(
			$userId,
			$fromTs,
			$nowUtc,
			$excludeAutoStarts,
		);
		if (empty($rows))
		{
			return null;
		}

		$startSeconds = [];
		foreach ($rows as $row)
		{
			$startTs = (int)$row['RECORDED_START_TIMESTAMP'];
			if ($startTs <= 0)
			{
				continue;
			}
			$startSeconds[] = $this->timeHelper->convertUtcTimestampToDaySeconds($startTs, (int)$row['START_OFFSET']);
		}

		if ($startSeconds === [])
		{
			return null;
		}

		// The rows come in chronological order, not by the time of day.
		sort($startSeconds);

		$count = count($startSeconds);
		$rangeSize = (int)ceil($count * self::HISTORY_RANGE_PERCENT / 100);
		$rangeStart = $startSeconds[0];
		$rangeWidth = PHP_INT_MAX;
		for ($first = 0; $first + $rangeSize <= $count; $first++)
		{
			$width = $startSeconds[$first + $rangeSize - 1] - $startSeconds[$first];
			if ($width < $rangeWidth)
			{
				$rangeWidth = $width;
				$rangeStart = $startSeconds[$first];
			}
		}

		return $rangeStart;
	}

	/**
	 * WORK_TIME_START of the first shift of the user's first non-flextime schedule (local day seconds),
	 * or null when no active shift is available.
	 */
	private function scheduleStartSeconds(LegacyScheduleCollection $schedules): ?int
	{
		foreach ($schedules as $schedule)
		{
			$shifts = $schedule->obtainActiveShifts();
			foreach ($shifts as $shift)
			{
				return (int)$shift->getWorkTimeStart();
			}
		}

		return null;
	}

	/**
	 * UTC timestamp of the wall-clock time $daySeconds on the local day containing $nowUtc. $daySeconds is
	 * the time of day in seconds (H * 3600 + M * 60 + S), not the time elapsed since midnight: it is set on
	 * the clock of the user's real IANA zone, so it stays the same wall-clock time on a DST transition day
	 * (the local day may be 23h or 25h, not a fixed 24h). A time the clock skips moves forward by the gap, 02:30
	 * becoming 03:30; a time the clock repeats is the one after the transition, whenever in the day $nowUtc is.
	 */
	private function localDayTimeUtc(int $nowUtc, \DateTimeZone $timeZone, int $daySeconds): int
	{
		// For a repeated time PHP keeps the offset the date already has: the end of the day carries the one after
		// any transition of the day.
		$localDateTime = (new \DateTime('@' . $nowUtc))->setTimezone($timeZone)->setTime(23, 59, 59);
		$this->timeHelper->setTimeFromSeconds($localDateTime, $daySeconds);

		return $localDateTime->getTimestamp();
	}
}
