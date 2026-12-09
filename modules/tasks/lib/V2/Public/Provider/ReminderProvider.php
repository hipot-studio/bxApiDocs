<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Provider;

use Bitrix\Main\Provider\Params\PagerInterface;
use Bitrix\Tasks\V2\Internal\Entity\Task\ReminderCollection;
use Bitrix\Tasks\V2\Internal\Repository\ReminderReadRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceDefaults;

class ReminderProvider
{
	public function __construct(
		private readonly ReminderReadRepositoryInterface $reminderReadRepository,
		private readonly RecurrenceDefaults $recurrenceDefaults,
	)
	{

	}

	public function getByTaskId(int $taskId, int $userId, ?PagerInterface $pager = null): ReminderCollection
	{
		return $this->reminderReadRepository->getByTaskId(
			taskId: $taskId,
			userId: $userId,
			offset: $pager?->getOffset(),
			limit: $pager?->getLimit(),
		);
	}

	public function getNumberOfReminders(int $taskId, int $userId): int
	{
		return $this->reminderReadRepository->getNumberOfReminders($taskId, $userId);
	}

	public function getRecurrenceDefaults(int $userId): array
	{
		return $this->recurrenceDefaults->forUser($userId);
	}
}
