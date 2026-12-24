<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Service\WorkdayStart;

/**
 * The target of the auto start of the user's work day as {@see AutoStartTargetResolver} resolves it: the period
 * (a day or a planned shift), its start without any lead and the window of the auto start, whether the day is
 * a working one and may be started from a browser, the state of the day for the period and the auto start already
 * done in it. A shift period names the schedule and the shift the day has to be started by.
 * All moments are UTC timestamps.
 */
final readonly class ResolvedAutoStartTarget
{
	public const KIND_DAY = 'day';
	public const KIND_SHIFT = 'shift';

	public const DAY_STATE_NONE = 'none';
	public const DAY_STATE_OPENED = 'opened';
	public const DAY_STATE_PAUSED = 'paused';
	public const DAY_STATE_CLOSED_IN_PERIOD = 'closedInPeriod';
	public const DAY_STATE_EXPIRED = 'expired';

	/**
	 * @param string $periodKey D{Y-m-d} of the local day or S{shiftId}-{Y-m-d} of the local date the shift starts on
	 * @param string $kind one of KIND_*
	 * @param string $dayState one of DAY_STATE_*: the latest record of the user is opened, paused, closed
	 * within the period, left unclosed since an earlier period, or there is no record holding the period
	 * @param int|null $scheduleId the schedule of the shift of a shift period, null for a day
	 * @param int|null $shiftId the shift of a shift period, null for a day
	 */
	public function __construct(
		public string $periodKey,
		public string $kind,
		public int $dayStartAt,
		public int $windowFrom,
		public int $windowTo,
		public bool $isWorkingDay,
		public bool $isBrowserStartAllowed,
		public string $dayState,
		public bool $isAutoStartedInPeriod,
		public ?int $autoStartRecordId = null,
		public ?int $autoStartedAt = null,
		public ?int $scheduleId = null,
		public ?int $shiftId = null,
	)
	{
	}

	public function isInWindow(int $timestamp): bool
	{
		return $timestamp >= $this->windowFrom && $timestamp <= $this->windowTo;
	}
}
