<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Timeman;

use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;
use Bitrix\Timeman\Helper\TimeHelper;
use Bitrix\Timeman\Model\Schedule\Assignment\User\ScheduleUserTable;
use Bitrix\Timeman\Model\Schedule\Calendar\Calendar;
use Bitrix\Timeman\Model\Schedule\Schedule;
use Bitrix\Timeman\Model\Schedule\Shift\Shift;
use Bitrix\Timeman\Provider\Schedule\ScheduleProvider;
use Bitrix\Timeman\Service\DependencyManager;

/**
 * @phpstan-type WorkSchedule array{state: string, name: ?string, from: ?int, to: ?int}
 */
class ExecutorScheduleService
{
	private const DAY_SECONDS = 86400;
	private const DATE_FORMAT = 'Y-m-d';

	/** @var array<string, WorkSchedule> */
	private array $days = [];

	/** @var array<int, Calendar|null> */
	private array $calendars = [];

	public function __construct(private readonly bool $useCachedSchedules = true)
	{
	}

	/**
	 * Planned hours in the employee's local time, in seconds from midnight.
	 *
	 * @return WorkSchedule
	 */
	public function forExecutor(int $executorId, Date $date): array
	{
		$key = $executorId . ':' . $date->format(self::DATE_FORMAT);
		if (!isset($this->days[$key]))
		{
			$this->prime([$executorId], $date);
		}

		return $this->days[$key] ?? $this->state('unavailable');
	}

	/** @param list<int> $executorIds */
	public function prime(array $executorIds, Date $date): void
	{
		$keySuffix = ':' . $date->format(self::DATE_FORMAT);
		$executorIds = array_values(array_filter(
			$executorIds,
			fn(int $id): bool => !isset($this->days[$id . $keySuffix]),
		));
		if ($executorIds === [] || !$this->isAvailable())
		{
			return;
		}

		foreach (array_chunk($executorIds, 300) as $batch)
		{
			[$schedules, $shifts] = $this->assignments($batch, $date);
			$this->primeCalendars($schedules, $date);
			$workingIds = [];
			foreach ($batch as $id)
			{
				$schedule = $this->readExecutorDay($schedules['U' . $id] ?? [], $shifts[$id] ?? [], $date);
				$this->days[$id . $keySuffix] = $schedule;
				if ($schedule['from'] !== null && $schedule['to'] !== null)
				{
					$workingIds[] = $id;
				}
			}
			$this->primeTimeZones($workingIds);
		}
	}

	/** @param list<int> $ids */
	private function primeTimeZones(array $ids): void
	{
		if (count($ids) < 2 || !\CTimeZone::Enabled())
		{
			return;
		}

		$helper = TimeHelper::getInstance();
		// Older versions of timeman resolve the zones individually.
		if (!method_exists($helper, 'resolveEffectiveTimeZoneIdFromPersisted'))
		{
			return;
		}

		$rows = UserTable::query()->setSelect(['ID', 'TIME_ZONE'])->whereIn('ID', $ids)->fetchAll();
		$zones = array_column($rows, 'TIME_ZONE', 'ID');
		foreach ($ids as $id)
		{
			$helper->resolveEffectiveTimeZoneIdFromPersisted($id, (string)($zones[$id] ?? ''));
		}
	}

	public function plannerTimeZone(int $dispatcherId, int $dispatcherOffset): \DateTimeZone
	{
		if ($this->isAvailable())
		{
			return TimeHelper::getInstance()->getUserDateTimeZone($dispatcherId);
		}

		$serverNow = new \DateTimeImmutable();

		return $dispatcherOffset === 0
			? $serverNow->getTimezone()
			: new \DateTimeZone(DateTime::secondsToOffset($serverNow->getOffset() + $dispatcherOffset, ':'))
		;
	}

	/** @return WorkSchedule the interval on the same clock as the dispatcher’s route plan */
	public function forPlanner(
		int $executorId,
		Date $date,
		int $dispatcherOffset,
		?int $dispatcherId = null,
		?\DateTimeZone $routeZone = null,
	): array
	{
		$schedule = $this->forExecutor($executorId, $date);
		if ($schedule['from'] === null || $schedule['to'] === null)
		{
			return $schedule;
		}

		$zone = TimeHelper::getInstance()->getUserDateTimeZone($executorId);
		$day = new \DateTimeImmutable($date->format(self::DATE_FORMAT), $zone);
		$from = $this->timestampAt($day, $schedule['from']);
		$to = $this->timestampAt($day, $schedule['to']);
		if ($routeZone !== null || ($dispatcherId !== null && $dispatcherId > 0))
		{
			$zone = $routeZone ?? TimeHelper::getInstance()->getUserDateTimeZone((int)$dispatcherId);
			$midnight = new \DateTimeImmutable($date->format(self::DATE_FORMAT), new \DateTimeZone('UTC'));
			$schedule['from'] = $this->wallSeconds($from, $zone, $midnight->getTimestamp());
			$schedule['to'] = $this->wallSeconds($to, $zone, $midnight->getTimestamp());
		}
		else
		{
			$offset = $dispatcherOffset - $date->getTimestamp();
			$schedule['from'] = $from + $offset;
			$schedule['to'] = $to + $offset;
		}

		return $schedule;
	}

	private function wallSeconds(int $timestamp, \DateTimeZone $zone, int $midnight): int
	{
		$instant = new \DateTimeImmutable('@' . $timestamp);

		return $timestamp + $zone->getOffset($instant) - $midnight;
	}

	private function timestampAt(\DateTimeImmutable $day, int $seconds): int
	{
		$days = intdiv($seconds, self::DAY_SECONDS);
		$seconds %= self::DAY_SECONDS;

		return $day->modify('+' . $days . ' days')
			->setTime(intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60)
			->getTimestamp()
		;
	}

	/** @return WorkSchedule */
	public function forCompany(Date $date): array
	{
		if (!$this->isAvailable())
		{
			return $this->state('unavailable');
		}

		$provider = DependencyManager::getInstance()->getScheduleProvider();
		$rows = $provider->findSchedulesForAllUsers();
		$ids = array_map('intval', array_column($rows, 'ID'));
		$schedule = $ids === [] ? null : $provider->getScheduleWithShifts($ids[0]);
		if (!$schedule instanceof Schedule)
		{
			return $this->state('not_assigned');
		}

		if (!$this->canShow($schedule))
		{
			return $this->state('unavailable');
		}

		$day = new \DateTime($date->format(self::DATE_FORMAT));

		return $this->describe($schedule, $day);
	}

	protected function isAvailable(): bool
	{
		return Loader::includeModule('timeman')
			// @phpstan-ignore function.alreadyNarrowedType (installed timeman may predate the date-aware API)
			&& method_exists(TimeHelper::class, 'getUserDateTimeZone');
	}

	/** @return WorkSchedule */
	public function forViewer(int $executorId, Date $date): array
	{
		if (!$this->isAvailable())
		{
			return $this->state('unavailable');
		}

		[$schedules, $shifts] = $this->assignments([$executorId], $date);

		return $this->readExecutorDay($schedules['U' . $executorId] ?? [], $shifts[$executorId] ?? [], $date, true);
	}

	/**
	 * @param list<int> $executorIds
	 * @return list<int>
	 */
	public function dayOffIdsForViewer(array $executorIds, Date $date): array
	{
		if ($executorIds === [] || !$this->isAvailable())
		{
			return [];
		}

		$dayOff = [];
		foreach (array_chunk($executorIds, 300) as $batch)
		{
			[$schedules, $shifts] = $this->assignments($batch, $date);
			$this->primeCalendars($schedules, $date);
			foreach ($batch as $id)
			{
				$day = $this->readExecutorDay($schedules['U' . $id] ?? [], $shifts[$id] ?? [], $date, true);
				if ($day['state'] === 'day_off')
				{
					$dayOff[] = $id;
				}
			}
		}

		return $dayOff;
	}

	public function canViewPlannedHours(): bool
	{
		if (!$this->isAvailable())
		{
			return false;
		}

		global $USER;
		$permissions = DependencyManager::getInstance()->getUserPermissionsManager($USER);

		return $permissions->canReadSchedules() && $permissions->canReadShiftPlan(0);
	}

	/**
	 * @param list<int> $ids
	 * @return array{array<string, array<int, Schedule>>, array<int, array<int, true>>}
	 */
	private function assignments(array $ids, Date $date): array
	{
		$dependency = DependencyManager::getInstance();
		$provider = $this->useCachedSchedules
			? $dependency->getScheduleProvider()
			: new ScheduleProvider($dependency->getDepartmentRepository())
		;
		$schedules = $this->readSchedules($provider, $ids);
		$withoutSchedule = array_values(array_filter($ids, static fn(int $id): bool => ($schedules['U' . $id] ?? []) === []));
		foreach ($provider->findUserAssignmentsByIds($withoutSchedule, null, $this->useCachedSchedules) as $assignment)
		{
			if ((int)$assignment->getStatus() !== ScheduleUserTable::INCLUDED)
			{
				continue;
			}

			$schedule = $provider->getScheduleWithShifts((int)$assignment->getScheduleId());
			if ($schedule instanceof Schedule)
			{
				$schedules['U' . $assignment->getUserId()][] = $schedule;
			}
		}
		$shiftedIds = [];
		foreach ($ids as $id)
		{
			foreach ($schedules['U' . $id] ?? [] as $schedule)
			{
				if ($schedule->isShifted())
				{
					$shiftedIds[] = $id;
					break;
				}
			}
		}
		$shifts = [];
		if ($shiftedIds !== [])
		{
			$rows = $dependency->getShiftPlanProvider()->getActivePlansQuery()
				->setSelect(['USER_ID', 'SHIFT_ID'])
				->whereIn('USER_ID', $shiftedIds)
				->where('DATE_ASSIGNED', $date)
				->fetchAll();
			foreach ($rows as $row)
			{
				$shifts[(int)$row['USER_ID']][(int)$row['SHIFT_ID']] = true;
			}
		}

		return [$schedules, $shifts];
	}

	/**
	 * @param list<int> $ids
	 * @return array<string, array<int, Schedule>>
	 */
	private function readSchedules(ScheduleProvider $provider, array $ids): array
	{
		// @phpstan-ignore function.alreadyNarrowedType (installed timeman may predate the batch API)
		if (method_exists($provider, 'findSchedulesByUserIds'))
		{
			return $provider->findSchedulesByUserIds($ids, $this->useCachedSchedules);
		}

		$schedules = $this->scheduleMap($provider->findSchedulesByEntityCodes(
			array_map(static fn(int $id): string => 'U' . $id, $ids),
			['useCache' => $this->useCachedSchedules],
		));
		// Legacy Timeman attaches the shared schedule to the root of the first entity in a batch.
		$withoutSchedule = array_values(array_filter($ids, static fn(int $id): bool => ($schedules['U' . $id] ?? []) === []));
		if (count($ids) > 1 && $withoutSchedule !== [] && $provider->findSchedulesForAllUsers() !== [])
		{
			foreach ($withoutSchedule as $id)
			{
				$schedules['U' . $id] = $provider->findSchedulesByUserId($id, ['useCache' => $this->useCachedSchedules]);
			}
		}

		return $schedules;
	}

	/** @return array<string, array<int, Schedule>> */
	private function scheduleMap(mixed $result): array
	{
		$schedules = [];
		if (!is_array($result))
		{
			return $schedules;
		}

		foreach ($result as $code => $assigned)
		{
			if (is_string($code) && is_array($assigned))
			{
				$schedules[$code] = array_values(array_filter(
					$assigned,
					static fn(mixed $schedule): bool => $schedule instanceof Schedule,
				));
			}
		}

		return $schedules;
	}

	/**
	 * @param array<int, Schedule> $schedules
	 * @return array<int, Schedule>
	 */
	private function preferredSchedules(array $schedules): array
	{
		$personal = array_filter($schedules, static fn(Schedule $schedule): bool => !$schedule->getIsForAllUsers());

		return $personal === [] ? $schedules : $personal;
	}

	/** @param array<int, Schedule> $schedules */
	private function flexibleSchedule(array $schedules): ?Schedule
	{
		foreach ($schedules as $schedule)
		{
			if ($schedule->isFlextime())
			{
				return $schedule;
			}
		}

		return null;
	}

	/**
	 * @param array<int, Schedule> $schedules
	 * @param array<int, true> $assignedShifts
	 * @return WorkSchedule
	 */
	private function readExecutorDay(array $schedules, array $assignedShifts, Date $date, bool $visibleOnly = false): array
	{
		$schedules = $this->preferredSchedules($schedules);
		$primary = array_values($schedules)[0] ?? null;
		if (!$primary instanceof Schedule)
		{
			return $this->state('not_assigned');
		}

		$flexible = $this->flexibleSchedule($schedules);
		if ($flexible !== null)
		{
			return $this->visible($this->state('flexible', $flexible), $flexible, $visibleOnly);
		}

		$day = new \DateTime($date->format(self::DATE_FORMAT));
		$shifts = [];
		foreach ($schedules as $schedule)
		{
			foreach ($this->shiftsOf($schedule, $assignedShifts, $day) as $shift)
			{
				$shifts[] = [$schedule, $shift];
			}
		}
		if (count($shifts) > 1)
		{
			foreach ($shifts as [$schedule])
			{
				if ($visibleOnly && !$this->canShow($schedule))
				{
					return $this->state('unavailable');
				}
			}

			return $this->visible($this->state('multiple_shifts', $primary), $primary, $visibleOnly);
		}

		if ($shifts !== [])
		{
			[$schedule, $shift] = $shifts[0];

			return $this->visible(
				$this->hours($schedule, (int)$shift->getWorkTimeStart(), (int)$shift->getWorkTimeEnd()),
				$schedule,
				$visibleOnly,
			);
		}

		return $this->visible($this->state($primary->isShifted() ? 'shift_missing' : 'day_off', $primary), $primary, $visibleOnly);
	}

	/**
	 * @param array<int, true> $assignedShifts
	 * @return list<Shift>
	 */
	private function shiftsOf(Schedule $schedule, array $assignedShifts, \DateTime $day): array
	{
		if ($schedule->isShifted())
		{
			return array_values(array_filter(
				$schedule->obtainActiveShifts(),
				static fn(Shift $shift): bool => isset($assignedShifts[$shift->getId()]),
			));
		}

		$shift = $schedule->isFixed() ? $schedule->getShiftByWeekDay((int)$day->format('N')) : null;

		return $shift !== null && !$this->isHoliday($schedule, $day) ? [$shift] : [];
	}

	/**
	 * @param WorkSchedule $state
	 * @return WorkSchedule
	 */
	private function visible(array $state, Schedule $schedule, bool $visibleOnly): array
	{
		return $visibleOnly && !$this->canShow($schedule) ? $this->state('unavailable') : $state;
	}

	private function canShow(Schedule $schedule): bool
	{
		global $USER;
		$permissions = DependencyManager::getInstance()->getUserPermissionsManager($USER);
		$id = (int)$schedule->getId();

		return $permissions->canReadSchedule($id) && (!$schedule->isShifted() || $permissions->canReadShiftPlan($id));
	}

	/** @return WorkSchedule */
	private function describe(Schedule $schedule, \DateTime $day): array
	{
		if ($schedule->isFlextime())
		{
			return $this->state('flexible', $schedule);
		}
		if ($schedule->isShifted())
		{
			return $this->state('shifted', $schedule);
		}

		$shift = $schedule->getShiftByWeekDay((int)$day->format('N'));
		if ($shift === null || $this->isHoliday($schedule, $day))
		{
			return $this->state('day_off', $schedule);
		}

		return $this->hours($schedule, (int)$shift->getWorkTimeStart(), (int)$shift->getWorkTimeEnd());
	}

	/** @param array<string, array<int, Schedule>> $schedulesByExecutor */
	private function primeCalendars(array $schedulesByExecutor, Date $date): void
	{
		$weekDay = (int)$date->format('N');
		$ids = [];
		foreach ($schedulesByExecutor as $schedules)
		{
			$schedules = $this->preferredSchedules($schedules);
			if ($this->flexibleSchedule($schedules) !== null)
			{
				continue;
			}

			foreach ($schedules as $schedule)
			{
				$id = (int)$schedule->getCalendarId();
				if (
					$id > 0
					&& !isset($ids[$id])
					&& !array_key_exists($id, $this->calendars)
					&& $schedule->isFixed()
					&& $schedule->getShiftByWeekDay($weekDay) !== null
				)
				{
					$ids[$id] = true;
				}
			}
		}

		if ($ids === [])
		{
			return;
		}

		$calendars = DependencyManager::getInstance()->getCalendarRepository()->findAllBy(
			['ID', 'EXCLUSIONS', 'PARENT_CALENDAR.ID', 'PARENT_CALENDAR.EXCLUSIONS'],
			Query::filter()->whereIn('ID', array_keys($ids)),
		);
		foreach ($calendars->getAll() as $calendar)
		{
			$this->calendars[(int)$calendar->getId()] = $calendar;
		}
		$this->calendars += array_fill_keys(array_keys($ids), null);
	}

	private function isHoliday(Schedule $schedule, \DateTime $day): bool
	{
		$calendarId = (int)$schedule->getCalendarId();
		if ($calendarId <= 0)
		{
			return false;
		}

		if (!array_key_exists($calendarId, $this->calendars))
		{
			$this->calendars[$calendarId] = DependencyManager::getInstance()->getCalendarRepository()
				->findByIdWithParentCalendarExclusions($calendarId);
		}
		$calendar = $this->calendars[$calendarId];

		return $calendar !== null && $calendar->hasHoliday($day);
	}

	/** @return WorkSchedule */
	private function hours(Schedule $schedule, int $start, int $end): array
	{
		return [
			'state' => 'working',
			'name' => (string)$schedule->getName(),
			'from' => $start,
			'to' => $end > $start ? $end : $end + self::DAY_SECONDS,
		];
	}

	/** @return WorkSchedule */
	private function state(string $state, ?Schedule $schedule = null): array
	{
		return [
			'state' => $state,
			'name' => $schedule === null ? null : (string)$schedule->getName(),
			'from' => null,
			'to' => null,
		];
	}
}
