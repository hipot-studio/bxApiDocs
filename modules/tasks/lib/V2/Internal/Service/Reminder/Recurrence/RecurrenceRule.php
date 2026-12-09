<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\Internals\Task\Reminder\SeriesTable;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceEndType;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceFrequency;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceMonthlyType;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrencePauseReason;
use Bitrix\Tasks\V2\Internal\Exception\Task\RecurrenceValidationException;
use DateTimeZone;
use Exception;

final class RecurrenceRule
{
	public const MONTHLY_WEEK_LAST = 4;
	public const MIN_LOCAL_DATE = '1000-01-01';
	public const MAX_LOCAL_DATE = '9999-12-31';
	public const MAX_SAFE_INTEGER = 9_007_199_254_740_991;

	private const WEEK_DAY_NAMES = [
		1 => 'mon',
		2 => 'tue',
		3 => 'wed',
		4 => 'thu',
		5 => 'fri',
		6 => 'sat',
		7 => 'sun',
	];
	private const MAX_LOCAL_TIME_SECONDS = 86399;
	/*
	 * Relative monthly mode: MONTH_DAY is null, bit 7 marks the mode,
	 * bits 8-10 store ordinal, low 7 bits store weekday.
	 */
	private const WEEK_DAY_MASK = 0b1111111;
	private const MONTHLY_RELATIVE_FLAG = 1 << 7;
	private const MONTHLY_WEEK_SHIFT = 8;
	private const MONTHLY_WEEK_MASK = 0b111 << self::MONTHLY_WEEK_SHIFT;

	public readonly string $startDate;
	public readonly int $localTimeSeconds;
	public readonly string $timeZoneId;
	public readonly RecurrenceFrequency $frequency;
	public readonly int $interval;
	public readonly array $weekDays;
	public readonly ?int $monthDay;
	public readonly RecurrenceEndType $endType;
	public readonly ?string $endDate;
	public readonly ?int $endCount;
	public readonly int $consumedCount;
	public readonly RecurrenceMonthlyType $monthlyType;
	public readonly ?int $monthlyWeekDayNum;
	public readonly ?int $monthlyWeekDay;

	public function __construct(
		string $startDate,
		int $localTimeSeconds,
		string $timeZoneId,
		RecurrenceFrequency $frequency,
		int $interval,
		array $weekDays,
		?int $monthDay,
		RecurrenceEndType $endType,
		?string $endDate,
		?int $endCount,
		int $consumedCount = 0,
		RecurrenceMonthlyType $monthlyType = RecurrenceMonthlyType::Absolute,
		?int $monthlyWeekDayNum = null,
		?int $monthlyWeekDay = null,
	)
	{
		$this->startDate = $startDate;
		$this->localTimeSeconds = $localTimeSeconds;
		$this->timeZoneId = $timeZoneId;
		$this->frequency = $frequency;
		$this->interval = $interval;
		$this->weekDays = $weekDays;
		$this->monthDay = $monthDay;
		$this->endType = $endType;
		$this->endDate = $endType === RecurrenceEndType::Date ? $endDate : null;
		$this->endCount = $endType === RecurrenceEndType::Count ? $endCount : null;
		$this->consumedCount = $consumedCount;
		$this->monthlyType = $monthlyType;
		$this->monthlyWeekDayNum = $monthlyWeekDayNum;
		$this->monthlyWeekDay = $monthlyWeekDay;

		if ($this->interval < 1 || $this->interval > self::MAX_SAFE_INTEGER)
		{
			throw RecurrenceValidationException::forRule('Invalid recurrence interval', 'interval');
		}
		if ($this->localTimeSeconds < 0 || $this->localTimeSeconds > self::MAX_LOCAL_TIME_SECONDS)
		{
			throw RecurrenceValidationException::forRule('Invalid recurrence local time', 'time');
		}
		if (!$this->isDate($this->startDate))
		{
			throw RecurrenceValidationException::forRule('Invalid recurrence start date', 'startDate');
		}

		try
		{
			new DateTimeZone($this->timeZoneId);
		}
		catch (Exception $exception)
		{
			throw RecurrenceValidationException::forRule(
				'Invalid recurrence time zone',
				'timeZoneId',
				$exception,
			);
		}

		$normalizedWeekDays = array_values(array_unique(array_map('intval', $this->weekDays)));
		$hasInvalidWeekDays = count($normalizedWeekDays) !== count($this->weekDays)
			|| count(array_filter($normalizedWeekDays, static fn (int $day): bool => $day < 1 || $day > 7)) > 0;
		if (
			$hasInvalidWeekDays
			|| ($this->frequency === RecurrenceFrequency::Weekly && empty($normalizedWeekDays))
		)
		{
			throw RecurrenceValidationException::forRule('Invalid recurrence week days', 'weekDays');
		}

		$this->validateMonthly();

		if ($this->endType === RecurrenceEndType::Date && ($this->endDate === null || !$this->isDate($this->endDate)))
		{
			throw RecurrenceValidationException::forEnd('Invalid recurrence end date', 'end.date');
		}
		if (
			$this->endType === RecurrenceEndType::Count
			&& (
				$this->endCount === null
				|| $this->endCount < 1
				|| $this->endCount > self::MAX_SAFE_INTEGER
			)
		)
		{
			throw RecurrenceValidationException::forEnd('Invalid recurrence end count', 'end.count');
		}
	}

	public static function fromSeries(array $series): self
	{
		$monthlyRelative = self::monthlyRelativeFromSeries($series);
		$endType = self::mapEndTypeFromStorage((string)($series['END_TYPE'] ?? ''));

		return new self(
			startDate: self::formatDate($series['START_LOCAL_DATE'] ?? null),
			localTimeSeconds: (int)($series['LOCAL_TIME_SECONDS'] ?? 0),
			timeZoneId: (string)($series['TIME_ZONE_ID'] ?? 'UTC'),
			frequency: self::mapFrequencyFromStorage((string)($series['FREQUENCY'] ?? '')),
			interval: max(1, (int)($series['INTERVAL_VALUE'] ?? 1)),
			weekDays: $monthlyRelative === null
				? self::weekDaysFromMask((int)($series['WEEK_DAYS_MASK'] ?? 0))
				: [],
			monthDay: $monthlyRelative === null && isset($series['MONTH_DAY'])
				? (int)$series['MONTH_DAY']
				: null,
			endType: $endType,
			endDate: $endType === RecurrenceEndType::Date && isset($series['END_LOCAL_DATE'])
				? self::formatDate($series['END_LOCAL_DATE'])
				: null,
			endCount: $endType === RecurrenceEndType::Count && isset($series['END_COUNT'])
				? (int)$series['END_COUNT']
				: null,
			consumedCount: max(0, (int)($series['CONSUMED_COUNT'] ?? 0)),
			monthlyType: $monthlyRelative === null
				? RecurrenceMonthlyType::Absolute
				: RecurrenceMonthlyType::Relative,
			monthlyWeekDayNum: $monthlyRelative['monthlyWeekDayNum'] ?? null,
			monthlyWeekDay: $monthlyRelative['monthlyWeekDay'] ?? null,
		);
	}

	public static function fromArray(
		array $recurrence,
		string $defaultStartDate,
		string $defaultTimeZoneId,
		int $consumedCount = 0,
	): self
	{
		$time = (string)($recurrence['time'] ?? '');
		if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time) !== 1)
		{
			throw RecurrenceValidationException::forRule('Invalid recurrence time', 'time');
		}

		[$hours, $minutes] = array_map('intval', explode(':', $time));
		$weekDayNumbers = array_flip(self::WEEK_DAY_NAMES);
		$weekDays = array_map(
			static fn (mixed $day): int => is_numeric($day)
				? (int)$day
				: (int)($weekDayNumbers[(string)$day] ?? 0),
			(array)($recurrence['weekDays'] ?? []),
		);
		$end = (array)($recurrence['end'] ?? []);

		$frequency = RecurrenceFrequency::tryFrom((string)($recurrence['frequency'] ?? ''));
		if ($frequency === null)
		{
			throw RecurrenceValidationException::forRule('Unsupported recurrence frequency', 'frequency');
		}

		$endType = RecurrenceEndType::tryFrom((string)($end['type'] ?? ''));
		if ($endType === null)
		{
			throw RecurrenceValidationException::forEnd('Unsupported recurrence end', 'end.type');
		}

		$monthlyType = RecurrenceMonthlyType::tryFrom(
			(int)($recurrence['monthlyType'] ?? RecurrenceMonthlyType::Absolute->value),
		);
		if ($monthlyType === null)
		{
			throw RecurrenceValidationException::forRule('Invalid recurrence monthly type', 'monthlyType');
		}

		$rule = new self(
			startDate: (string)($recurrence['startDate'] ?? $defaultStartDate),
			localTimeSeconds: $hours * 3600 + $minutes * 60,
			timeZoneId: (string)($recurrence['timeZoneId'] ?? $defaultTimeZoneId),
			frequency: $frequency,
			interval: (int)($recurrence['interval'] ?? 1),
			weekDays: $weekDays,
			monthDay: isset($recurrence['monthDay']) ? (int)$recurrence['monthDay'] : null,
			endType: $endType,
			endDate: $endType === RecurrenceEndType::Date && isset($end['date']) ? (string)$end['date'] : null,
			endCount: $endType === RecurrenceEndType::Count && isset($end['count']) ? (int)$end['count'] : null,
			consumedCount: $consumedCount,
			monthlyType: $monthlyType,
			monthlyWeekDayNum: isset($recurrence['monthlyWeekDayNum'])
				? (int)$recurrence['monthlyWeekDayNum']
				: null,
			monthlyWeekDay: isset($recurrence['monthlyWeekDay'])
				? (int)$recurrence['monthlyWeekDay']
				: null,
		);

		if (
			$rule->endType === RecurrenceEndType::Date
			&& $rule->endDate !== null
			&& $rule->endDate < $rule->startDate
		)
		{
			throw RecurrenceValidationException::forEnd(
				'Recurrence end date cannot be earlier than start date',
				'end.date',
			);
		}

		return $rule;
	}

	public function toSeries(
		int $reminderId,
		?int $nextBaseSlotAt,
		?int $nextExecutionAt,
		?RecurrencePauseReason $pauseReason = null,
		int $version = 0,
	): array
	{
		return [
			'REMINDER_ID' => $reminderId,
			'TIME_ZONE_ID' => $this->timeZoneId,
			'START_LOCAL_DATE' => new Date($this->startDate, 'Y-m-d'),
			'FREQUENCY' => match ($this->frequency)
			{
				RecurrenceFrequency::Weekly => SeriesTable::FREQUENCY_WEEKLY,
				RecurrenceFrequency::Monthly => SeriesTable::FREQUENCY_MONTHLY,
				default => SeriesTable::FREQUENCY_DAILY,
			},
			'INTERVAL_VALUE' => $this->interval,
			'WEEK_DAYS_MASK' => match (true)
			{
				$this->isMonthlyRelative() => $this->monthlyRelativeMask(),
				$this->frequency === RecurrenceFrequency::Weekly => array_reduce(
					$this->getWeekDays(),
					static fn (int $mask, int $day): int => $mask | (1 << ($day - 1)),
					0,
				),
				default => 0,
			},
			'MONTH_DAY' => $this->frequency === RecurrenceFrequency::Monthly && !$this->isMonthlyRelative()
				? $this->getMonthDay()
				: null,
			'LOCAL_TIME_SECONDS' => $this->localTimeSeconds,
			'END_TYPE' => match ($this->endType)
			{
				RecurrenceEndType::Date => SeriesTable::END_DATE,
				RecurrenceEndType::Count => SeriesTable::END_COUNT,
				default => SeriesTable::END_TASK_DEADLINE,
			},
			'END_LOCAL_DATE' => $this->endDate === null ? null : new Date($this->endDate, 'Y-m-d'),
			'END_COUNT' => $this->endCount,
			'CONSUMED_COUNT' => $this->consumedCount,
			'PAUSE_REASON' => match ($pauseReason)
			{
				RecurrencePauseReason::Completed => SeriesTable::PAUSE_REASON_COMPLETED,
				RecurrencePauseReason::NoDeadline => SeriesTable::PAUSE_REASON_NO_DEADLINE,
				RecurrencePauseReason::DeadlineBoundary => SeriesTable::PAUSE_REASON_DEADLINE_BOUNDARY,
				default => null,
			},
			'NEXT_BASE_SLOT_AT' => $nextBaseSlotAt === null ? null : DateTime::createFromTimestamp($nextBaseSlotAt),
			'NEXT_EXECUTION_AT' => $nextExecutionAt === null ? null : DateTime::createFromTimestamp($nextExecutionAt),
			'VERSION' => $version,
		];
	}

	public function toArray(): array
	{
		$isMonthly = $this->frequency === RecurrenceFrequency::Monthly;

		return [
			'startDate' => $this->startDate,
			'time' => $this->getTime(),
			'timeZoneId' => $this->timeZoneId,
			'frequency' => $this->frequency->value,
			'interval' => $this->interval,
			'weekDays' => array_map(
				static fn (int $day): string => self::WEEK_DAY_NAMES[$day],
				$this->getWeekDays(),
			),
			'monthlyType' => $isMonthly ? $this->monthlyType->value : null,
			'monthDay' => $isMonthly && !$this->isMonthlyRelative() ? $this->getMonthDay() : null,
			'monthlyWeekDayNum' => $this->isMonthlyRelative() ? $this->monthlyWeekDayNum : null,
			'monthlyWeekDay' => $this->isMonthlyRelative() ? $this->monthlyWeekDay : null,
			'end' => [
				'type' => $this->endType->value,
				'date' => $this->endDate,
				'count' => $this->endCount,
			],
		];
	}

	public function getMonthDay(): int
	{
		return $this->monthDay ?? (int)substr($this->startDate, 8, 2);
	}

	public function withConsumedCount(int $consumedCount): self
	{
		return new self(
			$this->startDate,
			$this->localTimeSeconds,
			$this->timeZoneId,
			$this->frequency,
			$this->interval,
			$this->weekDays,
			$this->monthDay,
			$this->endType,
			$this->endDate,
			$this->endCount,
			$consumedCount,
			$this->monthlyType,
			$this->monthlyWeekDayNum,
			$this->monthlyWeekDay,
		);
	}

	public function getTime(): string
	{
		return sprintf(
			'%02d:%02d',
			intdiv($this->localTimeSeconds, 3600),
			intdiv($this->localTimeSeconds % 3600, 60),
		);
	}

	public function isMonthlyRelative(): bool
	{
		return $this->frequency === RecurrenceFrequency::Monthly
			&& $this->monthlyType === RecurrenceMonthlyType::Relative;
	}

	public function getWeekDays(): array
	{
		$weekDays = array_values(array_unique(array_map('intval', $this->weekDays)));
		sort($weekDays);

		return $weekDays;
	}

	private function validateMonthly(): void
	{
		if ($this->frequency !== RecurrenceFrequency::Monthly)
		{
			return;
		}

		if ($this->monthlyType === RecurrenceMonthlyType::Absolute)
		{
			if ($this->monthlyWeekDayNum !== null)
			{
				throw RecurrenceValidationException::forRule(
					'Monthly week day number is not allowed for absolute monthly recurrence',
					'monthlyWeekDayNum',
				);
			}
			if ($this->monthlyWeekDay !== null)
			{
				throw RecurrenceValidationException::forRule(
					'Monthly week day is not allowed for absolute monthly recurrence',
					'monthlyWeekDay',
				);
			}
			if ($this->monthDay !== null && ($this->monthDay < 1 || $this->monthDay > 31))
			{
				throw RecurrenceValidationException::forRule('Invalid recurrence month day', 'monthDay');
			}

			return;
		}

		if ($this->monthDay !== null)
		{
			throw RecurrenceValidationException::forRule(
				'Month day is not allowed for relative monthly recurrence',
				'monthDay',
			);
		}
		if ($this->monthlyWeekDayNum === null || $this->monthlyWeekDayNum < 0 || $this->monthlyWeekDayNum > 4)
		{
			throw RecurrenceValidationException::forRule(
				'Invalid recurrence monthly week day number',
				'monthlyWeekDayNum',
			);
		}
		if ($this->monthlyWeekDay === null || $this->monthlyWeekDay < 0 || $this->monthlyWeekDay > 6)
		{
			throw RecurrenceValidationException::forRule(
				'Invalid recurrence monthly week day',
				'monthlyWeekDay',
			);
		}
	}

	private static function mapFrequencyFromStorage(string $frequency): RecurrenceFrequency
	{
		return match ($frequency)
		{
			SeriesTable::FREQUENCY_WEEKLY => RecurrenceFrequency::Weekly,
			SeriesTable::FREQUENCY_MONTHLY => RecurrenceFrequency::Monthly,
			default => RecurrenceFrequency::Daily,
		};
	}

	private static function mapEndTypeFromStorage(string $endType): RecurrenceEndType
	{
		return match ($endType)
		{
			SeriesTable::END_DATE => RecurrenceEndType::Date,
			SeriesTable::END_COUNT => RecurrenceEndType::Count,
			default => RecurrenceEndType::TaskDeadline,
		};
	}

	private static function weekDaysFromMask(int $mask): array
	{
		$days = [];
		for ($day = 1; $day <= 7; $day++)
		{
			if (($mask & (1 << ($day - 1))) !== 0)
			{
				$days[] = $day;
			}
		}

		return $days;
	}

	private function monthlyRelativeMask(): int
	{
		return self::MONTHLY_RELATIVE_FLAG
			| ((int)$this->monthlyWeekDayNum << self::MONTHLY_WEEK_SHIFT)
			| (1 << (int)$this->monthlyWeekDay);
	}

	private static function monthlyRelativeFromSeries(array $series): ?array
	{
		if ((string)($series['FREQUENCY'] ?? '') !== SeriesTable::FREQUENCY_MONTHLY)
		{
			return null;
		}

		$mask = (int)($series['WEEK_DAYS_MASK'] ?? 0);
		if (($mask & self::MONTHLY_RELATIVE_FLAG) === 0)
		{
			return null;
		}

		$knownMask = self::WEEK_DAY_MASK | self::MONTHLY_RELATIVE_FLAG | self::MONTHLY_WEEK_MASK;
		$weekDayMask = $mask & self::WEEK_DAY_MASK;
		$monthlyWeekDayNum = ($mask & self::MONTHLY_WEEK_MASK) >> self::MONTHLY_WEEK_SHIFT;
		if (
			($series['MONTH_DAY'] ?? null) !== null
			|| ($mask & ~$knownMask) !== 0
			|| $weekDayMask === 0
			|| ($weekDayMask & ($weekDayMask - 1)) !== 0
			|| $monthlyWeekDayNum > self::MONTHLY_WEEK_LAST
		)
		{
			throw RecurrenceValidationException::forRule(
				'Invalid relative monthly recurrence storage',
				'monthlyType',
			);
		}

		for ($monthlyWeekDay = 0; $monthlyWeekDay <= 6; $monthlyWeekDay++)
		{
			if (($weekDayMask & (1 << $monthlyWeekDay)) !== 0)
			{
				return [
					'monthlyWeekDayNum' => $monthlyWeekDayNum,
					'monthlyWeekDay' => $monthlyWeekDay,
				];
			}
		}

		throw RecurrenceValidationException::forRule(
			'Invalid relative monthly recurrence storage',
			'monthlyWeekDay',
		);
	}

	private static function formatDate(mixed $date): string
	{
		if ($date instanceof Date)
		{
			return $date->format('Y-m-d');
		}

		return substr((string)$date, 0, 10);
	}

	private function isDate(string $date): bool
	{
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches) !== 1)
		{
			return false;
		}

		return $date >= self::MIN_LOCAL_DATE
			&& $date <= self::MAX_LOCAL_DATE
			&& checkdate((int)$matches[2], (int)$matches[3], (int)$matches[1]);
	}
}
