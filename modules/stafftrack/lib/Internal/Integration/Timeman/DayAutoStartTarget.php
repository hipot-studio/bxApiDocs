<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Timeman;

use Bitrix\Main\Type\Date;

/**
 * What the automatic start of the work day aims at right now, as work time tracking resolves it: the period (a day or
 * a planned shift), its start and the window the automatic start may happen in, whether the day is a working one and
 * may be started from a browser, the state of the day for the period and the automatic start already done in it.
 * All moments are UTC timestamps.
 */
final readonly class DayAutoStartTarget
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
	 * @param string $dayState one of DAY_STATE_*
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
	)
	{
	}

	public function isInWindow(int $timestamp): bool
	{
		return $timestamp >= $this->windowFrom && $timestamp <= $this->windowTo;
	}

	/**
	 * The local date of the employee the period belongs to - the date its key ends with: a night shift belongs to the
	 * date it starts on.
	 */
	public function getPeriodDate(): ?Date
	{
		if (preg_match('/(\d{4}-\d{2}-\d{2})$/', $this->periodKey, $matches) !== 1)
		{
			return null;
		}

		try
		{
			return new Date($matches[1], 'Y-m-d');
		}
		catch (\Throwable)
		{
			return null;
		}
	}
}
