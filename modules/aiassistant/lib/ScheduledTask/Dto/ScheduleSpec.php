<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Dto;

use Bitrix\AiAssistant\ScheduledTask\Enum\ScheduleType;
use Bitrix\AiAssistant\ScheduledTask\Exception\ScheduledTaskValidationException;

final class ScheduleSpec
{
	public function __construct(
		public readonly ScheduleType $type,
		public readonly string $timezone,
		public readonly ?string $localAt = null,
		public readonly ?string $time = null,
		public readonly array $weekdays = [],
		public readonly ?int $day = null,
	)
	{
		if (!in_array($timezone, timezone_identifiers_list(), true))
		{
			throw new ScheduledTaskValidationException(
				field: 'schedule.timezone',
				reason: 'invalid_value',
				expected: 'IANA timezone identifier',
			);
		}

		match ($type)
		{
			ScheduleType::Once => $this->validateOnce(),
			ScheduleType::Daily => $this->validateDaily(),
			ScheduleType::Weekly => $this->validateWeekly(),
			ScheduleType::Monthly => $this->validateMonthly(),
		};
	}

	public function toScheduleData(): array
	{
		return match ($this->type)
		{
			ScheduleType::Once => ['localAt' => $this->localAt],
			ScheduleType::Daily => ['time' => $this->time],
			ScheduleType::Weekly => [
				'time' => $this->time,
				'weekdays' => $this->weekdays,
			],
			ScheduleType::Monthly => [
				'time' => $this->time,
				'day' => $this->day,
			],
		};
	}

	private function validateOnce(): void
	{
		if ($this->localAt === null)
		{
			throw new ScheduledTaskValidationException(
				field: 'schedule.localAt',
				reason: 'required',
			);
		}
		if (!$this->isLocalAtValid($this->localAt))
		{
			throw new ScheduledTaskValidationException(
				field: 'schedule.localAt',
				reason: 'invalid_format',
				expected: 'YYYY-MM-DD HH:MM',
			);
		}

		$conflictingFields = [];
		if ($this->time !== null)
		{
			$conflictingFields[] = 'schedule.time';
		}
		if ($this->weekdays !== [])
		{
			$conflictingFields[] = 'schedule.weekdays';
		}
		if ($this->day !== null)
		{
			$conflictingFields[] = 'schedule.day';
		}
		if ($conflictingFields !== [])
		{
			$this->throwIncompatibleFields($conflictingFields);
		}
	}

	private function validateDaily(): void
	{
		$this->validateTime();

		$conflictingFields = [];
		if ($this->localAt !== null)
		{
			$conflictingFields[] = 'schedule.localAt';
		}
		if ($this->weekdays !== [])
		{
			$conflictingFields[] = 'schedule.weekdays';
		}
		if ($this->day !== null)
		{
			$conflictingFields[] = 'schedule.day';
		}
		if ($conflictingFields !== [])
		{
			$this->throwIncompatibleFields($conflictingFields);
		}
	}

	private function validateWeekly(): void
	{
		$this->validateTime();

		$weekdaysAreValid
			= $this->weekdays !== []
			&& count($this->weekdays) === count(array_unique($this->weekdays, SORT_REGULAR));
		foreach ($this->weekdays as $weekday)
		{
			if (!is_int($weekday) || $weekday < 1 || $weekday > 7)
			{
				$weekdaysAreValid = false;

				break;
			}
		}

		if (!$weekdaysAreValid)
		{
			throw new ScheduledTaskValidationException(
				field: 'schedule.weekdays',
				reason: 'invalid_value',
				allowedValues: [1, 2, 3, 4, 5, 6, 7],
			);
		}

		$conflictingFields = [];
		if ($this->localAt !== null)
		{
			$conflictingFields[] = 'schedule.localAt';
		}
		if ($this->day !== null)
		{
			$conflictingFields[] = 'schedule.day';
		}
		if ($conflictingFields !== [])
		{
			$this->throwIncompatibleFields($conflictingFields);
		}
	}

	private function validateMonthly(): void
	{
		$this->validateTime();

		if ($this->day === null)
		{
			throw new ScheduledTaskValidationException(
				field: 'schedule.day',
				reason: 'required',
			);
		}
		if ($this->day < 1 || $this->day > 31)
		{
			throw new ScheduledTaskValidationException(
				field: 'schedule.day',
				reason: 'invalid_value',
				expected: 'integer from 1 to 31',
			);
		}

		$conflictingFields = [];
		if ($this->localAt !== null)
		{
			$conflictingFields[] = 'schedule.localAt';
		}
		if ($this->weekdays !== [])
		{
			$conflictingFields[] = 'schedule.weekdays';
		}
		if ($conflictingFields !== [])
		{
			$this->throwIncompatibleFields($conflictingFields);
		}
	}

	private function validateTime(): void
	{
		if ($this->time === null)
		{
			throw new ScheduledTaskValidationException(
				field: 'schedule.time',
				reason: 'required',
			);
		}
		if (!$this->isTimeValid($this->time))
		{
			throw new ScheduledTaskValidationException(
				field: 'schedule.time',
				reason: 'invalid_format',
				expected: 'HH:MM',
			);
		}
	}

	private function throwIncompatibleFields(array $conflictingFields): never
	{
		throw new ScheduledTaskValidationException(
			field: 'schedule',
			reason: 'incompatible_fields',
			conflictingFields: $conflictingFields,
		);
	}

	private function isLocalAtValid(?string $localAt): bool
	{
		if ($localAt === null)
		{
			return false;
		}

		$value = \DateTimeImmutable::createFromFormat(
			'!Y-m-d H:i',
			$localAt,
			new \DateTimeZone('UTC'),
		);

		return $value !== false && $value->format('Y-m-d H:i') === $localAt;
	}

	private function isTimeValid(?string $time): bool
	{
		if ($time === null)
		{
			return false;
		}

		$value = \DateTimeImmutable::createFromFormat('!H:i', $time, new \DateTimeZone('UTC'));

		return $value !== false && $value->format('H:i') === $time;
	}
}
