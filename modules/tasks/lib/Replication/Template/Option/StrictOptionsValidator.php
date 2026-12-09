<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Replication\Template\Option;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\Replication\Template\Enum\DeadlineType;

class StrictOptionsValidator
{
	public const ERROR_CODE = 'TASKS_TEMPLATE_REPLICATION_PARAMS_INVALID';
	public const LOG_MARKER = 'TASKS_TEMPLATE_REPLICATION_VALIDATION_FAILED';

	private const PERIODS = ['daily', 'weekly', 'monthly', 'yearly'];
	private const REPEAT_TILL_VALUES = ['endless', 'date', 'times'];
	private const OFFSET_DAY_TYPES = ['calendar', 'workday'];

	private array $optionsKeys = [];

	public function __construct(private readonly array $context = [])
	{
	}

	public function validate(mixed $options): Result
	{
		$this->optionsKeys = [];
		$result = new Result();
		if (!is_array($options) || $options === [])
		{
			return $this->addError($result, 'options_empty_or_not_array');
		}

		$this->optionsKeys = array_map('strval', array_keys($options));
		$period = $options['PERIOD'] ?? 'daily';
		if ($period === null || $period === '')
		{
			$period = 'daily';
		}

		$checks = [
			'period' => $this->isOptionalPeriod($options),
			'time' => $this->isTime($options['TIME'] ?? null),
			'start_date' => $this->isOptionalStartDate($options),
			'week_days' => $period !== 'weekly' || $this->isWeekDays($options),
			'workday_only' => $this->isOptionalWorkdayOnly($options),
			'repeat_till' => $this->isRepeatTillValid($options),
			'timezone_offset' => $this->isOptionalNumber($options, 'TIMEZONE_OFFSET'),
			'deadline_offset' => $this->isOptionalNonNegativeNumber($options, 'DEADLINE_OFFSET'),
			'deadline_type' => $this->isOptionalDeadlineType($options),
			'create_offset' => $this->isOptionalNonNegativeNumber($options, 'CREATE_OFFSET'),
			'completion_delay' => $this->isOptionalNonNegativeNumber($options, 'COMPLETION_DELAY'),
			'offset_day_type' => $this->isOptionalOffsetDayType($options),
			'deadline_after' => $this->isOptionalNonNegativeNumber($options, 'DEADLINE_AFTER'),
		];
		foreach ($checks as $reason => $isValid)
		{
			if (!$isValid)
			{
				return $this->addError($result, $reason);
			}
		}

		return match ($period) {
			'daily' => $this->validateDaily($options, $result),
			'weekly' => $this->validateWeekly($options, $result),
			'monthly' => $this->validateMonthly($options, $result),
			'yearly' => $this->validateYearly($options, $result),
		};
	}

	private function isOptionalDeadlineType(array $options): bool
	{
		return !array_key_exists('DEADLINE_TYPE', $options)
			|| $options['DEADLINE_TYPE'] === null
			|| $options['DEADLINE_TYPE'] === DeadlineType::CreationDay->value
		;
	}

	private function validateDaily(array $options, Result $result): Result
	{
		return $this->isOptionalPositiveInteger($options, 'EVERY_DAY')
			&& $this->isOptionalNonNegativeInteger($options, 'DAILY_MONTH_INTERVAL')
			? $result
			: $this->addError($result, 'daily_interval');
	}

	private function validateWeekly(array $options, Result $result): Result
	{
		if (!$this->isRequiredPositiveInteger($options, 'EVERY_WEEK'))
		{
			return $this->addError($result, 'weekly_every_week');
		}

		return $result;
	}

	private function isWeekDays(array $options): bool
	{
		if (!array_key_exists('WEEK_DAYS', $options))
		{
			return false;
		}

		$weekDays = $options['WEEK_DAYS'];
		if (!is_array($weekDays))
		{
			return false;
		}

		$normalizedWeekDays = [];
		foreach ($weekDays as $weekDay)
		{
			if (!$this->isIntegerInRange($weekDay, 1, 7))
			{
				return false;
			}

			$normalizedWeekDays[] = (int)$weekDay;
		}

		return count($normalizedWeekDays) === count(array_unique($normalizedWeekDays));
	}

	private function validateMonthly(array $options, Result $result): Result
	{
		if (!$this->isRequiredIntegerInRange($options, 'MONTHLY_TYPE', 1, 2))
		{
			return $this->addError($result, 'monthly_type');
		}

		return (int)$options['MONTHLY_TYPE'] === 1
			? $this->validateRequiredFields($options, $result, [
				['MONTHLY_DAY_NUM', 1, 31],
				['MONTHLY_MONTH_NUM_1', 1, PHP_INT_MAX],
			])
			: $this->validateRequiredFields($options, $result, [
				['MONTHLY_WEEK_DAY_NUM', 0, 4],
				['MONTHLY_WEEK_DAY', 0, 6],
				['MONTHLY_MONTH_NUM_2', 1, PHP_INT_MAX],
			]);
	}

	private function validateYearly(array $options, Result $result): Result
	{
		if (!$this->isRequiredIntegerInRange($options, 'YEARLY_TYPE', 1, 2))
		{
			return $this->addError($result, 'yearly_type');
		}

		return (int)$options['YEARLY_TYPE'] === 1
			? $this->validateRequiredFields($options, $result, [
				['YEARLY_DAY_NUM', 1, 31],
				['YEARLY_MONTH_1', 0, 11],
			])
			: $this->validateRequiredFields($options, $result, [
				['YEARLY_WEEK_DAY_NUM', 0, 4],
				['YEARLY_WEEK_DAY', 0, 6],
				['YEARLY_MONTH_2', 0, 11],
			]);
	}

	private function validateRequiredFields(array $options, Result $result, array $fields): Result
	{
		foreach ($fields as [$field, $min, $max])
		{
			if (!$this->isRequiredIntegerInRange($options, $field, $min, $max))
			{
				return $this->addError($result, 'required_field:' . $field);
			}
		}

		return $result;
	}

	private function isRepeatTillValid(array $options): bool
	{
		// Missing/empty REPEAT_TILL is a legacy implicit endless contract used by the agent.
		if (
			!array_key_exists('REPEAT_TILL', $options)
			|| $options['REPEAT_TILL'] === null
			|| $options['REPEAT_TILL'] === ''
		)
		{
			return true;
		}

		if (!$this->hasStringValue($options, 'REPEAT_TILL', self::REPEAT_TILL_VALUES))
		{
			return false;
		}

		return match ($options['REPEAT_TILL']) {
			'endless' => true,
			'times' => $this->isPositiveNumber($options['TIMES'] ?? null),
			'date' => $this->isValidDate($options['END_DATE'] ?? null),
			default => false,
		};
	}

	private function isOptionalPeriod(array $options): bool
	{
		if (!array_key_exists('PERIOD', $options) || $options['PERIOD'] === null || $options['PERIOD'] === '')
		{
			return true;
		}

		return $this->hasStringValue($options, 'PERIOD', self::PERIODS);
	}

	private function isOptionalStartDate(array $options): bool
	{
		// Missing/empty START_DATE is a legacy contract: the agent starts from the current time.
		if (!array_key_exists('START_DATE', $options) || $options['START_DATE'] === null)
		{
			return true;
		}

		if (!is_string($options['START_DATE']))
		{
			return false;
		}

		if (trim($options['START_DATE']) === '')
		{
			return true;
		}

		return $this->isValidDate($options['START_DATE']);
	}

	private function isOptionalWorkdayOnly(array $options): bool
	{
		return !array_key_exists('WORKDAY_ONLY', $options)
			|| $options['WORKDAY_ONLY'] === 'Y'
			|| $options['WORKDAY_ONLY'] === 'N';
	}

	private function isOptionalOffsetDayType(array $options): bool
	{
		return !array_key_exists('OFFSET_DAY_TYPE', $options)
			|| (is_string($options['OFFSET_DAY_TYPE']) && in_array($options['OFFSET_DAY_TYPE'], self::OFFSET_DAY_TYPES, true));
	}

	private function isOptionalPositiveInteger(array $options, string $field): bool
	{
		return !array_key_exists($field, $options) || $this->isIntegerInRange($options[$field], 1, PHP_INT_MAX);
	}

	private function isOptionalNonNegativeInteger(array $options, string $field): bool
	{
		return !array_key_exists($field, $options) || $this->isIntegerInRange($options[$field], 0, PHP_INT_MAX);
	}

	private function isRequiredPositiveInteger(array $options, string $field): bool
	{
		return $this->isRequiredIntegerInRange($options, $field, 1, PHP_INT_MAX);
	}

	private function isRequiredIntegerInRange(array $options, string $field, int $min, int $max): bool
	{
		return array_key_exists($field, $options) && $this->isIntegerInRange($options[$field], $min, $max);
	}

	private function isIntegerInRange(mixed $value, int $min, int $max): bool
	{
		if (is_int($value))
		{
			return $value >= $min && $value <= $max;
		}

		if (!is_string($value) || preg_match('/^[0-9]+$/D', $value) !== 1)
		{
			return false;
		}

		$normalized = ltrim($value, '0');
		$normalized = $normalized === '' ? '0' : $normalized;
		$maxValue = (string)$max;
		if (
			strlen($normalized) > strlen($maxValue)
			|| (strlen($normalized) === strlen($maxValue) && strcmp($normalized, $maxValue) > 0)
		)
		{
			return false;
		}

		$integer = (int)$normalized;

		return $integer >= $min && $integer <= $max;
	}

	private function isOptionalNonNegativeNumber(array $options, string $field): bool
	{
		return !array_key_exists($field, $options) || $this->isNumberInRange($options[$field], 0, PHP_INT_MAX);
	}

	private function isOptionalNumber(array $options, string $field): bool
	{
		return !array_key_exists($field, $options) || $this->isSignedNumberInRange($options[$field]);
	}

	private function isPositiveNumber(mixed $value): bool
	{
		return $this->isNumberInRange($value, 1, PHP_INT_MAX);
	}

	private function isNumberInRange(mixed $value, int $min, int $max): bool
	{
		return $this->isIntegerInRange($value, $min, $max);
	}

	private function isSignedNumberInRange(mixed $value): bool
	{
		if (is_int($value))
		{
			return true;
		}

		if (!is_string($value) || preg_match('/^-?[0-9]+$/D', $value) !== 1)
		{
			return false;
		}

		$isNegative = $value[0] === '-';
		$normalized = ltrim($isNegative ? substr($value, 1) : $value, '0');
		$normalized = $normalized === '' ? '0' : $normalized;
		$maxValue = $isNegative ? ltrim((string)PHP_INT_MIN, '-') : (string)PHP_INT_MAX;

		return strlen($normalized) < strlen($maxValue)
			|| (strlen($normalized) === strlen($maxValue) && strcmp($normalized, $maxValue) <= 0);
	}

	private function hasStringValue(array $options, string $field, array $allowedValues): bool
	{
		return isset($options[$field]) && is_string($options[$field]) && in_array($options[$field], $allowedValues, true);
	}

	private function isTime(mixed $value): bool
	{
		if (!is_string($value) || preg_match('/^(\d{1,2}):(\d{1,2})$/D', $value, $matches) !== 1)
		{
			return false;
		}

		return (int)$matches[1] <= 23 && (int)$matches[2] <= 59;
	}

	private function isNonEmptyString(mixed $value): bool
	{
		return is_string($value) && trim($value) !== '';
	}

	private function isValidDate(mixed $value): bool
	{
		if (!$this->isNonEmptyString($value))
		{
			return false;
		}

		return \MakeTimeStamp(trim($value)) !== false;
	}

	private function addError(Result $result, string $reason): Result
	{
		try
		{
			LogFacade::log(
				$this->context + [
					'reason' => $reason,
					'optionsKeys' => $this->optionsKeys,
				],
				self::LOG_MARKER,
			);
		}
		finally
		{
			$this->optionsKeys = [];
		}

		return $result->addError(new Error('', self::ERROR_CODE));
	}
}
