<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Service\WorkdayStart;

use Bitrix\Main\Type\Date;
use Bitrix\Timeman\Helper\TimeDictionary;
use Bitrix\Timeman\Helper\TimeHelper;
use Bitrix\Timeman\Model\Schedule\Schedule as LegacySchedule;
use Bitrix\Timeman\Model\Schedule\ScheduleTable;
use Bitrix\Timeman\Model\Worktime\Record\WorktimeRecord;
use Bitrix\Timeman\Provider\Schedule\ScheduleProvider;
use Bitrix\Timeman\Provider\Schedule\ShiftPlanProvider;
use Bitrix\Timeman\Repository\Worktime\WorktimeRepository;
use Bitrix\Timeman\Service\DependencyManager;
use Bitrix\Timeman\Service\Worktime\Action\ShiftsManager;
use Bitrix\Timeman\Service\Worktime\Action\ShiftWithDate;
use Bitrix\Timeman\Service\Worktime\Action\WorktimeRecordManager;
use Bitrix\Timeman\V2\Internal\Repository\RecordIntentStateRepository;
use Bitrix\Timeman\V2\Internal\Repository\RecordStartRepository;

/**
 * The target of the auto start of the user's work day at a moment.
 *
 * The period is a shift of a shift schedule when the shift plan of the user holds one over yesterday, today and
 * tomorrow: the shift whose window holds the moment, else the next shift starting today, else the last one started
 * today. A night shift belongs to the date it starts on. Without such a shift the period is the local day, started
 * by {@see DayStartResolver} with no lead and with no days started by the auto start in the history; so is it for a
 * set of schedules holding a flextime one, as timeman starts such a set by the flextime schedule with no shift.
 * The window spans WINDOW_BEFORE_START_SECONDS before the start to WINDOW_AFTER_START_SECONDS after it. The window
 * of a shift opens no earlier than timeman takes a start for the shift: MAX_SHIFT_START_OFFSET of its schedule before
 * it, and once a shift of the plan before it, not worked and taken by a start instead, is over. An earlier start
 * would take another shift or none.
 *
 * The first use date of the welcome box feeds the start of the day; a user without the box state gets it stamped,
 * nothing else of the box state is written.
 */
class AutoStartTargetResolver
{
	public const WINDOW_BEFORE_START_SECONDS = 1200;
	public const WINDOW_AFTER_START_SECONDS = 7200;

	private const SHIFT_PLAN_DAYS_AROUND = 3;

	private readonly ScheduleProvider $scheduleProvider;
	private readonly ShiftPlanProvider $shiftPlanProvider;

	public function __construct(
		private readonly RecordIntentStateRepository $stateRepository,
		private readonly DayStartResolver $dayStartResolver,
		private readonly WorkingDayResolver $workingDayResolver,
		private readonly RecordStartRepository $recordStartRepository,
		private readonly WorktimeRepository $worktimeRepository,
		?ScheduleProvider $scheduleProvider = null,
		?ShiftPlanProvider $shiftPlanProvider = null,
	)
	{
		$this->scheduleProvider = $scheduleProvider ?? DependencyManager::getInstance()->getScheduleProvider();
		$this->shiftPlanProvider = $shiftPlanProvider ?? DependencyManager::getInstance()->getShiftPlanProvider();
	}

	public function resolve(int $userId, int $nowUtc): ResolvedAutoStartTarget
	{
		$timeZone = TimeHelper::getInstance()->getUserDateTimeZone($userId);
		$userNow = (new \DateTime('@' . $nowUtc))->setTimezone($timeZone);
		// The schedules the start of the day takes, see WorktimeActionList.
		$schedules = $this->scheduleProvider->findSchedulesCollectionByUserId($userId);
		$shiftPlan = $this->preloadShiftPlan($userId, $userNow);
		$shiftsManager = new ShiftsManager($userId, $schedules, $shiftPlan);
		$record = $this->worktimeRepository->findLatestRecord($userId);

		// A set with a flextime schedule is started by it with no shift, see ShiftsManager::getScheduleToStart().
		$shift = $shiftsManager->hasFlextimeSchedule() ? null : $this->findTargetShift($shiftsManager, $userNow);
		if ($shift !== null)
		{
			$kind = ResolvedAutoStartTarget::KIND_SHIFT;
			$periodKey = $this->shiftPeriodKey($shift);
			$dayStartAt = $shift->getDateTimeStart()->getTimestamp();
			$windowFrom = $this->getShiftWindowFrom(
				$shiftsManager,
				$shift,
				$this->findRecordShift($shiftsManager, $record),
			);
			$isWorkingDay = true;
		}
		else
		{
			$kind = ResolvedAutoStartTarget::KIND_DAY;
			$periodKey = $this->dayPeriodKey($userNow);
			$dayStart = $this->dayStartResolver->resolve(
				$userId,
				$nowUtc,
				$this->getFirstUseAt($userId, $nowUtc),
				$schedules,
				excludeAutoStarts: true,
			);
			$dayStartAt = $this->dayStartResolver->toUtc($dayStart, $nowUtc, $timeZone, 0);
			$windowFrom = $dayStartAt - self::WINDOW_BEFORE_START_SECONDS;
			$isWorkingDay = $this->workingDayResolver->isWorkingDay(
				$userId,
				\DateTimeImmutable::createFromMutable($userNow),
				$schedules,
				$shiftPlan,
			);
		}

		$isBrowserStartAllowed = LegacySchedule::isDeviceAllowed(
			ScheduleTable::ALLOWED_DEVICES_BROWSER,
			$shiftsManager->getScheduleToStart(clone $userNow),
		);
		$autoStart = $this->recordStartRepository->findAutoStartInPeriod($userId, $periodKey);

		return new ResolvedAutoStartTarget(
			periodKey: $periodKey,
			kind: $kind,
			dayStartAt: $dayStartAt,
			windowFrom: $windowFrom,
			windowTo: $dayStartAt + self::WINDOW_AFTER_START_SECONDS,
			isWorkingDay: $isWorkingDay,
			isBrowserStartAllowed: $isBrowserStartAllowed,
			dayState: $this->resolveDayState($record, $shiftsManager, $userNow, $periodKey, $shift !== null),
			isAutoStartedInPeriod: $autoStart !== null,
			autoStartRecordId: $autoStart['recordId'] ?? null,
			autoStartedAt: $autoStart['createdAt'] ?? null,
			scheduleId: $shift === null ? null : (int)$shift->getSchedule()->getId(),
			shiftId: $shift === null ? null : (int)$shift->getShift()->getId(),
		);
	}

	/**
	 * The plan of the user for the shift search of one target, read by one query instead of one per shift and date:
	 * the target shift is looked up over yesterday, today and tomorrow, and the window of a shift is checked by the
	 * shift a start takes up to two hours after its start, looked up a day around. SHIFT_PLAN_DAYS_AROUND days around
	 * today hold them all.
	 */
	private function preloadShiftPlan(int $userId, \DateTime $userNow): ShiftPlanProvider
	{
		$today = (clone $userNow)->setTime(0, 0);
		$dateFrom = (clone $today)->modify('-' . self::SHIFT_PLAN_DAYS_AROUND . ' days');
		$dateTo = (clone $today)->modify('+' . self::SHIFT_PLAN_DAYS_AROUND . ' days');

		return new PreloadedShiftPlanProvider(
			$this->shiftPlanProvider,
			$userId,
			new Date($dateFrom->format('Y-m-d'), 'Y-m-d'),
			new Date($dateTo->format('Y-m-d'), 'Y-m-d'),
		);
	}

	/**
	 * A shift of a shift schedule from the plan of the user for yesterday, today and tomorrow: the one whose window
	 * holds now, else the next one starting today, else the last one started today. The shifts of a fixed schedule
	 * are not planned and make no shift target.
	 */
	private function findTargetShift(ShiftsManager $shiftsManager, \DateTime $userNow): ?ShiftWithDate
	{
		$today = (clone $userNow)->setTime(0, 0);
		$from = (clone $today)->modify('-1 day');
		// The end date is not iterated: yesterday, today and tomorrow.
		$to = (clone $today)->modify('+2 days');

		$candidates = [];
		foreach ($shiftsManager->buildShiftWithDates($from, $to, checkShiftPlan: true) as $shiftWithDate)
		{
			if ($shiftWithDate->getSchedule()->isShifted())
			{
				$candidates[] = $shiftWithDate;
			}
		}

		usort(
			$candidates,
			static fn (ShiftWithDate $first, ShiftWithDate $second): int =>
				[$first->getDateTimeStart()->getTimestamp(), (int)$first->getShift()->getId()]
				<=> [$second->getDateTimeStart()->getTimestamp(), (int)$second->getShift()->getId()],
		);

		$nowUtc = $userNow->getTimestamp();
		foreach ($candidates as $candidate)
		{
			$startAt = $candidate->getDateTimeStart()->getTimestamp();
			if (
				$nowUtc >= $startAt - $this->getShiftWindowLead($candidate)
				&& $nowUtc <= $startAt + self::WINDOW_AFTER_START_SECONDS
			)
			{
				return $candidate;
			}
		}

		$todayDate = $userNow->format('Y-m-d');
		$lastStartedToday = null;
		foreach ($candidates as $candidate)
		{
			if ($candidate->getDateTimeStart()->format('Y-m-d') !== $todayDate)
			{
				continue;
			}
			if ($candidate->getDateTimeStart()->getTimestamp() > $nowUtc)
			{
				return $candidate;
			}
			$lastStartedToday = $candidate;
		}

		return $lastStartedToday;
	}

	/**
	 * The moment the window of the shift opens: WINDOW_BEFORE_START_SECONDS before its start at most and no earlier
	 * than a start takes the shift, see WorktimeActionList. A start takes the shift of the plan sorted first among
	 * those open to a start, so a shift of the plan before this one, not worked, keeps it till that shift is over;
	 * the window opens after it then, and is empty when that comes after the window ends.
	 */
	private function getShiftWindowFrom(
		ShiftsManager $shiftsManager,
		ShiftWithDate $shift,
		?ShiftWithDate $recordShift,
	): int
	{
		$timeZone = $shift->getDateTimeStart()->getTimezone();
		$windowFrom = $shift->getDateTimeStart()->getTimestamp() - $this->getShiftWindowLead($shift);
		$windowTo = $shift->getDateTimeStart()->getTimestamp() + self::WINDOW_AFTER_START_SECONDS;
		while ($windowFrom <= $windowTo)
		{
			$moment = (new \DateTime('@' . $windowFrom))->setTimezone($timeZone);
			$taken = $shiftsManager->buildRelevantShiftWithDate($moment, $recordShift);
			if ($taken === null || $taken->isEqualsTo($shift) || !$taken->getSchedule()->isShifted())
			{
				break;
			}

			// A shift of a shift schedule is open to a start till an hour after its end, see ShiftWithDate.
			$overAt = $taken->getDateTimeEnd()->getTimestamp() + TimeDictionary::SECONDS_PER_HOUR + 1;
			if (!$taken->endedByTime((new \DateTime('@' . $overAt))->setTimezone($timeZone)))
			{
				break;
			}

			$windowFrom = $overAt;
		}

		return $windowFrom;
	}

	/**
	 * The shift of the latest record that bounds the next shift of a start, see
	 * WorktimeActionList::getRelevantShiftWithDate(): none for a schedule that is no longer the user's.
	 */
	private function findRecordShift(ShiftsManager $shiftsManager, ?WorktimeRecord $record): ?ShiftWithDate
	{
		if ($record === null || !$shiftsManager->containsSchedule((int)$record->get('SCHEDULE_ID')))
		{
			return null;
		}

		$recordStart = $record->buildRecordedStartDateTime();

		return $recordStart === null
			? null
			: $shiftsManager->buildRelevantRecordShiftWithDate(
				$recordStart,
				$record->obtainSchedule(),
				$record->obtainShift(),
			)
		;
	}

	/**
	 * How long before its start the window of the shift opens at most: as timeman takes a start for the shift, see
	 * ShiftWithDate::isEligibleToStart(), WINDOW_BEFORE_START_SECONDS at most.
	 */
	private function getShiftWindowLead(ShiftWithDate $shift): int
	{
		return min(
			self::WINDOW_BEFORE_START_SECONDS,
			max(0, $shift->getSchedule()->getAllowedMaxShiftStartOffset()),
		);
	}

	/**
	 * The state of the latest record of the user: an unclosed one is opened or paused, or expired when timeman would
	 * no longer resume it; a closed one holds the period when it was started for it.
	 */
	private function resolveDayState(
		?WorktimeRecord $record,
		ShiftsManager $shiftsManager,
		\DateTime $userNow,
		string $periodKey,
		bool $isShiftPeriod,
	): string
	{
		if ($record === null)
		{
			return ResolvedAutoStartTarget::DAY_STATE_NONE;
		}

		// As the start of the day does: only a closed record with a stop lets a new day start.
		if (!$record->isClosed() || (int)$record->get('RECORDED_STOP_TIMESTAMP') <= 0)
		{
			$recordManager = new WorktimeRecordManager(
				$record,
				$record->obtainSchedule(),
				$record->obtainShift(),
				$userNow,
				$shiftsManager,
			);
			if ($recordManager->isRecordExpired())
			{
				return ResolvedAutoStartTarget::DAY_STATE_EXPIRED;
			}

			return $record->isPaused()
				? ResolvedAutoStartTarget::DAY_STATE_PAUSED
				: ResolvedAutoStartTarget::DAY_STATE_OPENED
			;
		}

		$recordPeriodKey = $this->recordPeriodKey($record, $shiftsManager, $userNow->getTimezone(), $isShiftPeriod);

		return $recordPeriodKey === $periodKey
			? ResolvedAutoStartTarget::DAY_STATE_CLOSED_IN_PERIOD
			: ResolvedAutoStartTarget::DAY_STATE_NONE;
	}

	/**
	 * The period the record was started for: the local day of its start or, for a shift period, the shift of the
	 * record on the date timeman relates the start to.
	 */
	private function recordPeriodKey(
		WorktimeRecord $record,
		ShiftsManager $shiftsManager,
		\DateTimeZone $timeZone,
		bool $isShiftPeriod,
	): ?string
	{
		$recordStart = (new \DateTime('@' . (int)$record->get('RECORDED_START_TIMESTAMP')))->setTimezone($timeZone);
		if (!$isShiftPeriod)
		{
			return $this->dayPeriodKey($recordStart);
		}

		$recordShift = $shiftsManager->buildRelevantRecordShiftWithDate(
			$recordStart,
			$record->obtainSchedule(),
			$record->obtainShift(),
		);

		return $recordShift === null ? null : $this->shiftPeriodKey($recordShift);
	}

	private function getFirstUseAt(int $userId, int $nowUtc): int
	{
		$state = $this->stateRepository->getByUserId($userId);
		if ($state === null)
		{
			$state = $this->stateRepository->initFirstUse($userId, $nowUtc)->getData();
		}

		$firstUseAt = (int)($state['FIRST_USE_AT'] ?? 0);

		return $firstUseAt > 0 ? $firstUseAt : $nowUtc;
	}

	private function dayPeriodKey(\DateTime $localDateTime): string
	{
		return 'D' . $localDateTime->format('Y-m-d');
	}

	private function shiftPeriodKey(ShiftWithDate $shift): string
	{
		return 'S' . (int)$shift->getShift()->getId() . '-' . $shift->getDateTimeStart()->format('Y-m-d');
	}
}
