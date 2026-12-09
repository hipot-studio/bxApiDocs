<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder;

use Bitrix\Main\Validation\ValidationResult;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Entity\Task\ReminderCollection;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RemindBy;
use Bitrix\Tasks\V2\Internal\Repository\ReminderReadRepositoryInterface;

final class ReminderStoredIntervalValidator
{
	public static function validate(
		ReminderCollection $reminders,
		ValidationResult $result,
		ReminderReadRepositoryInterface $repository,
	): ValidationResult
	{
		$stored = [];
		foreach ($reminders as $index => $reminder)
		{
			if (!self::isDeadlineInterval($reminder))
			{
				continue;
			}

			$taskId = (int)$reminder->taskId;
			$userId = (int)$reminder->userId;
			if ($taskId <= 0 || $userId <= 0)
			{
				continue;
			}

			$stored[$taskId][$userId] ??= $repository->getDeadlineIntervals($taskId, $userId);
			if (self::hasStoredInterval($stored[$taskId][$userId], $reminder))
			{
				$result->addError(
					ReminderError::create(ReminderError::INTERVAL_ALREADY_EXISTS, indexes: [$index]),
				);
			}
		}

		return $result;
	}

	/** @param array<int, int> $intervalsById interval of every stored deadline reminder, by reminder id */
	public static function hasStoredInterval(array $intervalsById, Reminder $reminder): bool
	{
		if (!self::isDeadlineInterval($reminder))
		{
			return false;
		}

		$reminderId = (int)$reminder->getId();
		if ($reminderId > 0)
		{
			unset($intervalsById[$reminderId]);
		}

		return in_array($reminder->before, $intervalsById, true);
	}

	private static function isDeadlineInterval(Reminder $reminder): bool
	{
		return $reminder->remindBy === RemindBy::Deadline && $reminder->before !== null;
	}
}
