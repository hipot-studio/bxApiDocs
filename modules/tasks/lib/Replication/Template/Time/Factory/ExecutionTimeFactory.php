<?php

namespace Bitrix\Tasks\Replication\Template\Time\Factory;

use Bitrix\Tasks\Replication\Template\AbstractParameter;
use Bitrix\Tasks\Replication\Template\Option\Options;
use Bitrix\Tasks\Replication\Template\Time\Enum\Day;
use Bitrix\Tasks\Replication\Template\Time\Enum\DayType;
use Bitrix\Tasks\Replication\Template\Time\Enum\Ordinal;
use Bitrix\Tasks\Replication\Template\Time\Enum\Period;
use Bitrix\Tasks\Replication\Template\Time\Service\DeadlineCreationTime;
use Bitrix\Tasks\Replication\Template\Time\Service\OccurrenceSearchResult;
use Bitrix\Tasks\UI;
use Bitrix\Tasks\Util\Calendar;
use Bitrix\Tasks\Util\Type\DateTime;

final class ExecutionTimeFactory
{
	private const MONTHS_IN_YEAR = 12;
	private const DAYS_IN_MONTH = 31;
	private const DAYS_IN_FEBRUARY = 28;
	private const DAYS_IN_LEAP_YEAR_FEBRUARY = 29;
	private const SECONDS_IN_DAY = 86400;
	private const DAYS_IN_WEEK = 7;

	private int $baseExecutionTimeTS;
	private int $creatorPreferredTimeTS;
	private array $parsedReplicateParameter;
	private bool $shiftDatePeriodsToWorkday = false;

	private function __construct()
	{
	}

	private function setBaseExecutionTimeTS(int $baseExecutionTimeTS): self
	{
		$this->baseExecutionTimeTS = $baseExecutionTimeTS;
		return $this;
	}

	private function setCreatorPreferredTimeTS(int $creatorPreferredTimeTS): self
	{
		$this->creatorPreferredTimeTS = $creatorPreferredTimeTS;
		return $this;
	}

	private function setReplicateParameter(AbstractParameter $replicateParameter): self
	{
		$this->parsedReplicateParameter = Options::normalize($replicateParameter->getData());
		return $this;
	}

	private function setShiftDatePeriodsToWorkday(bool $shiftDatePeriodsToWorkday): self
	{
		$this->shiftDatePeriodsToWorkday = $shiftDatePeriodsToWorkday;
		return $this;
	}


	/**
	 * @param bool $shiftDatePeriodsToWorkday extend the WORKDAY_ONLY "skip weekends" shift of the
	 *        creation date from the daily period to the monthly/yearly BY-DATE periods (weekly and
	 *        any by-weekday pattern keep the chosen day). Enabled only by callers that resolved a
	 *        non-null REPLICATE_TYPE (unified working-days semantics); off ≡ legacy master behaviour.
	 */
	public static function getNextExecutionTime(
		int $baseExecutionTimeTS,
		int $creatorPreferredTimeTS,
		AbstractParameter $parameter,
		bool $shiftDatePeriodsToWorkday = false
	): int
	{
		$factory =
			(new self())
				->setBaseExecutionTimeTS($baseExecutionTimeTS)
				->setCreatorPreferredTimeTS($creatorPreferredTimeTS)
				->setReplicateParameter($parameter)
				->setShiftDatePeriodsToWorkday($shiftDatePeriodsToWorkday);

		$nextExecutionTimeTS = 0;

		$replicationType = $factory->getReplicationType();
		switch ($replicationType)
		{
			case Period::DAILY:
				$nextExecutionTimeTS = $factory->getTemplateDailyExecutionDate();
				break;

			case Period::WEEKLY:
				$nextExecutionTimeTS = $factory->getTemplateWeeklyExecutionDate();
				break;

			case Period::MONTHLY:
				$nextExecutionTimeTS = $factory->getTemplateMonthlyExecutionDate();
				break;

			case Period::YEARLY:
				$nextExecutionTimeTS = $factory->getTemplateYearlyExecutionDate();
				break;
		}

		return $nextExecutionTimeTS;
	}

	/**
	 * @param null|callable('step'|'jump'|'century', int): void $transitionObserver
	 */
	public static function getNextExecutionTimeAtOrAfter(
		int $baseExecutionTimeTS,
		int $boundaryTS,
		int $creatorPreferredTimeTS,
		AbstractParameter $parameter,
		bool $shiftDatePeriodsToWorkday = false,
		?callable $transitionObserver = null,
	): OccurrenceSearchResult
	{
		$nextExecutionTimeTS = self::getNextExecutionTime(
			$baseExecutionTimeTS,
			$creatorPreferredTimeTS,
			$parameter,
			$shiftDatePeriodsToWorkday,
		);
		self::notifyTransition($transitionObserver, 'step', 1);
		if ($nextExecutionTimeTS <= 0 || $nextExecutionTimeTS >= $boundaryTS)
		{
			return new OccurrenceSearchResult(
				new DeadlineCreationTime($nextExecutionTimeTS, $nextExecutionTimeTS),
				0,
			);
		}

		$factory =
			(new self())
				->setReplicateParameter($parameter)
			;

		return $factory->getCyclicExecutionTimeAtOrAfter(
			$nextExecutionTimeTS,
			$boundaryTS,
			$creatorPreferredTimeTS,
			$parameter,
			$shiftDatePeriodsToWorkday,
			$transitionObserver,
		);
	}

	private function getCyclicExecutionTimeAtOrAfter(
		int $nextExecutionTimeTS,
		int $boundaryTS,
		int $creatorPreferredTimeTS,
		AbstractParameter $parameter,
		bool $shiftDatePeriodsToWorkday,
		?callable $transitionObserver,
	): OccurrenceSearchResult
	{
		$calendarSettings = Calendar::getSettings();
		$hasHolidays = !empty($calendarSettings['HOLIDAYS']);
		$isDailyWorkday =
			$this->getReplicationType() === Period::DAILY
			&& $this->parsedReplicateParameter['WORKDAY_ONLY'] === 'Y'
		;
		$isDateDependent =
			$this->getReplicationType() === Period::MONTHLY
			|| $this->getReplicationType() === Period::YEARLY
			|| ($isDailyWorkday && $hasHolidays)
		;
		$seen = [];
		$skipped = 0;

		while ($nextExecutionTimeTS < $boundaryTS)
		{
			$state = $isDateDependent
				? ((int)date('Y', $nextExecutionTimeTS) % 4)
					. '-'
					. date('m-d-N-L-H:i:s', $nextExecutionTimeTS)
				: date('N-H:i:s', $nextExecutionTimeTS)
			;
			if (isset($seen[$state]))
			{
				$cycleDays =
					$this->getDayNumber($nextExecutionTimeTS)
					- $this->getDayNumber($seen[$state]['timestamp'])
				;
				$cycleOccurrences = $skipped - $seen[$state]['skipped'];
				if ($cycleDays > 0 && $cycleOccurrences > 0)
				{
					$cycles = $this->getSafeCycleCount(
						$nextExecutionTimeTS,
						$boundaryTS,
						$cycleDays,
					);
					if ($cycles > 0)
					{
						$nextExecutionTimeTS = $this->shiftLocalDays(
							$nextExecutionTimeTS,
							$cycles * $cycleDays,
						);
						$skipped += $cycles * $cycleOccurrences;
						self::notifyTransition($transitionObserver, 'jump', $cycles * $cycleOccurrences);
						$seen = [];

						continue;
					}
				}
			}
			else
			{
				$seen[$state] = [
					'timestamp' => $nextExecutionTimeTS,
					'skipped' => $skipped,
				];
			}

			$baseExecutionTimeTS = $nextExecutionTimeTS + 1;
			$gregorianExceptionDay = $this->getNextGregorianExceptionDayNumber($nextExecutionTimeTS);
			$skipped++;
			$nextExecutionTimeTS = self::getNextExecutionTime(
				$baseExecutionTimeTS,
				$creatorPreferredTimeTS,
				$parameter,
				$shiftDatePeriodsToWorkday,
			);
			self::notifyTransition($transitionObserver, 'step', 1);
			if ($nextExecutionTimeTS <= $baseExecutionTimeTS)
			{
				return new OccurrenceSearchResult(new DeadlineCreationTime(0, 0), $skipped);
			}
			if ($this->getDayNumber($nextExecutionTimeTS) >= $gregorianExceptionDay)
			{
				$seen = [];
				self::notifyTransition($transitionObserver, 'century', 0);
			}
		}

		return new OccurrenceSearchResult(
			new DeadlineCreationTime($nextExecutionTimeTS, $nextExecutionTimeTS),
			$skipped,
		);
	}

	private static function notifyTransition(?callable $observer, string $type, int $occurrences): void
	{
		if ($observer !== null)
		{
			$observer($type, $occurrences);
		}
	}

	private function getSafeCycleCount(int $timestamp, int $boundaryTS, int $cycleDays): int
	{
		$currentDay = $this->getDayNumber($timestamp);
		$boundaryDay = $this->getDayNumber($boundaryTS);
		$cycles = intdiv(max(0, $boundaryDay - $currentDay), $cycleDays);
		$exceptionDay = $this->getNextGregorianExceptionDayNumber($timestamp);
		if ($exceptionDay <= $boundaryDay)
		{
			// The short calendar cycle is valid only until the next omitted century leap day.
			$cycles = min(
				$cycles,
				intdiv(max(0, $exceptionDay - 1 - $currentDay), $cycleDays),
			);
		}

		return $cycles;
	}

	private function getDayNumber(int $timestamp): int
	{
		return intdiv(
			(int)gmmktime(
				0,
				0,
				0,
				(int)date('n', $timestamp),
				(int)date('j', $timestamp),
				(int)date('Y', $timestamp),
			),
			self::SECONDS_IN_DAY,
		);
	}

	private function getNextGregorianExceptionDayNumber(int $timestamp): int
	{
		$year = (int)date('Y', $timestamp);
		$candidate = intdiv($year + 99, 100) * 100;

		while (true)
		{
			if ($candidate % 400 !== 0)
			{
				$exceptionDay = intdiv((int)gmmktime(0, 0, 0, 3, 1, $candidate), self::SECONDS_IN_DAY);
				if ($exceptionDay > $this->getDayNumber($timestamp))
				{
					return $exceptionDay;
				}
			}

			$candidate += 100;
		}
	}

	private function shiftLocalDays(int $timestamp, int $days): int
	{
		$shiftedDay = ($this->getDayNumber($timestamp) + $days) * self::SECONDS_IN_DAY;

		return (int)mktime(
			(int)date('G', $timestamp),
			(int)date('i', $timestamp),
			(int)date('s', $timestamp),
			(int)gmdate('n', $shiftedDay),
			(int)gmdate('j', $shiftedDay),
			(int)gmdate('Y', $shiftedDay),
		);
	}

	private function getTemplateDailyExecutionDate(): int
	{
		$everyDay = (int)$this->parsedReplicateParameter['EVERY_DAY'];
		$monthInterval = (int)($this->parsedReplicateParameter['DAILY_MONTH_INTERVAL'] ?? 0);

		$numberOfDays = $everyDay + $monthInterval * (self::DAYS_IN_MONTH - 1); // -1 to keep old logic

		$date = $this->stripTime($this->baseExecutionTimeTS) + $this->creatorPreferredTimeTS;

		if ($date <= $this->baseExecutionTimeTS)
		{
			$date += self::SECONDS_IN_DAY * $numberOfDays;
		}

		if ($this->parsedReplicateParameter['WORKDAY_ONLY'] === 'Y')
		{
			$date = $this->shiftToClosestWorkday($date);
		}

		return $date;
	}

	/**
	 * Move a creation date landing on a non-working day/time forward to the closest working time,
	 * then re-apply the preferred HH:MM. Mirrors the legacy daily behaviour so the extended
	 * monthly/yearly shift lands identically.
	 */
	private function shiftToClosestWorkday(int $date): int
	{
		// get server datetime as string and create an utc-datetime object with this string, as Calendar works only with utc datetime object
		$dateInst = DateTime::createFromUserTimeGmt(UI::formatDateTime($date));
		$calendar = new Calendar();

		if (!$calendar->isWorkTime($dateInst))
		{
			$cwt = $calendar->getClosestWorkTime($dateInst); // get the closest time in UTC
			$cwt = $cwt->convertToLocalTime(); // change timezone to server timezone

			$date = $cwt->getTimestamp(); // set server timestamp
			$date = $this->stripTime($date) + $this->creatorPreferredTimeTS;
		}

		return $date;
	}

	/**
	 * Apply {@see shiftToClosestWorkday()} to a BY-DATE monthly/yearly creation date, but only when
	 * the caller opted into the unified working-days semantics (non-null REPLICATE_TYPE) and the
	 * template asks to skip non-working days.
	 */
	private function maybeShiftDatePeriodToWorkday(int $date): int
	{
		if ($this->shiftDatePeriodsToWorkday && ($this->parsedReplicateParameter['WORKDAY_ONLY'] ?? 'N') === 'Y')
		{
			return $this->shiftToClosestWorkday($date);
		}

		return $date;
	}

	private function getTemplateWeeklyExecutionDate(): int
	{
		$weekNumber = (int)$this->parsedReplicateParameter['EVERY_WEEK'];
		$currentDayNumber = (int)date('N', $this->baseExecutionTimeTS); // day 1 - 7
		$weekDaysNumbers =
			is_array($this->parsedReplicateParameter['WEEK_DAYS']) && count(array_filter($this->parsedReplicateParameter['WEEK_DAYS']))
			? $this->parsedReplicateParameter['WEEK_DAYS'] : [1]; // days 1 - 7

		$weekDaysNumbers = array_map('intval', $weekDaysNumbers);
		sort($weekDaysNumbers, SORT_NUMERIC);
		$preferredDateTime = $this->stripTime($this->baseExecutionTimeTS) + $this->creatorPreferredTimeTS;
		$date = $preferredDateTime;

		// check if we need to create task today
		if ($date > $this->baseExecutionTimeTS && in_array($currentDayNumber, $weekDaysNumbers, true))
		{
			return $date;
		}

		// check if we have "chosen day" ahead, till the end of the week
		$nextDay = false;
		for ($i = $currentDayNumber + 1; $i <= self::DAYS_IN_WEEK; $i++)
		{
			if (in_array($i, $weekDaysNumbers, true))
			{
				$nextDay = $i;
				break;
			}
		}

		if ($nextDay)
		{
			// next available day found, so just move there
			$date =
				$preferredDateTime
				+ ($nextDay - $currentDayNumber) * self::SECONDS_IN_DAY
			;
		}
		else
		{
			// we are at the end of the week, and there are no chosen days to pick,
			// so we skip $weekNumber weeks and add the first available day
			reset($weekDaysNumbers);
			$firstDay = current($weekDaysNumbers);
			$restOfWeek = self::DAYS_IN_WEEK - $currentDayNumber;

			$date =
				$preferredDateTime
				+ ($weekNumber > 1 ? ($weekNumber - 1) : 0)
				* self::DAYS_IN_WEEK
				* self::SECONDS_IN_DAY
				+ ($restOfWeek + $firstDay) * self::SECONDS_IN_DAY
			;
		}

		return $date;
	}

	private function getTemplateMonthlyExecutionDate(): int
	{
		$subType = (int)$this->parsedReplicateParameter['MONTHLY_TYPE'] === 2 ? DayType::WEEK : DayType::MONTH;
		if ($subType === DayType::WEEK)
		{
			$ordinal = $this->getOrdinal('MONTHLY_WEEK_DAY_NUM');
			$weekDay = $this->getWeekDay('MONTHLY_WEEK_DAY');
			$num = $this->getMonthlyMonthNum('MONTHLY_MONTH_NUM_2');

			$date = strtotime(
				"{$ordinal} {$weekDay} of " . date('Y-m-01', $this->baseExecutionTimeTS)
			) + $this->creatorPreferredTimeTS;

			if ($date <= $this->baseExecutionTimeTS)
			{
				$date = $this->addMonthsToDate(new \DateTime(date('Y-m-d H:i:s', $date)), $num)->getTimestamp();
				$date = strtotime("{$ordinal} {$weekDay} of " . date("Y-m-d", $date)) + $this->creatorPreferredTimeTS;
			}
		}
		else
		{
			$day = $this->getDayNum('MONTHLY_DAY_NUM');
			$num = $this->getMonthlyMonthNum('MONTHLY_MONTH_NUM_1');

			$date = $this->stripTime(
				strtotime(date('Y-m-' . sprintf('%02d', $day), $this->baseExecutionTimeTS))
			) + $this->creatorPreferredTimeTS;

			if ($date <= $this->baseExecutionTimeTS)
			{
				$date = $this->addMonthsToDate(new \DateTime(date('Y-m-d H:i:s', $date)), $num)->getTimestamp();
				$date = strtotime(date('Y-m-' . sprintf('%02d', $day), $date)) + $this->creatorPreferredTimeTS;
			}

			$date = $this->maybeShiftDatePeriodToWorkday($date);
		}

		return $date;
	}

	private function getTemplateYearlyExecutionDate(): int
	{
		$subType = (int)$this->parsedReplicateParameter['YEARLY_TYPE'] === 2 ? DayType::WEEK : DayType::MONTH;
		if ($subType === DayType::WEEK)
		{
			$ordinal = $this->getOrdinal('YEARLY_WEEK_DAY_NUM');
			$weekDay = $this->getWeekDay('YEARLY_WEEK_DAY');
			$month = $this->getMonthNum('YEARLY_MONTH_2');

			$date = strtotime(
					"{$ordinal} {$weekDay} of "
					. date('Y', $this->baseExecutionTimeTS)
					. '-'
					. sprintf('%02d', $month)
					. '-01'
				) + $this->creatorPreferredTimeTS;

			if ($date <= $this->baseExecutionTimeTS)
			{
				$date = strtotime(
						"{$ordinal} {$weekDay} of "
						. (date('Y', $this->baseExecutionTimeTS) + 1)
						. '-'
						. sprintf('%02d', $month)
						. '-01'
					) + $this->creatorPreferredTimeTS;
			}
		}
		else
		{
			$day = $this->getDayNum('YEARLY_DAY_NUM');
			$month = $this->getMonthNum('YEARLY_MONTH_1');

			$date = strtotime(
					date('Y', $this->baseExecutionTimeTS)
					. '-'
					. sprintf('%02d', $month)
					. '-'
					. sprintf('%02d', $day)
				) + $this->creatorPreferredTimeTS;

			if ($date <= $this->baseExecutionTimeTS)
			{
				$date = strtotime(
						(date('Y', $this->baseExecutionTimeTS) + 1)
						. '-'
						. sprintf('%02d', $month)
						. '-'
						. sprintf('%02d', $day)
					) + $this->creatorPreferredTimeTS;
			}

			$date = $this->maybeShiftDatePeriodToWorkday($date);
		}

		return $date;
	}


	private function stripTime(int $timestamp): int
	{
		$month = (int)date('n', $timestamp);
		$day = (int)date('j', $timestamp);
		$year = (int)date('Y', $timestamp);

		return (int)mktime(0, 0, 0, $month, $day, $year);
	}

	private function addMonthsToDate(\DateTime $dateToAddMonths, int $monthsToAdd): \DateTime
	{
		$years = floor(abs($monthsToAdd / self::MONTHS_IN_YEAR));
		$leap = ($dateToAddMonths->format('d') >= self::DAYS_IN_LEAP_YEAR_FEBRUARY);
		$months = self::MONTHS_IN_YEAR * ($monthsToAdd >= 0 ? 1 : -1);

		for ($year = 1; $year < $years; $year++)
		{
			$dateToAddMonths = $this->addMonthsToDate($dateToAddMonths, $months);
		}
		$monthsToAdd -= ($year - 1) * $months;

		$resultDate = clone $dateToAddMonths;
		if ($monthsToAdd !== 0)
		{
			$dateToAddMonths->modify("{$monthsToAdd} months");

			$dateToAddMonthsFormattedMonth = (int)$dateToAddMonths->format('m');
			$resultDateFormattedMonth = (int)$resultDate->format('m');
			if (
				$dateToAddMonthsFormattedMonth % self::MONTHS_IN_YEAR
				!== (self::MONTHS_IN_YEAR + $monthsToAdd + $resultDateFormattedMonth) % self::MONTHS_IN_YEAR
			)
			{
				$day = $dateToAddMonths->format('d');
				$resultDate->modify("-{$day} days");
			}
			$resultDate->modify("{$monthsToAdd} months");
		}

		$resultDateFormattedYear = (int)$resultDate->format('Y');
		$resultDateFormattedDay =  (int)$resultDate->format('d');
		if (
			$leap
			&& ($resultDateFormattedYear % 4) === 0
			&& ($resultDateFormattedYear % 100) !== 0
			&& $resultDateFormattedDay === self::DAYS_IN_FEBRUARY
		)
		{
			$resultDate->modify('+1 day');
		}

		return $resultDate;
	}

	public function getReplicationType(): string
	{
		return in_array($this->parsedReplicateParameter['PERIOD'], Period::getAll(), true)
			? $this->parsedReplicateParameter['PERIOD']
			: Period::DAILY;
	}

	private function getOrdinal(string $key): string
	{
		return array_key_exists($this->parsedReplicateParameter[$key], Ordinal::getAll())
			? Ordinal::get($this->parsedReplicateParameter[$key])
			: Ordinal::FIRST;
	}

	private function getWeekDay(string $key): string
	{
		return array_key_exists($this->parsedReplicateParameter[$key], Day::getAll())
			? Day::get($this->parsedReplicateParameter[$key])
			: Day::MONDAY;
	}

	private function getDayNum(string $key): int
	{
		$dayNum = (int)$this->parsedReplicateParameter[$key];
		return $dayNum >= 1 && $dayNum <= self::DAYS_IN_MONTH
			? $dayNum
			: 1;
	}

	private function getMonthNum(string $key): int
	{
		$monthNum = (int)$this->parsedReplicateParameter[$key];
		return $monthNum >= 0 && $monthNum < self::MONTHS_IN_YEAR
			? $monthNum + 1
			: 1;
	}

	private function getMonthlyMonthNum(string $key): int
	{
		$monthlyMonthNum = (int)$this->parsedReplicateParameter[$key];
		return $monthlyMonthNum > 0 ? $monthlyMonthNum : 1;
	}
}
