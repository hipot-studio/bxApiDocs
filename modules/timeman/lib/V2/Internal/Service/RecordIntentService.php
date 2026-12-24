<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Service;

use Bitrix\Timeman\Helper\TimeHelper;
use Bitrix\Timeman\Model\Schedule\Schedule as LegacySchedule;
use Bitrix\Timeman\Model\Schedule\ScheduleCollection as LegacyScheduleCollection;
use Bitrix\Timeman\Provider\Schedule\ScheduleProvider;
use Bitrix\Timeman\Service\DependencyManager;
use Bitrix\Timeman\Service\Worktime\Action\ShiftWithDate;
use Bitrix\Timeman\V2\Internal\Entity\Schedule\Schedule;
use Bitrix\Timeman\V2\Internal\Entity\Schedule\ScheduleCollection;
use Bitrix\Timeman\V2\Internal\Entity\Shift\Shift;
use Bitrix\Timeman\V2\Internal\Repository\RecordIntentStateRepository;
use Bitrix\Timeman\V2\Internal\Repository\RecordRepository;
use Bitrix\Timeman\V2\Internal\Repository\ScheduleRepository;
use Bitrix\Timeman\V2\Internal\Repository\ShiftRepository;
use Bitrix\Timeman\V2\Internal\Service\WorkdayStart\DayStart;
use Bitrix\Timeman\V2\Internal\Service\WorkdayStart\DayStartResolver;

/**
 * Resolves the welcome-box display state for a user (ALG-01): mode, periodKey, show window and the
 * effective maxShows for the current period. Idempotently stamps first-use and resets the period
 * row on a period change through {@see RecordIntentStateRepository}.
 *
 * The returned envelope mirrors DTO-01 plus the internal-only canShowNow derivative.
 */
class RecordIntentService
{
	public const MODE_DATA_COLLECTION = 'dataCollection';
	public const MODE_SMART = 'smart';
	public const MODE_SHIFT = 'shift';

	public const BASIS_HISTORY = DayStart::BASIS_HISTORY;
	public const BASIS_SCHEDULE = DayStart::BASIS_SCHEDULE;
	public const BASIS_SHIFT = 'shift';
	public const BASIS_DATA_COLLECTION = DayStart::BASIS_DATA_COLLECTION;
	public const BASIS_DEFAULT = DayStart::BASIS_DEFAULT;
	public const BASIS_PERIOD = 'period';

	public const MAX_SHOWS = 4;
	public const WEEKEND_MAX_SHOWS = 1;
	public const MAX_DISMISSES = 4;
	public const RETRY_INTERVAL_SECONDS = 3600;
	public const SHIFT_LEAD_SECONDS = 1200;
	public const HISTORY_LEAD_SECONDS = 1200;
	public const DATA_COLLECTION_START = DayStartResolver::DATA_COLLECTION_START;
	public const FALLBACK_START = DayStartResolver::FALLBACK_START;
	public const HISTORY_DAYS = DayStartResolver::HISTORY_DAYS;
	public const HISTORY_RANGE_PERCENT = DayStartResolver::HISTORY_RANGE_PERCENT;
	public const DATA_COLLECTION_DAYS = DayStartResolver::DATA_COLLECTION_DAYS;

	private readonly TimeHelper $timeHelper;
	private readonly ScheduleProvider $legacyScheduleProvider;
	private readonly DayStartResolver $dayStartResolver;

	public function __construct(
		private readonly RecordIntentStateRepository $stateRepository,
		RecordRepository $recordRepository,
		private readonly ScheduleRepository $scheduleRepository,
		private readonly ShiftRepository $shiftRepository,
		?ScheduleProvider $legacyScheduleProvider = null,
		?DayStartResolver $dayStartResolver = null,
	)
	{
		$this->timeHelper = TimeHelper::getInstance();
		$this->legacyScheduleProvider = $legacyScheduleProvider
			?? DependencyManager::getInstance()->getScheduleProvider();
		$this->dayStartResolver = $dayStartResolver ?? new DayStartResolver($recordRepository);
	}

	/**
	 * Builds the full intent envelope for the user, persisting first-use and period resets as needed.
	 * targetStartBasis is one of BASIS_* and names the source of the returned targetStartTimestamp, which is
	 * persisted by the first resolve of the period: BASIS_PERIOD when the sources have changed since and no
	 * longer give that target.
	 *
	 * @return array{
	 *     mode: string,
	 *     periodKey: string,
	 *     targetStartTimestamp: int,
	 *     periodEndTimestamp: int,
	 *     targetShiftStartTimestamp: int,
	 *     targetShiftStopTimestamp: int,
	 *     retryIntervalSeconds: int,
	 *     lastShownTimestamp: int,
	 *     maxShows: int,
	 *     maxDismisses: int,
	 *     showCount: int,
	 *     dismissCount: int,
	 *     suppressedUntilTimestamp: int,
	 *     hasTargetAction: bool,
	 *     shiftStartable: bool,
	 *     targetStartBasis: string,
	 *     canShowNow: bool
	 * }
	 */
	public function resolveSchedule(int $userId): array
	{
		$nowUtc = $this->timeHelper->getUtcNowTimestamp();

		$state = $this->stateRepository->getByUserId($userId);
		if ($state === null)
		{
			$initResult = $this->stateRepository->initFirstUse($userId, $nowUtc);
			$initState = $initResult->getData();
			$state = (is_array($initState) && $initState !== [])
				? $initState
				: $this->buildDefaultState($userId, $nowUtc);
		}

		$schedules = $this->scheduleRepository->findByUserId($userId);
		$legacySchedules = $this->loadLegacySchedulesWithShifts($schedules);

		$maxShows = self::MAX_SHOWS;
		// Interval of the target shift the box refers to (DTO-01 / addAbsence); null = no target shift.
		$targetShift = null;

		if ($this->hasShifted($schedules))
		{
			$shift = $this->resolveShift($userId);
			if ($shift === null || $shift->start === null || $shift->stop === null)
			{
				return $this->buildEnvelope(
					self::MODE_SHIFT,
					$state,
					$maxShows,
					periodKey: (string)$state['PERIOD_KEY'],
					targetStartAt: 0,
					periodEndAt: 0,
					nowUtc: $nowUtc,
					targetStartBasis: self::BASIS_SHIFT,
					targetShift: null,
					canShowNowOverride: false,
				);
			}

			$shiftStartTs = $shift->start->getTimestamp();
			$shiftEndTs = $shift->stop->getTimestamp();
			$timeZone = $this->timeHelper->getUserDateTimeZone($userId);

			$periodKey = 'S' . $shift->id . '-' . $this->localDate($shiftStartTs, $timeZone);
			$targetStartAt = $shiftStartTs - self::SHIFT_LEAD_SECONDS;
			$periodEndAt = $shiftEndTs;
			$mode = self::MODE_SHIFT;
			$targetShift = ['start' => $shiftStartTs, 'stop' => $shiftEndTs];

			$state = $this->maybeResetPeriod($userId, $state, $periodKey, $targetStartAt, $periodEndAt, $nowUtc);

			// For a shift schedule shows are forbidden once the actual shift is over, regardless of counters.
			$shiftIsOver = $nowUtc >= $shiftEndTs;

			// Surface the PERSISTED period the server actually enforces: if no reset happened (period still
			// active), the saved key/window stay in effect, so the client's registerShow guard matches.
			return $this->buildEnvelope(
				$mode,
				$state,
				$maxShows,
				periodKey: (string)$state['PERIOD_KEY'],
				targetStartAt: (int)$state['TARGET_START_AT'],
				periodEndAt: (int)$state['PERIOD_END_AT'],
				nowUtc: $nowUtc,
				targetStartBasis: $this->basisOfPersistedTarget($state, $targetStartAt, self::BASIS_SHIFT),
				targetShift: $targetShift,
				canShowNowOverride: $shiftIsOver ? false : null,
			);
		}

		$timeZone = $this->timeHelper->getUserDateTimeZone($userId);
		$periodKey = 'D' . $this->localDate($nowUtc, $timeZone);
		$periodEndAt = $this->startOfNextLocalDayUtc($nowUtc, $timeZone);

		$dayStart = $this->dayStartResolver->resolve(
			$userId,
			$nowUtc,
			(int)$state['FIRST_USE_AT'],
			$legacySchedules,
		);
		$targetStartBasis = $dayStart->basis;
		$mode = $dayStart->basis === DayStart::BASIS_DATA_COLLECTION ? self::MODE_DATA_COLLECTION : self::MODE_SMART;
		// Only the history start opens the window ahead of time: the schedule start, 05:00 and 09:00 have no lead.
		$targetStartAt = $this->dayStartResolver->toUtc(
			$dayStart,
			$nowUtc,
			$timeZone,
			$dayStart->basis === DayStart::BASIS_HISTORY ? self::HISTORY_LEAD_SECONDS : 0,
		);

		// Show window gate for the fixed working-day branch. For flextime/free schedules it stays true
		// and the window is bounded only by the local day (behaviour unchanged).
		$shiftStartable = true;

		if ($this->hasFixed($schedules))
		{
			$weekDay = $this->isoDayOfWeek($nowUtc, $timeZone);
			$fixedSchedule = $this->findFixedSchedule($legacySchedules);
			if ($fixedSchedule !== null && $fixedSchedule->getShiftByWeekDay($weekDay) === null)
			{
				// True day off of the fixed schedule: no startable shift, "Start" opens an out-of-plan day.
				$maxShows = self::WEEKEND_MAX_SHOWS;
			}
			elseif ($fixedSchedule !== null)
			{
				// Working day: the target shift is the very one Record.start would open. A null relevant
				// shift means now is outside [start - half; end + half] (endedByTime built in) → not startable.
				$relevantShift = $this->resolveStartableShift($userId, $legacySchedules);
				$shiftStartable = $relevantShift !== null;
				if ($relevantShift !== null)
				{
					$targetShift = [
						'start' => $relevantShift->getDateTimeStart()->getTimestamp(),
						'stop' => $relevantShift->getDateTimeEnd()->getTimestamp(),
					];
				}
			}
		}

		$state = $this->maybeResetPeriod($userId, $state, $periodKey, $targetStartAt, $periodEndAt, $nowUtc);

		// Surface the PERSISTED period the server actually enforces (see shift branch above).
		return $this->buildEnvelope(
			$mode,
			$state,
			$maxShows,
			periodKey: (string)$state['PERIOD_KEY'],
			targetStartAt: (int)$state['TARGET_START_AT'],
			periodEndAt: (int)$state['PERIOD_END_AT'],
			nowUtc: $nowUtc,
			targetStartBasis: $this->basisOfPersistedTarget($state, $targetStartAt, $targetStartBasis),
			targetShift: $targetShift,
			shiftStartable: $shiftStartable,
			canShowNowOverride: $shiftStartable ? null : false,
		);
	}

	/**
	 * UTC timestamp of the next local midnight of the user: the scope a verdict about the user's
	 * current local day may cover, whatever period the show window currently belongs to.
	 */
	public function getNextLocalDayStart(int $userId): int
	{
		return $this->startOfNextLocalDayUtc(
			$this->timeHelper->getUtcNowTimestamp(),
			$this->timeHelper->getUserDateTimeZone($userId),
		);
	}

	/**
	 * Resets the period row only when the computed key differs AND the stored period has ended.
	 * Until the stored period end the saved key stays in effect (timezone changes mid-period do not
	 * recreate the period).
	 */
	private function maybeResetPeriod(
		int $userId,
		array $state,
		string $periodKey,
		int $targetStartAt,
		int $periodEndAt,
		int $nowUtc,
	): array
	{
		if ((string)$state['PERIOD_KEY'] !== $periodKey && $nowUtc >= (int)$state['PERIOD_END_AT'])
		{
			$resetResult = $this->stateRepository->resetPeriod($userId, $periodKey, $targetStartAt, $periodEndAt);
			$resetState = $resetResult->getData();
			if (is_array($resetState) && $resetState !== [])
			{
				return $resetState;
			}
		}

		return $state;
	}

	/**
	 * The basis of the persisted target start the envelope reports. The target is kept until the period ends,
	 * so once the history or the schedule changes within the period, the source of this resolve gives another
	 * target and no longer explains the persisted one.
	 */
	private function basisOfPersistedTarget(array $state, int $targetStartAt, string $targetStartBasis): string
	{
		return (int)$state['TARGET_START_AT'] === $targetStartAt ? $targetStartBasis : self::BASIS_PERIOD;
	}

	/**
	 * @param array{start: int, stop: int}|null $targetShift Interval of the target shift (DTO-01); null = none.
	 */
	private function buildEnvelope(
		string $mode,
		array $state,
		int $maxShows,
		string $periodKey,
		int $targetStartAt,
		int $periodEndAt,
		int $nowUtc,
		string $targetStartBasis,
		?array $targetShift = null,
		bool $shiftStartable = true,
		?bool $canShowNowOverride = null,
	): array
	{
		$showCount = (int)$state['SHOW_COUNT'];
		$dismissCount = (int)$state['DISMISS_COUNT'];
		$suppressedUntil = (int)$state['SUPPRESSED_UNTIL'];
		$hasTargetAction = (string)$state['HAS_TARGET_ACTION'] === 'Y';
		$lastShownAt = (int)$state['LAST_SHOWN_AT'];

		$stateTargetStartAt = (int)$state['TARGET_START_AT'];
		$statePeriodEndAt = (int)$state['PERIOD_END_AT'];

		$canShowNow =
			$nowUtc >= $stateTargetStartAt
			&& $nowUtc < $statePeriodEndAt
			&& $showCount < $maxShows
			&& $dismissCount < self::MAX_DISMISSES
			&& $nowUtc >= $suppressedUntil
			// Server-side retry interval, unified across devices (AC-6): the next show is not earlier than
			// RETRY_INTERVAL_SECONDS after the previous one. LAST_SHOWN_AT = 0 does not block the first show.
			&& $nowUtc >= $lastShownAt + self::RETRY_INTERVAL_SECONDS
			&& !$hasTargetAction;

		if ($canShowNowOverride !== null)
		{
			$canShowNow = $canShowNowOverride && $canShowNow;
		}

		return [
			'mode' => $mode,
			'periodKey' => $periodKey,
			'targetStartTimestamp' => $targetStartAt,
			'periodEndTimestamp' => $periodEndAt,
			'targetShiftStartTimestamp' => (int)($targetShift['start'] ?? 0),
			'targetShiftStopTimestamp' => (int)($targetShift['stop'] ?? 0),
			'retryIntervalSeconds' => self::RETRY_INTERVAL_SECONDS,
			'lastShownTimestamp' => $lastShownAt,
			'maxShows' => $maxShows,
			'maxDismisses' => self::MAX_DISMISSES,
			'showCount' => $showCount,
			'dismissCount' => $dismissCount,
			'suppressedUntilTimestamp' => $suppressedUntil,
			'hasTargetAction' => $hasTargetAction,
			'shiftStartable' => $shiftStartable,
			'targetStartBasis' => $targetStartBasis,
			'canShowNow' => $canShowNow,
		];
	}

	private function hasShifted(ScheduleCollection $schedules): bool
	{
		return $schedules->find(
			static fn (Schedule $schedule): bool => $schedule->type === Schedule::TYPE_SHIFT,
		) !== null;
	}

	private function hasFixed(ScheduleCollection $schedules): bool
	{
		return $schedules->find(
			static fn (Schedule $schedule): bool => $schedule->type === Schedule::TYPE_FIXED,
		) !== null;
	}

	/**
	 * Nearest still-running shift (soonest start whose end is in the future), else the next shift.
	 */
	private function resolveShift(int $userId): ?Shift
	{
		$nowUtc = $this->timeHelper->getUtcNowTimestamp();
		$nearest = $this->shiftRepository->findNearestShifts($userId);

		$actual = null;
		foreach ($nearest as $shift)
		{
			if ($shift->start === null || $shift->stop === null)
			{
				continue;
			}
			if ($shift->stop->getTimestamp() <= $nowUtc)
			{
				continue;
			}
			if ($actual === null || $shift->start->getTimestamp() < $actual->start->getTimestamp())
			{
				$actual = $shift;
			}
		}

		if ($actual !== null)
		{
			return $actual;
		}

		$schedules = $this->scheduleRepository->findByUserId($userId);

		return $this->shiftRepository->findNextByUserId($userId, $schedules);
	}

	/**
	 * The shift Record.start would open right now (fixed working day): the relevant shift in the user's
	 * local timescale. Null when now is outside the startable window [start - half; end + half]
	 * (endedByTime built in), i.e. the shift can no longer be started.
	 */
	private function resolveStartableShift(int $userId, LegacyScheduleCollection $legacySchedules): ?ShiftWithDate
	{
		return DependencyManager::getInstance()
			->buildShiftsManager($userId, $legacySchedules)
			->buildRelevantShiftWithDate(new \DateTime('now', $this->timeHelper->getUserDateTimeZone($userId)));
	}

	private function findFixedSchedule(LegacyScheduleCollection $legacySchedules): ?LegacySchedule
	{
		foreach ($legacySchedules as $schedule)
		{
			if ($schedule->isFixed())
			{
				return $schedule;
			}
		}

		return null;
	}

	private function loadLegacySchedulesWithShifts(ScheduleCollection $schedules): LegacyScheduleCollection
	{
		return $this->legacyScheduleProvider->findSchedulesCollectionByIdsWithShifts($schedules->getIds());
	}

	/**
	 * Fallback state used only when the first-use init did not return a row (e.g. DB unavailable):
	 * keeps resolveSchedule total so the read path never throws on a missing state row.
	 */
	private function buildDefaultState(int $userId, int $nowUtc): array
	{
		return [
			'ID' => 0,
			'USER_ID' => $userId,
			'FIRST_USE_AT' => $nowUtc,
			'PERIOD_KEY' => '',
			'TARGET_START_AT' => 0,
			'PERIOD_END_AT' => 0,
			'SHOW_COUNT' => 0,
			'DISMISS_COUNT' => 0,
			'SUPPRESSED_UNTIL' => 0,
			'HAS_TARGET_ACTION' => 'N',
			'LAST_REGISTERED_AT' => 0,
			'LAST_SHOWN_AT' => 0,
		];
	}

	private function localDate(int $timestamp, \DateTimeZone $timeZone): string
	{
		return (new \DateTime('@' . $timestamp))->setTimezone($timeZone)->format('Ymd');
	}

	private function isoDayOfWeek(int $timestamp, \DateTimeZone $timeZone): int
	{
		return (int)(new \DateTime('@' . $timestamp))->setTimezone($timeZone)->format('N');
	}

	/**
	 * UTC timestamp of the start (00:00 local) of the local day following the one containing $nowUtc.
	 * Uses the user's real IANA zone so the day boundary is correct across DST transitions
	 * (the local day may be 23h or 25h, not a fixed 24h).
	 */
	private function startOfNextLocalDayUtc(int $nowUtc, \DateTimeZone $timeZone): int
	{
		return (new \DateTime('@' . $nowUtc))
			->setTimezone($timeZone)
			->setTime(0, 0, 0)
			->modify('+1 day')
			->getTimestamp();
	}
}
