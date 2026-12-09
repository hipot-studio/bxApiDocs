<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder;

use Bitrix\Main\Validation\ValidationResult;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Entity\Task\ReminderCollection;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RemindBy;

final class ReminderBatchValidator
{
	public static function validate(ReminderCollection $reminders, ValidationResult $result): ValidationResult
	{
		$intervals = [];
		foreach ($reminders as $index => $reminder)
		{
			if ($reminder->recurrence !== null && $reminder->rrule !== null)
			{
				$result->addError(
					ReminderError::create(
						ReminderError::INVALID_RULE,
						"reminders.{$index}.rrule",
						[$index],
					),
				);
			}

			foreach (self::invalidRuleFields($reminder) as $field)
			{
				$result->addError(
					ReminderError::create(
						ReminderError::INVALID_RULE,
						"reminders.{$index}.{$field}",
						[$index],
					),
				);
			}

			if (
				$reminder->recipients === []
				|| ($reminder->recipients === null && $reminder->recipient === null)
			)
			{
				$result->addError(
					ReminderError::create(
						ReminderError::RECIPIENTS_REQUIRED,
						"reminders.{$index}.recipients",
						[$index],
					),
				);
			}

			if ($reminder->remindBy !== RemindBy::Deadline || $reminder->before === null)
			{
				continue;
			}

			$intervals[$reminder->before][] = $index;
		}

		foreach ($intervals as $indexes)
		{
			if (count($indexes) > 1)
			{
				$result->addError(
					ReminderError::create(ReminderError::DUPLICATE_INTERVAL, indexes: $indexes),
				);
			}
		}

		return $result;
	}

	private static function invalidRuleFields(Reminder $reminder): array
	{
		$fields = [];
		if (
			$reminder->remindBy === RemindBy::Deadline
			&& $reminder->before !== null
			&& $reminder->before <= 0
		)
		{
			$fields[] = 'before';
		}
		if ($reminder->recurrence !== null)
		{
			if ($reminder->remindBy !== null && $reminder->remindBy !== RemindBy::Date)
			{
				$fields[] = 'remindBy';
			}
			if ($reminder->before !== null)
			{
				$fields[] = 'before';
			}
		}

		return array_values(array_unique($fields));
	}
}
