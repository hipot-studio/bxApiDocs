<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder;

use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RemindBy;
use Bitrix\Tasks\V2\Internal\Repository\ReminderReadRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Task\ReminderService;

class CopyReminderService
{
	public function __construct(
		private readonly ReminderService $reminderService,
		private readonly ReminderReadRepositoryInterface $reminderReadRepository,
	)
	{

	}

	public function copy(int $fromTaskId, int $toTaskId, int $userId): void
	{
		$reminders = $this->reminderReadRepository->getByTaskId($fromTaskId);

		// reminders of every owner become reminders of the copying user, so the same deadline
		// interval may come from several owners and must be copied once
		$copiedIntervals = [];
		foreach ($reminders as $reminder)
		{
			if ($reminder->nextRemindTs === null || !$this->isCopyable($reminder))
			{
				continue;
			}

			if ($reminder->remindBy === RemindBy::Deadline && $reminder->before !== null)
			{
				if (isset($copiedIntervals[$reminder->before]))
				{
					continue;
				}

				$copiedIntervals[$reminder->before] = true;
			}

			$newReminder = $reminder->cloneWith(['id' => null, 'userId' => $userId, 'taskId' => $toTaskId]);

			$this->reminderService->add($newReminder);
		}
	}

	private function isCopyable(Reminder $reminder): bool
	{
		if ($reminder->remindBy === RemindBy::Recurring)
		{
			return $reminder->compatibilityMode === 'legacyReadOnly';
		}

		if (
			$reminder->recurrence !== null
			|| $reminder->seriesState !== null
		)
		{
			return false;
		}

		return in_array($reminder->remindBy, [RemindBy::Date, RemindBy::Deadline], true);
	}
}
