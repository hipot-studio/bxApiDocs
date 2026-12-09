<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Entity\Task\ReminderCollection;

interface ReminderRepositoryInterface
{
	public function save(Reminder $reminder): int;

	public function promoteToSeries(Reminder $reminder, Reminder $expectedRoot): void;

	public function saveBatch(ReminderCollection $reminders): array;

	public function replaceForOwner(int $taskId, int $userId, ReminderCollection $reminders): array;

	public function deleteByFilter(array $filter): void;

	public function deleteCompatibleByTaskAndUser(int $taskId, int $userId): void;

	public function getAggregatesByTaskId(int $taskId): array;

	public function restoreAggregates(int $taskId, array $aggregates): void;

	public function applyLifecycle(
		int $taskId,
		array $deleteTypes,
		array $seriesUpdates,
		array $deleteReminderIds = [],
		array $deleteExceptionIds = [],
		bool $manageTransaction = true,
	): void;

	public function mutateSeries(
		Reminder $reminder,
		?int $expectedVersion,
		?array $exception = null,
		array $deleteExceptionIds = [],
		array $clearRecipientExceptionIds = [],
		array $clearTransportExceptionIds = [],
	): void;

	/** @return array{0: Reminder, 1: array} */
	public function lockSeriesForUpdate(
		int $taskId,
		int $reminderId,
		int $expectedVersion,
	): array;

	public function applyLockedSeriesMutation(array $mutation, int $expectedVersion): void;

	public function deleteSeries(int $reminderId, int $expectedVersion): void;
}
