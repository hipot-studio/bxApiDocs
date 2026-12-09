<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Date;
use Closure;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceEndType;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceFrequency;

final class RecurrenceSummaryFormatter
{
	private const WEEK_DAY_MESSAGES = [
		1 => 'TASKS_REMINDER_RECURRENCE_WEEK_DAY_MON',
		2 => 'TASKS_REMINDER_RECURRENCE_WEEK_DAY_TUE',
		3 => 'TASKS_REMINDER_RECURRENCE_WEEK_DAY_WED',
		4 => 'TASKS_REMINDER_RECURRENCE_WEEK_DAY_THU',
		5 => 'TASKS_REMINDER_RECURRENCE_WEEK_DAY_FRI',
		6 => 'TASKS_REMINDER_RECURRENCE_WEEK_DAY_SAT',
		7 => 'TASKS_REMINDER_RECURRENCE_WEEK_DAY_SUN',
	];
	private const MONTHLY_WEEK_DAY_MESSAGES = [
		0 => 'TASKS_REMINDER_RECURRENCE_MONTHLY_WEEK_DAY_MON',
		1 => 'TASKS_REMINDER_RECURRENCE_MONTHLY_WEEK_DAY_TUE',
		2 => 'TASKS_REMINDER_RECURRENCE_MONTHLY_WEEK_DAY_WED',
		3 => 'TASKS_REMINDER_RECURRENCE_MONTHLY_WEEK_DAY_THU',
		4 => 'TASKS_REMINDER_RECURRENCE_MONTHLY_WEEK_DAY_FRI',
		5 => 'TASKS_REMINDER_RECURRENCE_MONTHLY_WEEK_DAY_SAT',
		6 => 'TASKS_REMINDER_RECURRENCE_MONTHLY_WEEK_DAY_SUN',
	];
	private const MONTHLY_WEEK_NUM_MESSAGE_NAMES = [
		0 => 'FIRST',
		1 => 'SECOND',
		2 => 'THIRD',
		3 => 'FOURTH',
		4 => 'LAST',
	];

	private readonly Closure $message;
	private readonly Closure $plural;
	private readonly Closure $dateFormatter;

	public function __construct(
		?Closure $message = null,
		?Closure $plural = null,
		?Closure $dateFormatter = null,
	)
	{
		$this->message = $message
			?? static fn (string $code, array $replace = []): ?string => Loc::getMessage($code, $replace);
		$this->plural = $plural
			?? static fn (string $code, int $count): ?string => Loc::getMessagePlural($code, $count);
		$this->dateFormatter = $dateFormatter
			?? static fn (string $date): string => (new Date($date, 'Y-m-d'))->format(Date::getFormat());
	}

	public function format(RecurrenceRule $rule): string
	{
		return implode('; ', $this->formatParts($rule));
	}

	/**
	 * The client renders the period and the end as separate lines, so joining them is up to the client.
	 *
	 * @return array{period: string, end: string}
	 */
	public function formatParts(RecurrenceRule $rule): array
	{
		Loc::loadMessages(__FILE__);

		return [
			'period' => match ($rule->frequency)
			{
				RecurrenceFrequency::Weekly => $this->formatWeekly($rule),
				RecurrenceFrequency::Monthly => $this->formatMonthly($rule),
				default => $this->formatDaily($rule),
			},
			'end' => $this->formatEnd($rule),
		];
	}

	private function formatDaily(RecurrenceRule $rule): string
	{
		if ($rule->interval === 1)
		{
			return $this->getMessage('TASKS_REMINDER_RECURRENCE_DAILY', ['#TIME#' => $rule->getTime()]);
		}

		return $this->getMessage('TASKS_REMINDER_RECURRENCE_EVERY', [
			'#INTERVAL#' => $rule->interval,
			'#UNIT#' => $this->getPlural('TASKS_REMINDER_RECURRENCE_DAY', $rule->interval),
			'#TIME#' => $rule->getTime(),
		]);
	}

	private function formatWeekly(RecurrenceRule $rule): string
	{
		$days = implode(', ', array_map(
			fn (int $day): string => $this->getMessage(self::WEEK_DAY_MESSAGES[$day]),
			$rule->getWeekDays(),
		));
		if ($rule->interval === 1)
		{
			return $this->getMessage('TASKS_REMINDER_RECURRENCE_WEEKLY', [
				'#DAYS#' => $days,
				'#TIME#' => $rule->getTime(),
			]);
		}

		return $this->getMessage('TASKS_REMINDER_RECURRENCE_EVERY_WEEK', [
			'#INTERVAL#' => $rule->interval,
			'#UNIT#' => $this->getPlural('TASKS_REMINDER_RECURRENCE_WEEK', $rule->interval),
			'#DAYS#' => $days,
			'#TIME#' => $rule->getTime(),
		]);
	}

	private function formatMonthly(RecurrenceRule $rule): string
	{
		if ($rule->isMonthlyRelative())
		{
			return $this->formatMonthlyRelative($rule);
		}

		if ($rule->interval === 1)
		{
			return $this->getMessage('TASKS_REMINDER_RECURRENCE_MONTHLY', [
				'#DAY#' => $rule->getMonthDay(),
				'#TIME#' => $rule->getTime(),
			]);
		}

		return $this->getMessage('TASKS_REMINDER_RECURRENCE_EVERY_MONTH', [
			'#INTERVAL#' => $rule->interval,
			'#UNIT#' => $this->getPlural('TASKS_REMINDER_RECURRENCE_MONTH', $rule->interval),
			'#DAY#' => $rule->getMonthDay(),
			'#TIME#' => $rule->getTime(),
		]);
	}

	private function formatMonthlyRelative(RecurrenceRule $rule): string
	{
		$gender = $this->monthlyWeekDayGender((int)$rule->monthlyWeekDay);
		$ordinalName = self::MONTHLY_WEEK_NUM_MESSAGE_NAMES[(int)$rule->monthlyWeekDayNum];
		$replace = [
			'#ORDINAL#' => $this->getMessage("TASKS_REMINDER_RECURRENCE_MONTHLY_WEEK_{$ordinalName}_{$gender}"),
			'#WEEK_DAY#' => $this->getMessage(self::MONTHLY_WEEK_DAY_MESSAGES[(int)$rule->monthlyWeekDay]),
			'#TIME#' => $rule->getTime(),
		];
		if ($rule->interval === 1)
		{
			return $this->getMessage("TASKS_REMINDER_RECURRENCE_MONTHLY_RELATIVE_{$gender}", $replace);
		}

		return $this->getMessage("TASKS_REMINDER_RECURRENCE_EVERY_MONTH_RELATIVE_{$gender}", [
			...$replace,
			'#INTERVAL#' => $rule->interval,
			'#UNIT#' => $this->getPlural('TASKS_REMINDER_RECURRENCE_MONTH', $rule->interval),
		]);
	}

	private function monthlyWeekDayGender(int $monthlyWeekDay): string
	{
		return match ($monthlyWeekDay)
		{
			2, 4, 5 => 'F',
			6 => 'N',
			default => 'M',
		};
	}

	private function formatEnd(RecurrenceRule $rule): string
	{
		return match ($rule->endType)
		{
			RecurrenceEndType::Date => $this->getMessage('TASKS_REMINDER_RECURRENCE_END_DATE', [
				'#DATE#' => $this->date((string)$rule->endDate),
			]),
			RecurrenceEndType::Count => $this->getMessage('TASKS_REMINDER_RECURRENCE_END_COUNT', [
				'#COUNT#' => $rule->endCount,
				'#UNIT#' => $this->getPlural('TASKS_REMINDER_RECURRENCE_TIME', (int)$rule->endCount),
			]),
			default => $this->getMessage('TASKS_REMINDER_RECURRENCE_END_DEADLINE'),
		};
	}

	private function date(string $date): string
	{
		return (string)($this->dateFormatter)($date);
	}

	private function getMessage(string $code, array $replace = []): string
	{
		return (string)($this->message)($code, $replace);
	}

	private function getPlural(string $code, int $count): string
	{
		return (string)($this->plural)($code, $count);
	}
}
