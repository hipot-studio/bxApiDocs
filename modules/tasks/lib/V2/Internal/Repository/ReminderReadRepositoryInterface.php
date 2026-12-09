<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Entity\Task\ReminderCollection;

interface ReminderReadRepositoryInterface
{
	public function getById(int $id): ?Reminder;

	public function getByIds(array $ids): ReminderCollection;

	public function getByTaskId(int $taskId, ?int $userId = null, ?int $offset = null, ?int $limit = null): ReminderCollection;

	public function getByDate(DateTime $reminderData, int $limit = 50): ReminderCollection;

	public function getRecalculableDeadlineReminders(int $taskId): ReminderCollection;

	public function getRecurringReminders(int $taskId): ReminderCollection;

	/** @return array<int, int> interval of every deadline reminder owned by the user, by reminder id */
	public function getDeadlineIntervals(int $taskId, int $userId): array;

	public function getNumberOfReminders(int $taskId, int $userId): int;
}
