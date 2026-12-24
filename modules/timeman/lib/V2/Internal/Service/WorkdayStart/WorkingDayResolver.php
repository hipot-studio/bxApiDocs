<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Service\WorkdayStart;

use Bitrix\Timeman\Model\Schedule\Calendar\Calendar;
use Bitrix\Timeman\Model\Schedule\Schedule as LegacySchedule;
use Bitrix\Timeman\Model\Schedule\ScheduleCollection as LegacyScheduleCollection;
use Bitrix\Timeman\Provider\Schedule\ShiftPlanProvider;
use Bitrix\Timeman\Repository\Schedule\CalendarRepository;
use Bitrix\Timeman\Service\DependencyManager;
use Bitrix\Timeman\Service\Worktime\Action\ShiftsManager;
use Bitrix\Timeman\V2\Internal\Integration\Calendar\PortalHolidays;

/**
 * Whether the user's local day is a working one by the type of each schedule of the user:
 * - fixed: the day of the week has a shift and is not a holiday of the schedule calendar;
 * - shift: a shift of the schedule is in the shift plan of the user on that date, a shift of the template alone
 *   does not make the day working;
 * - flextime, and no schedule at all: the day is not a holiday of the portal calendar.
 * Of several schedules any working one makes the day working.
 */
class WorkingDayResolver
{
	private readonly PortalHolidays $portalHolidays;
	private readonly CalendarRepository $calendarRepository;
	private readonly ShiftPlanProvider $shiftPlanProvider;

	public function __construct(
		?PortalHolidays $portalHolidays = null,
		?CalendarRepository $calendarRepository = null,
		?ShiftPlanProvider $shiftPlanProvider = null,
	)
	{
		$this->portalHolidays = $portalHolidays ?? new PortalHolidays();
		$this->calendarRepository = $calendarRepository
			?? DependencyManager::getInstance()->getCalendarRepository();
		$this->shiftPlanProvider = $shiftPlanProvider
			?? DependencyManager::getInstance()->getShiftPlanProvider();
	}

	/**
	 * @param \DateTimeImmutable $localDay a moment of the day, in the zone of the user
	 * @param LegacyScheduleCollection $schedules the user's schedules loaded with their shifts
	 */
	public function isWorkingDay(
		int $userId,
		\DateTimeImmutable $localDay,
		LegacyScheduleCollection $schedules,
		?ShiftPlanProvider $shiftPlanProvider = null,
	): bool
	{
		$byPortalHolidays = $schedules->count() === 0;
		$hasShifted = false;
		foreach ($schedules as $schedule)
		{
			if ($schedule->isFixed())
			{
				if ($this->isFixedWorkingDay($schedule, $localDay))
				{
					return true;
				}
			}
			elseif ($schedule->isShifted())
			{
				$hasShifted = true;
			}
			else
			{
				$byPortalHolidays = true;
			}
		}

		if ($hasShifted && $this->hasPlannedShift($userId, $localDay, $schedules, $shiftPlanProvider))
		{
			return true;
		}

		return $byPortalHolidays && !$this->portalHolidays->isHoliday($localDay);
	}

	private function isFixedWorkingDay(LegacySchedule $schedule, \DateTimeImmutable $localDay): bool
	{
		if ($schedule->getShiftByWeekDay((int)$localDay->format('N')) === null)
		{
			return false;
		}

		$calendarId = (int)$schedule->get('CALENDAR_ID');
		if ($calendarId <= 0)
		{
			return true;
		}

		$calendar = $this->calendarRepository->findByIdWithParentCalendarExclusions($calendarId);

		return !($calendar instanceof Calendar && $calendar->hasHoliday(\DateTime::createFromImmutable($localDay)));
	}

	/**
	 * Whether a shift of a shift schedule starts on the local day and is in the shift plan of the user.
	 */
	private function hasPlannedShift(
		int $userId,
		\DateTimeImmutable $localDay,
		LegacyScheduleCollection $schedules,
		?ShiftPlanProvider $shiftPlanProvider,
	): bool
	{
		$from = new \DateTime($localDay->format('Y-m-d'), $localDay->getTimezone());
		$to = (clone $from)->modify('+1 day');

		$shiftsWithDates = (new ShiftsManager($userId, $schedules, $shiftPlanProvider ?? $this->shiftPlanProvider))
			->buildShiftWithDates($from, $to, checkShiftPlan: true)
		;
		foreach ($shiftsWithDates as $shiftWithDate)
		{
			// The shifts of a fixed schedule come without the plan: that schedule decides by itself.
			if ($shiftWithDate->getSchedule()->isShifted())
			{
				return true;
			}
		}

		return false;
	}
}
