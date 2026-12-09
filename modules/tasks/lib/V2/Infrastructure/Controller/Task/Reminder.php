<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Controller\Task;

use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Tasks\V2\Infrastructure\Controller\BaseController;
use Bitrix\Tasks\V2\Internal\Access\Reminder\ReminderAccessController;
use Bitrix\Tasks\V2\Internal\Access\Reminder\ReminderAction;
use Bitrix\Tasks\V2\Internal\Access\Task;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderException;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\AbstractCommand;
use Bitrix\Tasks\V2\Public\Command\Task\Reminder\AddReminderCommand;
use Bitrix\Tasks\V2\Public\Command\Task\Reminder\AddRemindersCommand;
use Bitrix\Tasks\V2\Public\Command\Task\Reminder\DeleteReminderCommand;
use Bitrix\Tasks\V2\Public\Command\Task\Reminder\SetRemindersCommand;
use Bitrix\Tasks\V2\Public\Command\Task\Reminder\ReminderOccurrencePatch;
use Bitrix\Tasks\V2\Public\Command\Task\Reminder\ReminderSeriesPatch;
use Bitrix\Tasks\V2\Public\Command\Task\Reminder\UpdateReminderCommand;
use Bitrix\Tasks\V2\Public\Provider\ReminderProvider;
use Bitrix\Tasks\V2\Internal\Access\Service\ReminderAccessService;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\ReminderMapper;
use Bitrix\Tasks\V2\Internal\Repository\ReminderReadRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\TaskRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderError;

class Reminder extends BaseController
{
	private const RESPONSE_MODE_LEGACY = 'legacy';
	private const RESPONSE_MODE_COLLECTION = 'collection';

	/**
	 * @ajaxAction tasks.V2.Task.Reminder.list
	 */
	public function listAction(
		#[Task\Permission\Read]
		Entity\Task $task,
		PageNavigation $pageNavigation,
		ReminderProvider $reminderProvider,
	): Entity\Task\ReminderCollection
	{
		return $reminderProvider->getByTaskId(
			taskId: $task->getId(),
			userId: $this->userId,
			pager: Pager::buildFromPageNavigation($pageNavigation),
		);
	}

	/**
	 * @ajaxAction tasks.V2.Task.Reminder.add
	 */
	public function addAction(
		ReminderAccessService $reminderAccessService,
		ReminderMapper $reminderMapper,
		TaskRepositoryInterface $taskRepository,
		?Entity\Task\Reminder $reminder = null,
		?Entity\Task\ReminderCollection $reminders = null,
		?int $taskId = null,
	): Entity\Task\Reminder|Entity\Task\ReminderCollection|null
	{
		if (($reminder === null) === ($reminders === null))
		{
			$this->addError(ReminderError::create(ReminderError::SCOPE_REQUIRED, 'reminder'));

			return null;
		}

		$taskId ??= $reminder?->taskId;
		if ($taskId === null || $taskId <= 0)
		{
			$this->addError(ReminderError::create(ReminderError::TASK_NOT_FOUND, 'taskId'));

			return null;
		}

		if ($reminders !== null)
		{
			$reminders = $this->buildNewReminderCollection($reminders, $taskId);
			$remindersToCheck = $reminders;
		}
		else
		{
			$reminder = $this->buildNewReminder($reminder, $taskId);
			$remindersToCheck = new Entity\Task\ReminderCollection($reminder);
		}

		if (!$reminderAccessService->canAdd(
			$this->userId,
			$taskId,
			$this->mapAccessParams($remindersToCheck, $reminderMapper),
		))
		{
			$this->addError(ReminderError::create(ReminderError::ACCESS_DENIED));

			return null;
		}

		$task = $taskRepository->getById($taskId);
		if ($task === null)
		{
			$this->addError(ReminderError::create(ReminderError::TASK_NOT_FOUND, 'taskId'));

			return null;
		}
		if ($task->status === Entity\Task\Status::Completed)
		{
			$this->addError(ReminderError::create(ReminderError::TASK_COMPLETED));

			return null;
		}

		if ($reminders !== null)
		{
			foreach ($reminders as $index => $batchReminder)
			{
				if ($batchReminder->remindBy === Entity\Task\Reminder\RemindBy::Deadline && !$task->deadlineTs)
				{
					$this->addError(ReminderError::create(
						ReminderError::DEADLINE_REQUIRED,
						"reminders.{$index}.before",
						[$index],
					));

					return null;
				}
			}

			$result = $this->runCommand(new AddRemindersCommand($reminders));
			if ($result === null)
			{
				return null;
			}

			return $result->getCollection();
		}

		if ($reminder->remindBy === Entity\Task\Reminder\RemindBy::Deadline && !$task->deadlineTs)
		{
			$this->addError(ReminderError::create(ReminderError::DEADLINE_REQUIRED, 'reminder.before'));

			return null;
		}

		$result = $this->runCommand(new AddReminderCommand(
			reminder: $reminder,
		));

		if ($result === null)
		{
			return null;
		}

		return $result->getObject();
	}

	/**
	 * @ajaxAction tasks.V2.Task.Reminder.set
	 */
	public function setAction(
		Entity\Task $task,
		ReminderProvider $reminderProvider,
		ReminderAccessService $reminderAccessService,
		ReminderMapper $reminderMapper,
		TaskRepositoryInterface $taskRepository,
		?Entity\Task\ReminderCollection $reminders = null,
		string $responseMode = self::RESPONSE_MODE_LEGACY,
	): Entity\Task|Entity\Task\ReminderCollection|null
	{
		$taskId = $task->getId();
		if ($taskId === null || $taskId <= 0)
		{
			$this->addError(ReminderError::create(ReminderError::TASK_NOT_FOUND, 'taskId'));

			return null;
		}

		$reminders ??= $task->reminders ?? new Entity\Task\ReminderCollection();
		$reminders = $this->buildNewReminderCollection($reminders, $taskId);
		if (!$reminderAccessService->canAdd(
			$this->userId,
			$taskId,
			$this->mapAccessParams($reminders, $reminderMapper),
		))
		{
			$this->addError(ReminderError::create(ReminderError::ACCESS_DENIED));

			return null;
		}

		$currentTask = $taskRepository->getById($taskId);
		if ($currentTask === null)
		{
			$this->addError(ReminderError::create(ReminderError::TASK_NOT_FOUND, 'taskId'));

			return null;
		}
		if ($currentTask->status === Entity\Task\Status::Completed)
		{
			$this->addError(ReminderError::create(ReminderError::TASK_COMPLETED));

			return null;
		}

		foreach ($reminders as $index => $setReminder)
		{
			if ($setReminder->remindBy === Entity\Task\Reminder\RemindBy::Deadline && !$currentTask->deadlineTs)
			{
				$this->addError(ReminderError::create(
					ReminderError::DEADLINE_REQUIRED,
					"reminders.{$index}.before",
					[$index],
				));

				return null;
			}
		}

		$result = $this->runCommand(new SetRemindersCommand(
			userId: $this->userId,
			taskId: $taskId,
			reminders: $reminders,
			useConsistency: true,
		));

		if ($result === null)
		{
			return null;
		}

		if ($responseMode === self::RESPONSE_MODE_COLLECTION)
		{
			return $reminderProvider->getByTaskId($taskId, $this->userId);
		}

		return $task;
	}

	/**
	 * @ajaxAction tasks.V2.Task.Reminder.update
	 */
	public function updateAction(
		ReminderReadRepositoryInterface $reminderReadRepository,
		ReminderAccessService $reminderAccessService,
		ReminderMapper $reminderMapper,
		TaskRepositoryInterface $taskRepository,
		?Entity\Task\Reminder $reminder = null,
		?array $seriesPatch = null,
		?array $occurrencePatch = null,
		?int $taskId = null,
		?int $id = null,
		?int $expectedSeriesVersion = null,
		?bool $confirmClearFutureExceptions = null,
	): ?Entity\Task\Reminder
	{
		$id ??= $reminder?->getId();
		$hasCompositePatch = $seriesPatch !== null || $occurrencePatch !== null;
		if ($id === null || $id <= 0)
		{
			$this->addError(ReminderError::createForUpdate(ReminderError::TASK_NOT_FOUND, 'id'));

			return null;
		}
		if ($reminder === null && !$hasCompositePatch)
		{
			$this->addError(ReminderError::createForUpdate(ReminderError::SCOPE_REQUIRED, 'seriesPatch'));

			return null;
		}
		if ($reminder !== null && $hasCompositePatch)
		{
			$this->addError(ReminderError::createForUpdate(ReminderError::INVALID_RULE, 'seriesPatch'));

			return null;
		}
		if ($hasCompositePatch)
		{
			// a gone series is reported as an edit conflict by the command, so only an existing one is gated here
			if (!$this->canReadReminder($id) && $reminderReadRepository->getById($id) !== null)
			{
				$this->addError(ReminderError::createForUpdate(ReminderError::ACCESS_DENIED));

				return null;
			}

			try
			{
				$seriesChanges = $seriesPatch === null ? null : ReminderSeriesPatch::fromArray($seriesPatch);
				$occurrenceChanges = $occurrencePatch === null
					? null
					: ReminderOccurrencePatch::fromArray($occurrencePatch);
			}
			catch (ReminderException $exception)
			{
				$this->addError(ReminderError::createForUpdate(
					(string)$exception->getReminderErrorCode(),
					$exception->getField(),
				));

				return null;
			}

			$result = $this->runCommand(new UpdateReminderCommand(
				id: $id,
				taskId: $taskId,
				userId: $this->userId,
				seriesPatch: $seriesChanges,
				occurrencePatch: $occurrenceChanges,
				expectedSeriesVersion: $expectedSeriesVersion,
				confirmClearFutureExceptions: $confirmClearFutureExceptions === true,
			));
			if ($result === null)
			{
				return null;
			}

			return $result->getObject();
		}

		if (!$this->canReadReminder($id))
		{
			$this->addError(ReminderError::createForUpdate(ReminderError::ACCESS_DENIED));

			return null;
		}
		$current = $reminderReadRepository->getById($id);
		if ($current === null)
		{
			$this->addError(ReminderError::createForUpdate(ReminderError::TASK_NOT_FOUND, 'id'));

			return null;
		}
		if ($taskId !== null && $taskId !== $current->taskId)
		{
			$this->addError(ReminderError::createForUpdate(ReminderError::TASK_NOT_FOUND, 'id'));

			return null;
		}
		$currentTask = $taskRepository->getById((int)$current->taskId);
		if ($currentTask === null)
		{
			$this->addError(ReminderError::createForUpdate(ReminderError::TASK_NOT_FOUND, 'taskId'));

			return null;
		}
		if ($currentTask->status === Entity\Task\Status::Completed)
		{
			$this->addError(ReminderError::createForUpdate(ReminderError::TASK_COMPLETED));

			return null;
		}

		$legacyChanges = $reminder === null
			? null
			: $reminder->cloneWith([
				'id' => $id,
				'taskId' => $current->taskId,
				'userId' => $this->userId,
			]);
		if ($legacyChanges !== null && !$reminderAccessService->canAdd(
			$this->userId,
			(int)$current->taskId,
			$this->mapAccessParams(
				new Entity\Task\ReminderCollection($this->buildUpdateCandidate($current, $legacyChanges)),
				$reminderMapper,
			),
		))
		{
			$this->addError(ReminderError::createForUpdate(
				ReminderError::RECIPIENT_NOT_ALLOWED,
				'reminder.recipients',
			));

			return null;
		}
		$result = $this->runCommand(new UpdateReminderCommand(
			id: $id,
			userId: $this->userId,
			reminder: $legacyChanges,
		));

		if ($result === null)
		{
			return null;
		}

		return $result->getObject();
	}

	protected function canReadReminder(int $id): bool
	{
		return ReminderAccessController::can($this->userId, ReminderAction::Read, $id);
	}

	private function buildUpdateCandidate(
		Entity\Task\Reminder $current,
		Entity\Task\Reminder $changes,
	): Entity\Task\Reminder
	{
		$props = array_filter($changes->toArray(), static fn (mixed $value): bool => $value !== null);
		unset($props['id'], $props['taskId'], $props['userId'], $props['seriesState']);
		if ($changes->recurrence !== null && $current->recurrence !== null)
		{
			$props['recurrence'] = array_replace($current->recurrence, $changes->recurrence);
		}
		if ($changes->recipients === null && $changes->recipient !== null)
		{
			if (
				count($current->recipients ?? []) > 1
				&& $changes->recipient !== $current->recipient
			)
			{
				return $current;
			}

			$props['recipients'] = [$changes->recipient];
		}

		return $current->cloneWith($props);
	}

	/**
	 * @ajaxAction tasks.V2.Task.Reminder.delete
	 */
	public function deleteAction(
		ReminderReadRepositoryInterface $reminderReadRepository,
		ReminderProvider $reminderProvider,
		ReminderAccessService $reminderAccessService,
		ReminderMapper $reminderMapper,
		TaskRepositoryInterface $taskRepository,
		?Entity\Task\Reminder $reminder = null,
		?int $taskId = null,
		?int $id = null,
		string $scope = 'series',
		?string $occurrenceId = null,
		?int $expectedSeriesVersion = null,
		string $responseMode = self::RESPONSE_MODE_LEGACY,
	): bool|Entity\Task\ReminderCollection|null
	{
		$id ??= $reminder?->getId();
		if ($id === null || $id <= 0)
		{
			$this->addError(ReminderError::create(ReminderError::TASK_NOT_FOUND, 'id'));

			return null;
		}

		if (!ReminderAccessController::can($this->userId, ReminderAction::Read, $id))
		{
			$this->addError(ReminderError::create(ReminderError::ACCESS_DENIED));

			return null;
		}
		$current = $reminderReadRepository->getById($id);
		if ($current === null)
		{
			$this->addError(ReminderError::create(ReminderError::TASK_NOT_FOUND, 'id'));

			return null;
		}
		if ($taskId !== null && $taskId !== $current->taskId)
		{
			$this->addError(ReminderError::create(ReminderError::TASK_NOT_FOUND, 'id'));

			return null;
		}
		$currentTask = $taskRepository->getById((int)$current->taskId);
		if ($currentTask === null)
		{
			$this->addError(ReminderError::create(ReminderError::TASK_NOT_FOUND, 'taskId'));

			return null;
		}
		if ($currentTask->status === Entity\Task\Status::Completed)
		{
			$this->addError(ReminderError::create(ReminderError::TASK_COMPLETED));

			return null;
		}
		$result = $this->runCommand(new DeleteReminderCommand(
			id: $id,
			scope: $scope,
			occurrenceId: $occurrenceId,
			expectedSeriesVersion: $expectedSeriesVersion,
		));

		if ($result === null)
		{
			return null;
		}

		if ($responseMode === self::RESPONSE_MODE_COLLECTION)
		{
			return $reminderProvider->getByTaskId((int)$current->taskId, $this->userId);
		}

		return true;
	}

	private function buildNewReminder(
		Entity\Task\Reminder $reminder,
		int $taskId,
	): Entity\Task\Reminder
	{
		return new Entity\Task\Reminder(
			userId: $this->userId,
			taskId: $taskId,
			nextRemindTs: $reminder->nextRemindTs,
			remindBy: $reminder->remindBy,
			remindVia: $reminder->remindVia,
			recipient: $reminder->recipient,
			recipients: $reminder->recipients,
			rrule: $reminder->rrule,
			before: $reminder->before,
			recurrence: $reminder->recurrence,
		);
	}

	private function buildNewReminderCollection(
		Entity\Task\ReminderCollection $reminders,
		int $taskId,
	): Entity\Task\ReminderCollection
	{
		$newReminders = [];
		foreach ($reminders as $reminder)
		{
			$newReminders[] = $this->buildNewReminder($reminder, $taskId);
		}

		return new Entity\Task\ReminderCollection(...$newReminders);
	}

	/**
	 * Command validation failures leave run() as an exception, so they have to be turned into the controller
	 * error contract here. Returns null when the command failed and its errors are already published.
	 */
	private function runCommand(AbstractCommand $command): ?Result
	{
		try
		{
			$result = $command->run();
		}
		catch (CommandValidationException $exception)
		{
			$validationErrors = $exception->getValidationErrors();
			if ($validationErrors === [])
			{
				throw $exception;
			}

			$this->addErrors($validationErrors);

			return null;
		}

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result;
	}

	private function mapAccessParams(
		Entity\Task\ReminderCollection $reminders,
		ReminderMapper $reminderMapper,
	): array
	{
		$params = [];
		foreach ($reminders as $reminder)
		{
			$recipients = $reminder->recipients ?? array_filter([$reminder->recipient]);
			foreach ($recipients as $recipient)
			{
				$params[] = $reminderMapper->mapFromEntity(
					$reminder->cloneWith(['recipient' => $recipient, 'recipients' => null]),
				);
			}
		}

		return $params;
	}
}
