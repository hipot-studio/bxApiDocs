<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder;

use Bitrix\Tasks\Internals\Task\Reminder\ExceptionTable;
use Bitrix\Tasks\Internals\Task\Reminder\SeriesTable;
use Bitrix\Tasks\Internals\Task\ReminderTable;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Repository\ReminderRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceCalculator;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceRule;
use Bitrix\Tasks\V2\Internal\Service\Task\ReminderService;
use UnexpectedValueException;
use Bitrix\Tasks\V2\Internal\Traits\TimestampTrait;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderLifecycleStateChangedException;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceEndType;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrencePauseReason;

final class ReminderLifecycleService
{
	use TimestampTrait;

	private const MAX_LIFECYCLE_ATTEMPTS = 3;

	public function __construct(
		private readonly ReminderRepositoryInterface $reminderRepository,
		private readonly ReminderService $reminderService,
		private readonly RecurrenceCalculator $recurrenceCalculator,
	)
	{
	}

	public function onTaskUpdate(
		Task $before,
		Task $after,
		?int $changedAt = null,
		bool $manageTransaction = true,
	): void
	{
		$changedAt ??= time();
		if ($after->status === Task\Status::Completed && $before->status !== Task\Status::Completed)
		{
			$this->complete($after->getId(), $before->deadlineTs, $changedAt, $manageTransaction);

			return;
		}

		if ($before->status === Task\Status::Completed && $after->status !== Task\Status::Completed)
		{
			$this->resume(
				$after->getId(),
				$after->deadlineTs,
				$changedAt,
				manageTransaction: $manageTransaction,
			);

			return;
		}

		if ($before->deadlineTs === $after->deadlineTs || $after->status === Task\Status::Completed)
		{
			return;
		}

		if (!$after->deadlineTs)
		{
			$this->pauseWithoutDeadline(
				$after->getId(),
				$before->deadlineTs,
				$changedAt,
				$manageTransaction,
			);

			return;
		}

		if ($before->deadlineTs && $after->deadlineTs)
		{
			$this->reminderService->recalculateDeadlineRemindersByTaskId($after->getId());
		}

		$this->resume(
			$after->getId(),
			$after->deadlineTs,
			$changedAt,
			taskDeadlineOnly: true,
			previousDeadlineTs: $before->deadlineTs,
			manageTransaction: $manageTransaction,
		);
	}

	private function complete(
		int $taskId,
		?int $deadlineTs,
		int $completedAt,
		bool $manageTransaction,
	): void
	{
		$this->retryLifecycle(
			fn (): null => $this->completeAttempt(
				$taskId,
				$deadlineTs,
				$completedAt,
				$manageTransaction,
			),
			$manageTransaction,
		);
	}

	private function completeAttempt(
		int $taskId,
		?int $deadlineTs,
		int $completedAt,
		bool $manageTransaction,
	): null
	{
		$updates = [];
		$deleteExceptionIds = [];
		foreach ($this->seriesAggregates($taskId) as $aggregate)
		{
			$series = $aggregate['SERIES'];
			$rule = RecurrenceRule::fromSeries($series);
			$nextBaseSlotAt = $this->timestampOrNull($series['NEXT_BASE_SLOT_AT'] ?? null);
			[$rule, $nextBaseSlotAt, $deleted] = $this->reconcileBefore(
				$aggregate,
				$rule,
				$nextBaseSlotAt,
				$completedAt,
				$deadlineTs,
				consumeBaseSlots: true,
			);
			array_push($deleteExceptionIds, ...$deleted);
			$updates[] = [
				'id' => (int)$aggregate['ID'],
				'expectedVersion' => (int)$series['VERSION'],
				'series' => $rule->toSeries(
					(int)$aggregate['ID'],
					$nextBaseSlotAt,
					null,
					RecurrencePauseReason::Completed,
					(int)$series['VERSION'] + 1,
				),
			];
		}

		$this->applyLifecycle(
			$taskId,
			[
				ReminderTable::TYPE_COMMON,
				ReminderTable::TYPE_DEADLINE,
				ReminderTable::TYPE_RECURRING,
			],
			$updates,
			[],
			$deleteExceptionIds,
			$manageTransaction,
		);

		return null;
	}

	private function pauseWithoutDeadline(
		int $taskId,
		?int $previousDeadlineTs,
		int $removedAt,
		bool $manageTransaction,
	): void
	{
		$this->retryLifecycle(
			fn (): null => $this->pauseWithoutDeadlineAttempt(
				$taskId,
				$previousDeadlineTs,
				$removedAt,
				$manageTransaction,
			),
			$manageTransaction,
		);
	}

	private function pauseWithoutDeadlineAttempt(
		int $taskId,
		?int $previousDeadlineTs,
		int $removedAt,
		bool $manageTransaction,
	): null
	{
		$updates = [];
		$deleteExceptionIds = [];
		foreach ($this->seriesAggregates($taskId) as $aggregate)
		{
			$series = $aggregate['SERIES'];
			$rule = RecurrenceRule::fromSeries($series);
			if ($rule->endType !== RecurrenceEndType::TaskDeadline)
			{
				continue;
			}

			[$rule, , $deleted] = $this->reconcileBefore(
				$aggregate,
				$rule,
				$this->timestampOrNull($series['NEXT_BASE_SLOT_AT'] ?? null),
				$removedAt,
				$previousDeadlineTs,
				consumeBaseSlots: true,
			);
			array_push($deleteExceptionIds, ...$deleted);
			[$nextExecutionAt, $nextRemindTs] = $this->pendingExceptionTimes(
				$aggregate,
				$removedAt,
				$deleteExceptionIds,
			);
			$updates[] = [
				'id' => (int)$aggregate['ID'],
				'expectedVersion' => (int)$series['VERSION'],
				'series' => $rule->toSeries(
					(int)$aggregate['ID'],
					null,
					$nextExecutionAt,
					RecurrencePauseReason::NoDeadline,
					(int)$series['VERSION'] + 1,
				),
				'nextRemindTs' => $nextRemindTs,
			];
		}

		$this->applyLifecycle(
			$taskId,
			[ReminderTable::TYPE_DEADLINE],
			$updates,
			[],
			$deleteExceptionIds,
			$manageTransaction,
		);

		return null;
	}

	private function resume(
		int $taskId,
		?int $deadlineTs,
		int $resumedAt,
		bool $taskDeadlineOnly = false,
		?int $previousDeadlineTs = null,
		bool $manageTransaction = true,
	): void
	{
		$this->retryLifecycle(
			fn (): null => $this->resumeAttempt(
				$taskId,
				$deadlineTs,
				$resumedAt,
				$taskDeadlineOnly,
				$previousDeadlineTs,
				$manageTransaction,
			),
			$manageTransaction,
		);
	}

	private function resumeAttempt(
		int $taskId,
		?int $deadlineTs,
		int $resumedAt,
		bool $taskDeadlineOnly,
		?int $previousDeadlineTs,
		bool $manageTransaction,
	): null
	{
		$updates = [];
		$deleteIds = [];
		$deleteExceptionIds = [];
		foreach ($this->seriesAggregates($taskId) as $aggregate)
		{
			$series = $aggregate['SERIES'];
			$rule = RecurrenceRule::fromSeries($series);
			if ($taskDeadlineOnly && $rule->endType !== RecurrenceEndType::TaskDeadline)
			{
				continue;
			}

			$pauseReason = $series['PAUSE_REASON'] ?? null;
			$storedNextBaseSlotAt = $this->timestampOrNull($series['NEXT_BASE_SLOT_AT'] ?? null);
			$isPaused = in_array(
				$pauseReason,
				[SeriesTable::PAUSE_REASON_COMPLETED, SeriesTable::PAUSE_REASON_NO_DEADLINE],
				true,
			);
			if ($previousDeadlineTs !== null || $isPaused)
			{
				[$rule, , $deleted] = $this->reconcileBefore(
					$aggregate,
					$rule,
					$storedNextBaseSlotAt,
					$resumedAt,
					$previousDeadlineTs,
					consumeBaseSlots: $previousDeadlineTs !== null,
				);
				array_push($deleteExceptionIds, ...$deleted);
			}
			if ($rule->endType === RecurrenceEndType::TaskDeadline && !$deadlineTs)
			{
				[$nextExecutionAt, $nextRemindTs] = $this->pendingExceptionTimes(
					$aggregate,
					$resumedAt,
					$deleteExceptionIds,
				);
				$updates[] = [
					'id' => (int)$aggregate['ID'],
					'expectedVersion' => (int)$series['VERSION'],
					'series' => $rule->toSeries(
						(int)$aggregate['ID'],
						null,
						$nextExecutionAt,
						RecurrencePauseReason::NoDeadline,
						(int)$series['VERSION'] + 1,
					),
					'nextRemindTs' => $nextRemindTs,
				];

				continue;
			}

			$nextBase = $this->recurrenceCalculator->firstOccurrenceAfter($rule, $resumedAt - 1, $deadlineTs);
			[$exceptionWorkAt, $exceptionDeliverAt] = $this->pendingExceptionTimes(
				$aggregate,
				$resumedAt,
				$deleteExceptionIds,
			);
			$nextExecutionAt = $this->minTimestamp($nextBase?->originalTs, $exceptionWorkAt);
			$nextOccurrence = $this->recurrenceCalculator->nextOccurrence(
				$rule,
				$nextBase?->originalTs,
				$this->remainingExceptions($aggregate, $deleteExceptionIds),
				$deadlineTs,
			);

			if ($nextExecutionAt === null && $nextOccurrence === null)
			{
				if ($rule->endType === RecurrenceEndType::TaskDeadline)
				{
					$updates[] = [
						'id' => (int)$aggregate['ID'],
						'expectedVersion' => (int)$series['VERSION'],
						'series' => $rule->toSeries(
							(int)$aggregate['ID'],
							null,
							null,
							RecurrencePauseReason::DeadlineBoundary,
							(int)$series['VERSION'] + 1,
						),
					];
				}
				else
				{
					$deleteIds[] = [
						'id' => (int)$aggregate['ID'],
						'expectedVersion' => (int)$series['VERSION'],
					];
				}

				continue;
			}

			$updates[] = [
				'id' => (int)$aggregate['ID'],
				'expectedVersion' => (int)$series['VERSION'],
				'series' => $rule->toSeries(
					(int)$aggregate['ID'],
					$nextBase?->originalTs,
					$nextExecutionAt,
					null,
					(int)$series['VERSION'] + 1,
				),
				'nextRemindTs' => $nextOccurrence?->effectiveTs ?? $exceptionDeliverAt,
			];
		}

		$this->applyLifecycle(
			$taskId,
			[],
			$updates,
			$deleteIds,
			$deleteExceptionIds,
			$manageTransaction,
		);

		return null;
	}

	private function applyLifecycle(
		int $taskId,
		array $deleteTypes,
		array $seriesUpdates,
		array $deleteReminderIds,
		array $deleteExceptionIds,
		bool $manageTransaction,
	): void
	{
		if ($manageTransaction)
		{
			$this->reminderRepository->applyLifecycle(
				$taskId,
				$deleteTypes,
				$seriesUpdates,
				$deleteReminderIds,
				$deleteExceptionIds,
			);

			return;
		}

		$this->reminderRepository->applyLifecycle(
			$taskId,
			$deleteTypes,
			$seriesUpdates,
			$deleteReminderIds,
			$deleteExceptionIds,
			false,
		);
	}

	private function retryLifecycle(callable $operation, bool $retry): void
	{
		$maxAttempts = $retry ? self::MAX_LIFECYCLE_ATTEMPTS : 1;
		for ($attempt = 1; $attempt <= $maxAttempts; $attempt++)
		{
			try
			{
				$operation();

				return;
			}
			catch (ReminderLifecycleStateChangedException $exception)
			{
				if ($attempt === $maxAttempts)
				{
					throw $exception;
				}
			}
		}
	}

	private function seriesAggregates(int $taskId): array
	{
		$series = [];
		foreach ($this->reminderRepository->getAggregatesByTaskId($taskId) as $aggregate)
		{
			if (($aggregate['TYPE'] ?? null) !== ReminderTable::TYPE_SERIES)
			{
				continue;
			}
			if (!is_array($aggregate['SERIES'] ?? null))
			{
				throw new UnexpectedValueException('Reminder series aggregate is inconsistent');
			}
			$series[] = $aggregate;
		}

		return $series;
	}

	private function pendingExceptionTimes(array $aggregate, int $after, array $deletedIds = []): array
	{
		$workAt = null;
		$deliverAt = null;
		foreach ((array)($aggregate['EXCEPTIONS'] ?? []) as $exception)
		{
			if (in_array((int)($exception['ID'] ?? 0), $deletedIds, true))
			{
				continue;
			}
			$originalAt = $this->timestampOrNull($exception['ORIGINAL_SLOT_AT'] ?? null);
			$effectiveAt = $this->timestampOrNull($exception['EFFECTIVE_AT'] ?? null);
			$action = $exception['ACTION'] ?? null;
			if ($action === ExceptionTable::ACTION_OVERRIDE && $effectiveAt !== null && $effectiveAt >= $after)
			{
				$workAt = $this->minTimestamp($workAt, $effectiveAt);
				$deliverAt = $this->minTimestamp($deliverAt, $effectiveAt);
			}
			elseif (
				in_array($action, [ExceptionTable::ACTION_SKIP, ExceptionTable::ACTION_EARLY_DELIVERED], true)
				&& $originalAt !== null
				&& $originalAt >= $after
			)
			{
				$workAt = $this->minTimestamp($workAt, $originalAt);
			}
		}

		return [$workAt, $deliverAt];
	}

	private function reconcileBefore(
		array $aggregate,
		RecurrenceRule $rule,
		?int $nextBaseSlotAt,
		int $changedAt,
		?int $deadlineTs,
		bool $consumeBaseSlots,
	): array
	{
		$range = ['first' => null, 'last' => null, 'count' => 0];
		if ($consumeBaseSlots && $nextBaseSlotAt !== null && $nextBaseSlotAt < $changedAt)
		{
			$range = $this->recurrenceCalculator->ordinalRange(
				$rule,
				$nextBaseSlotAt,
				$changedAt - 1,
				$deadlineTs,
			);
			$rule = $rule->withConsumedCount($rule->consumedCount + $range['count']);
		}

		$deleteExceptionIds = [];
		foreach ((array)($aggregate['EXCEPTIONS'] ?? []) as $exception)
		{
			$originalAt = $this->timestampOrNull($exception['ORIGINAL_SLOT_AT'] ?? null);
			$effectiveAt = $this->timestampOrNull($exception['EFFECTIVE_AT'] ?? null);
			$action = $exception['ACTION'] ?? null;
			$isBeforeBoundary = $originalAt !== null && $originalAt < $changedAt;
			if ($consumeBaseSlots && $range['count'] > 0 && $isBeforeBoundary)
			{
				$ordinal = $this->recurrenceCalculator->lastOrdinalAtOrBefore($rule, $originalAt);
				$isBeforeBoundary = $ordinal >= (int)$range['first'] && $ordinal <= (int)$range['last'];
			}

			if (
				$isBeforeBoundary
				&& in_array($action, [ExceptionTable::ACTION_SKIP, ExceptionTable::ACTION_EARLY_DELIVERED], true)
			)
			{
				$deleteExceptionIds[] = (int)$exception['ID'];
			}
			elseif (
				$action === ExceptionTable::ACTION_OVERRIDE
				&& $effectiveAt !== null
				&& $effectiveAt < $changedAt
			)
			{
				$deleteExceptionIds[] = (int)$exception['ID'];
			}
		}

		$next = $this->recurrenceCalculator->firstOccurrenceAfter($rule, $changedAt - 1, $deadlineTs);

		return [$rule, $next?->originalTs, $deleteExceptionIds];
	}

	private function remainingExceptions(array $aggregate, array $deletedIds): array
	{
		return array_values(array_filter(
			(array)($aggregate['EXCEPTIONS'] ?? []),
			static fn (array $exception): bool => !in_array((int)($exception['ID'] ?? 0), $deletedIds, true),
		));
	}
}
