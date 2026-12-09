<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Task\Reminder;

use Bitrix\Tasks\V2\Internal\Access\Service\ReminderAccessService;
use Bitrix\Tasks\V2\Internal\Access\Reminder\ReminderAccessController;
use Bitrix\Tasks\V2\Internal\Access\Reminder\ReminderAction;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderException;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\ReminderMapper;
use Bitrix\Tasks\V2\Internal\Repository\ReminderReadRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\ReminderRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\TaskRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Consistency\Strategy\Transaction;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderError;
use Bitrix\Tasks\V2\Internal\Service\Task\ReminderService;
use RuntimeException;

class UpdateReminderHandler
{
	public function __construct(
		private readonly ReminderService $reminderService,
		private readonly ReminderReadRepositoryInterface $reminderReadRepository,
		private readonly ReminderRepositoryInterface $reminderRepository,
		private readonly ReminderAccessService $reminderAccessService,
		private readonly ReminderMapper $reminderMapper,
		private readonly Transaction $transaction,
		private readonly TaskRepositoryInterface $taskRepository,
	)
	{

	}

	public function __invoke(UpdateReminderCommand $command): Reminder
	{
		$id = $command->getId();
		if ($command->seriesPatch !== null || $command->occurrencePatch !== null)
		{
			$expectedVersion = $command->expectedSeriesVersion
				?? throw ReminderException::fromReminderError(
					ReminderError::SERIES_VERSION_REQUIRED,
					'expectedSeriesVersion',
				);
			$taskId = $command->taskId
				?? throw ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'taskId');
			$userId = $command->userId
				?? throw ReminderException::fromReminderError(ReminderError::ACCESS_DENIED);
			$this->assertSeriesUpdatable($userId, $id, $taskId);
			$this->transaction->execute(
				function () use ($command, $userId, $taskId, $id, $expectedVersion): void {
					[$current, $aggregate] = $this->reminderRepository->lockSeriesForUpdate(
						$taskId,
						$id,
						$expectedVersion,
					);
					$mutation = $this->reminderService->buildCompositeMutation(
						$current,
						$aggregate,
						$command->seriesPatch?->toArray(),
						$command->occurrencePatch?->toArray(),
						$command->confirmClearFutureExceptions,
					);
					if (($mutation['mutationRequired'] ?? true) === false)
					{
						return;
					}
					$this->assertCanAdd(
						$userId,
						(int)$current->taskId,
						(array)($mutation['seriesAccessCandidates'] ?? []),
						$command->seriesPatch?->has('recipients') === true ? 'seriesPatch.recipients' : null,
					);
					$this->assertCanAdd(
						$userId,
						(int)$current->taskId,
						(array)($mutation['occurrenceAccessCandidates'] ?? []),
						$command->occurrencePatch?->has('recipients') === true ? 'occurrencePatch.recipients' : null,
					);

					$this->reminderRepository->applyLockedSeriesMutation($mutation, $expectedVersion);
				},
			);
		}
		else
		{
			$changes = $command->reminder ?? throw new RuntimeException('Reminder update payload is required');
			$this->assertCompatibleUpdateAllowed($command->userId, $id, $changes);
			$this->reminderService->update($changes);
		}

		return $this->reminderReadRepository->getById($id)
			?? throw new RuntimeException('Failed to read updated reminder');
	}

	/**
	 * Locking and reading the series has to stay behind authorization, so a caller with no access never holds
	 * task locks and never learns the series version. A series that is already gone belongs to nobody, so its
	 * conflict is reported the same way the locked read would report it.
	 */
	private function assertSeriesUpdatable(int $userId, int $reminderId, int $taskId): void
	{
		$current = $this->reminderReadRepository->getById($reminderId);
		if ($current === null)
		{
			throw $this->taskRepository->getById($taskId) === null
				? ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'taskId')
				: ReminderException::fromReminderError(ReminderError::EDIT_CONFLICT, reason: 'deleted');
		}
		if (!$this->canReadReminder($userId, $reminderId))
		{
			throw ReminderException::fromReminderError(ReminderError::ACCESS_DENIED);
		}
		if ((int)$current->taskId !== $taskId)
		{
			throw ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'taskId');
		}
	}

	/**
	 * The controller authorizes the compatible form as well, but the command lives in a public namespace and
	 * promotion widened what this path can write, so the check is repeated here over the record the service
	 * is about to store. A record that is already gone is left to the service, which reports it as its own
	 * error rather than as a denial.
	 */
	private function assertCompatibleUpdateAllowed(?int $userId, int $reminderId, Reminder $changes): void
	{
		$actorId = $userId ?? throw ReminderException::fromReminderError(ReminderError::ACCESS_DENIED);
		$current = $this->reminderReadRepository->getById($reminderId);
		if ($current === null)
		{
			return;
		}

		$this->assertCanAdd(
			$actorId,
			(int)$current->taskId,
			[$this->reminderService->buildCompatibleUpdateCandidate($current, $changes)],
			'reminder.recipients',
		);
	}

	private function assertCanAdd(
		int $userId,
		int $taskId,
		array $candidates,
		?string $recipientsField,
	): void
	{
		if (
			empty($candidates)
			|| $this->reminderAccessService->canAdd($userId, $taskId, $this->mapAccessParams($candidates))
		)
		{
			return;
		}

		throw ReminderException::fromReminderError(
			$recipientsField === null ? ReminderError::ACCESS_DENIED : ReminderError::RECIPIENT_NOT_ALLOWED,
			$recipientsField,
		);
	}

	private function mapAccessParams(array $reminders): array
	{
		$params = [];
		foreach ($reminders as $reminder)
		{
			if (!$reminder instanceof Reminder)
			{
				continue;
			}
			foreach ($reminder->recipients ?? array_filter([$reminder->recipient]) as $recipient)
			{
				$params[] = $this->reminderMapper->mapFromEntity(
					$reminder->cloneWith(['recipient' => $recipient, 'recipients' => null]),
				);
			}
		}

		return $params;
	}

	protected function canReadReminder(int $userId, int $reminderId): bool
	{
		return ReminderAccessController::can($userId, ReminderAction::Read, $reminderId);
	}
}
