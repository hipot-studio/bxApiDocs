<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Task\Reminder;

use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\Recipient;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceFrequency;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceMonthlyType;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RemindBy;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RemindVia;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderException;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderError;

final class ReminderSeriesPatch
{
	private const FIELDS = ['remindBy', 'before', 'recurrence', 'recipients', 'remindVia'];
	private const RECURRENCE_FIELDS = [
		'startDate',
		'time',
		'frequency',
		'interval',
		'weekDays',
		'monthDay',
		'monthlyType',
		'monthlyWeekDayNum',
		'monthlyWeekDay',
		'end',
	];
	private const END_FIELDS = ['type', 'date', 'count'];
	private const REQUIRED_RECURRENCE_FIELDS = ['startDate', 'time', 'frequency', 'interval', 'end'];
	private const WEEK_DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

	private function __construct(
		private readonly array $values,
	)
	{
	}

	public static function fromArray(array $data): self
	{
		if ($data === [] || array_diff(array_keys($data), self::FIELDS) !== [])
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'seriesPatch');
		}

		$values = [];
		if (array_key_exists('remindBy', $data))
		{
			if (!$data['remindBy'] instanceof RemindBy && !is_string($data['remindBy']))
			{
				throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'seriesPatch.remindBy');
			}
			$remindBy = $data['remindBy'] instanceof RemindBy
				? $data['remindBy']
				: RemindBy::tryFrom((string)$data['remindBy']);
			if (!in_array($remindBy, [RemindBy::Date, RemindBy::Deadline], true))
			{
				throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'seriesPatch.remindBy');
			}
			$values['remindBy'] = $remindBy;
		}

		if (array_key_exists('before', $data))
		{
			if ($data['before'] !== null && !is_int($data['before']))
			{
				throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'seriesPatch.before');
			}
			$values['before'] = $data['before'];
		}

		if (array_key_exists('recurrence', $data))
		{
			$values['recurrence'] = self::normalizeRecurrence($data['recurrence']);
		}

		if (array_key_exists('recipients', $data))
		{
			$values['recipients'] = self::normalizeRecipients($data['recipients']);
		}

		if (array_key_exists('remindVia', $data))
		{
			if (!$data['remindVia'] instanceof RemindVia && !is_string($data['remindVia']))
			{
				throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'seriesPatch.remindVia');
			}
			$remindVia = $data['remindVia'] instanceof RemindVia
				? $data['remindVia']
				: RemindVia::tryFrom((string)$data['remindVia']);
			if ($remindVia === null)
			{
				throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'seriesPatch.remindVia');
			}
			$values['remindVia'] = $remindVia;
		}

		return new self($values);
	}

	public function has(string $field): bool
	{
		return array_key_exists($field, $this->values);
	}

	public function get(string $field): mixed
	{
		return $this->values[$field] ?? null;
	}

	public function toArray(): array
	{
		return $this->values;
	}

	private static function normalizeRecurrence(mixed $recurrence): ?array
	{
		if ($recurrence === null)
		{
			return null;
		}
		if (!is_array($recurrence) || array_diff(array_keys($recurrence), self::RECURRENCE_FIELDS) !== [])
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'seriesPatch.recurrence');
		}
		if ($recurrence === [])
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'seriesPatch.recurrence');
		}
		foreach (self::REQUIRED_RECURRENCE_FIELDS as $field)
		{
			if (!array_key_exists($field, $recurrence))
			{
				throw ReminderException::fromReminderError(
					$field === 'end' ? ReminderError::INVALID_END : ReminderError::INVALID_RULE,
					"seriesPatch.recurrence.{$field}",
				);
			}
		}
		self::validateRecurrenceTypes($recurrence);
		if (!is_array($recurrence['end']) || array_diff(array_keys($recurrence['end']), self::END_FIELDS) !== [])
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_END, 'seriesPatch.recurrence.end');
		}
		if ($recurrence['end'] === [])
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_END, 'seriesPatch.recurrence.end');
		}
		if (!array_key_exists('type', $recurrence['end']))
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_END, 'seriesPatch.recurrence.end.type');
		}
		self::validateFrequencyFields($recurrence);

		return $recurrence;
	}

	private static function validateFrequencyFields(array $recurrence): void
	{
		$frequency = RecurrenceFrequency::tryFrom($recurrence['frequency']);
		if ($frequency === null)
		{
			throw ReminderException::fromReminderError(
				ReminderError::INVALID_RULE,
				'seriesPatch.recurrence.frequency',
			);
		}
		if (
			$frequency === RecurrenceFrequency::Weekly
			&& (!array_key_exists('weekDays', $recurrence) || $recurrence['weekDays'] === [])
		)
		{
			throw ReminderException::fromReminderError(
				ReminderError::INVALID_RULE,
				'seriesPatch.recurrence.weekDays',
			);
		}
		if ($frequency !== RecurrenceFrequency::Monthly)
		{
			return;
		}

		$monthlyTypeValue = array_key_exists('monthlyType', $recurrence)
			? $recurrence['monthlyType']
			: RecurrenceMonthlyType::Absolute->value;
		$monthlyType = is_int($monthlyTypeValue)
			? RecurrenceMonthlyType::tryFrom($monthlyTypeValue)
			: null;
		if ($monthlyType === null)
		{
			throw ReminderException::fromReminderError(
				ReminderError::INVALID_RULE,
				'seriesPatch.recurrence.monthlyType',
			);
		}
		if ($monthlyType === RecurrenceMonthlyType::Relative)
		{
			foreach (['monthlyWeekDayNum', 'monthlyWeekDay'] as $field)
			{
				if (!array_key_exists($field, $recurrence) || $recurrence[$field] === null)
				{
					throw ReminderException::fromReminderError(
						ReminderError::INVALID_RULE,
						"seriesPatch.recurrence.{$field}",
					);
				}
			}

			return;
		}
		if (!array_key_exists('monthDay', $recurrence) || $recurrence['monthDay'] === null)
		{
			throw ReminderException::fromReminderError(
				ReminderError::INVALID_RULE,
				'seriesPatch.recurrence.monthDay',
			);
		}
	}

	private static function validateRecurrenceTypes(array $recurrence): void
	{
		$stringFields = ['startDate', 'time', 'frequency'];
		$integerFields = ['monthlyType', 'monthlyWeekDayNum', 'monthlyWeekDay'];
		foreach ($stringFields as $field)
		{
			if (array_key_exists($field, $recurrence) && !is_string($recurrence[$field]))
			{
				throw ReminderException::fromReminderError(
					ReminderError::INVALID_RULE,
					"seriesPatch.recurrence.{$field}",
				);
			}
		}
		foreach ($integerFields as $field)
		{
			if (
				array_key_exists($field, $recurrence)
				&& $recurrence[$field] !== null
				&& !is_int($recurrence[$field])
			)
			{
				throw ReminderException::fromReminderError(
					ReminderError::INVALID_RULE,
					"seriesPatch.recurrence.{$field}",
				);
			}
		}
		if (!is_int($recurrence['interval']) || $recurrence['interval'] < 1)
		{
			throw ReminderException::fromReminderError(
				ReminderError::INVALID_RULE,
				'seriesPatch.recurrence.interval',
			);
		}
		if (
			array_key_exists('monthDay', $recurrence)
			&& $recurrence['monthDay'] !== null
			&& (
				!is_int($recurrence['monthDay'])
				|| $recurrence['monthDay'] < 1
				|| $recurrence['monthDay'] > 31
			)
		)
		{
			throw ReminderException::fromReminderError(
				ReminderError::INVALID_RULE,
				'seriesPatch.recurrence.monthDay',
			);
		}
		if (array_key_exists('weekDays', $recurrence))
		{
			if (!is_array($recurrence['weekDays']) || !array_is_list($recurrence['weekDays']))
			{
				throw ReminderException::fromReminderError(
					ReminderError::INVALID_RULE,
					'seriesPatch.recurrence.weekDays',
				);
			}
			foreach ($recurrence['weekDays'] as $weekDay)
			{
				if (!is_string($weekDay) || !in_array($weekDay, self::WEEK_DAYS, true))
				{
					throw ReminderException::fromReminderError(
						ReminderError::INVALID_RULE,
						'seriesPatch.recurrence.weekDays',
					);
				}
			}
		}
		self::validateMonthlyIntegerRange($recurrence, 'monthlyWeekDayNum', 0, 4);
		self::validateMonthlyIntegerRange($recurrence, 'monthlyWeekDay', 0, 6);
		if (!is_array($recurrence['end'] ?? null))
		{
			return;
		}
		$end = $recurrence['end'];
		if (array_key_exists('type', $end) && !is_string($end['type']))
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_END, 'seriesPatch.recurrence.end.type');
		}
		if (array_key_exists('date', $end) && $end['date'] !== null && !is_string($end['date']))
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_END, 'seriesPatch.recurrence.end.date');
		}
		if (array_key_exists('count', $end) && $end['count'] !== null && !is_int($end['count']))
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_END, 'seriesPatch.recurrence.end.count');
		}
		self::validateInactiveEndFields($end);
	}

	private static function validateMonthlyIntegerRange(
		array $recurrence,
		string $field,
		int $minimum,
		int $maximum,
	): void
	{
		if (
			!array_key_exists($field, $recurrence)
			|| $recurrence[$field] === null
			|| (
				is_int($recurrence[$field])
				&& $recurrence[$field] >= $minimum
				&& $recurrence[$field] <= $maximum
			)
		)
		{
			return;
		}

		throw ReminderException::fromReminderError(
			ReminderError::INVALID_RULE,
			"seriesPatch.recurrence.{$field}",
		);
	}

	private static function validateInactiveEndFields(array $end): void
	{
		$type = $end['type'] ?? null;
		if (!in_array($type, ['taskDeadline', 'date', 'count'], true))
		{
			throw ReminderException::fromReminderError(
				ReminderError::INVALID_END,
				'seriesPatch.recurrence.end.type',
			);
		}
		if ($type !== 'date' && ($end['date'] ?? null) !== null)
		{
			throw ReminderException::fromReminderError(
				ReminderError::INVALID_END,
				'seriesPatch.recurrence.end.date',
			);
		}
		if ($type !== 'count' && ($end['count'] ?? null) !== null)
		{
			throw ReminderException::fromReminderError(
				ReminderError::INVALID_END,
				'seriesPatch.recurrence.end.count',
			);
		}
	}

	private static function normalizeRecipients(mixed $recipients): array
	{
		if (!is_array($recipients) || $recipients === [])
		{
			throw ReminderException::fromReminderError(ReminderError::RECIPIENTS_REQUIRED, 'seriesPatch.recipients');
		}
		if (!array_is_list($recipients))
		{
			throw ReminderException::fromReminderError(
				ReminderError::RECIPIENT_NOT_ALLOWED,
				'seriesPatch.recipients',
			);
		}

		$normalized = [];
		foreach ($recipients as $recipient)
		{
			if (!$recipient instanceof Recipient && !is_string($recipient))
			{
				throw ReminderException::fromReminderError(
					ReminderError::RECIPIENT_NOT_ALLOWED,
					'seriesPatch.recipients',
				);
			}
			$recipient = $recipient instanceof Recipient ? $recipient : Recipient::tryFrom((string)$recipient);
			if ($recipient === null)
			{
				throw ReminderException::fromReminderError(
					ReminderError::RECIPIENT_NOT_ALLOWED,
					'seriesPatch.recipients',
				);
			}
			$normalized[$recipient->value] = $recipient;
		}

		return array_values($normalized);
	}
}
