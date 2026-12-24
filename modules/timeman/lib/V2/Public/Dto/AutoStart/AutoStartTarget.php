<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Dto\AutoStart;

use Bitrix\Main\Type\Contract\Arrayable;
use Bitrix\Timeman\V2\Internal\Service\WorkdayStart\ResolvedAutoStartTarget;

/**
 * What the auto start of the user's work day aims at right now: the period (a day or a planned shift), its start
 * without any lead and the window the auto start may happen in, whether the day is a working one and may be started
 * from a browser, the state of the user's work day for the period and the auto start already done in it.
 * All moments are UTC timestamps.
 */
final readonly class AutoStartTarget implements Arrayable
{
	public const KIND_DAY = ResolvedAutoStartTarget::KIND_DAY;
	public const KIND_SHIFT = ResolvedAutoStartTarget::KIND_SHIFT;

	public const DAY_STATE_NONE = ResolvedAutoStartTarget::DAY_STATE_NONE;
	public const DAY_STATE_OPENED = ResolvedAutoStartTarget::DAY_STATE_OPENED;
	public const DAY_STATE_PAUSED = ResolvedAutoStartTarget::DAY_STATE_PAUSED;
	public const DAY_STATE_CLOSED_IN_PERIOD = ResolvedAutoStartTarget::DAY_STATE_CLOSED_IN_PERIOD;
	public const DAY_STATE_EXPIRED = ResolvedAutoStartTarget::DAY_STATE_EXPIRED;

	/**
	 * @param string $periodKey D{Y-m-d} of the local day or S{shiftId}-{Y-m-d} of the local date the shift starts on
	 * @param string $kind one of KIND_*
	 * @param string $dayState one of DAY_STATE_*: the latest record of the user is opened, paused, closed
	 * within the period, left unclosed since an earlier period, or there is no record holding the period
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

	public function toArray(): array
	{
		return [
			'periodKey' => $this->periodKey,
			'kind' => $this->kind,
			'dayStartAt' => $this->dayStartAt,
			'windowFrom' => $this->windowFrom,
			'windowTo' => $this->windowTo,
			'isWorkingDay' => $this->isWorkingDay,
			'isBrowserStartAllowed' => $this->isBrowserStartAllowed,
			'dayState' => $this->dayState,
			'isAutoStartedInPeriod' => $this->isAutoStartedInPeriod,
			'autoStartRecordId' => $this->autoStartRecordId,
			'autoStartedAt' => $this->autoStartedAt,
		];
	}
}
