<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder\Dispatch;

use Bitrix\Tasks\Internals\Task\Reminder\ExceptionTable;
use Bitrix\Tasks\Internals\Task\Reminder\SeriesTable;
use Bitrix\Tasks\Internals\Task\ReminderTable;
use Bitrix\Tasks\V2\Internal\Access\Service\TaskRightService;
use Bitrix\Tasks\V2\Internal\Access\Task\ActionDictionary;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Entity\UserCollection;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderLifecycleStateChangedException;
use Bitrix\Tasks\V2\Internal\Repository\ReminderReadRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\UserRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceRule;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderLifecycleService;
use Bitrix\Tasks\V2\Internal\Service\Task\ReminderService;
use Throwable;
use Bitrix\Tasks\V2\Internal\Traits\TimestampTrait;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderDispatchStateChangedException;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceEndType;

final class ReminderDispatchService
{
	use TimestampTrait;

	public const BATCH_LIMIT = 100;

	private const PER_STREAM_LIMIT = 100;
	private const HYDRATION_ISOLATION_ATTEMPT_LIMIT = 16;

	public function __construct(
		private readonly ReminderDispatchRepository $repository,
		private readonly ReminderReadRepositoryInterface $reminderReadRepository,
		private readonly UserRepositoryInterface $userRepository,
		private readonly TaskRightService $taskRightService,
		private readonly ReminderService $reminderService,
		private readonly ReminderLifecycleService $lifecycleService,
		private readonly OverdueOccurrenceSelector $overdueSelector,
		private readonly ReminderDispatchLogger $logger,
	)
	{
	}

	public function run(?int $now = null): array
	{
		$now ??= time();
		$startedAt = hrtime(true);
		$runId = $this->logger->createRunId();
		$candidates = $this->repository->findDueCandidates($now, self::PER_STREAM_LIMIT, self::BATCH_LIMIT);
		$oldest = empty($candidates) ? $now : min(array_column($candidates, 'effectiveTs'));
		$queueDelay = max(0, $now - $oldest);
		$counters = $this->initialCounters($candidates);
		$totalSuppressedSlots = 0;

		try
		{
			$candidates = $this->hydrateCandidates($candidates, $now);
		}
		catch (Throwable $throwable)
		{
			$this->logger->logSystemError($runId, 'batch:hydrate', $throwable);
			$remainingAttempts = self::HYDRATION_ISOLATION_ATTEMPT_LIMIT;
			$candidates = $this->splitHydrationFailures(
				$candidates,
				$now,
				$runId,
				$counters,
				$remainingAttempts,
				$throwable,
			);
		}
		foreach ($candidates as &$candidate)
		{
			if (($candidate['preparationFailed'] ?? false) === true)
			{
				continue;
			}

			try
			{
				$candidate = $this->prepareCandidate($candidate, $now);
			}
			catch (Throwable $throwable)
			{
				$technicalKey = $this->technicalKey($candidate);
				$this->logger->logSystemError($runId, $technicalKey, $throwable);
				$counters['system_error']++;
				$candidate['preparationFailed'] = true;
			}
		}
		unset($candidate);
		try
		{
			$candidates = $this->prepareDeliveryBatch($candidates);
		}
		catch (Throwable $throwable)
		{
			// every candidate then prepares its own recipients, so a broken one fails alone
			$this->logger->logSystemError($runId, 'batch:recipients', $throwable);
		}

		foreach ($candidates as $candidate)
		{
			if (($candidate['preparationFailed'] ?? false) === true)
			{
				continue;
			}

			$suppressedSlots = 0;
			try
			{
				[$outcome, $suppressedSlots, $extraCounters] = $this->processCandidate($candidate, $now, $runId);
				$counters[$outcome] = ($counters[$outcome] ?? 0) + 1;
				foreach ((array)$extraCounters as $counter => $delta)
				{
					$counters[$counter] = ($counters[$counter] ?? 0) + $delta;
				}
			}
			catch (Throwable $throwable)
			{
				$outcome = 'system_error';
				$counters['system_error']++;
				$this->logger->logSystemError($runId, $this->technicalKey($candidate), $throwable);
			}

			$totalSuppressedSlots += $suppressedSlots;
		}

		$counters['processed'] = count($candidates);
		$counters['suppressed_overdue_slots'] = $totalSuppressedSlots;
		$this->logger->logRunFinished(
			$runId,
			$counters,
			$this->millisecondsSince($startedAt),
			$queueDelay,
		);

		return $counters;
	}

	private function processCandidate(array $candidate, int $now, string $runId): array
	{
		if (!($candidate['current'] ?? false))
		{
			return ['stale', 0, null];
		}

		$root = $candidate['root'] ?? null;
		if ($root === null)
		{
			return ['stale', 0, null];
		}
		$task = $candidate['task'] ?? null;
		if ($task === null)
		{
			return [
				$this->deleteCandidateIfCurrent($candidate, null) ? 'task_missing' : 'stale',
				0,
				null,
			];
		}

		if ($task->status === Task\Status::Completed)
		{
			$isReconciled = $this->runWithCurrentTask(
				$task,
				fn () => $this->lifecycleService->onTaskUpdate(
					$task->cloneWith(['status' => Task\Status::Pending]),
					$task,
					$now,
					manageTransaction: false,
				),
			);

			return [$isReconciled ? 'task_completed' : 'stale', 0, null];
		}
		$ownerOutcome = $candidate['ownerOutcome'] ?? null;
		if ($ownerOutcome !== null)
		{
			$ownerOutcome = $this->getCurrentOwnerOutcome(
				$task,
				(int)$root['USER_ID'],
			);
			if ($ownerOutcome === null)
			{
				return ['stale', 0, null];
			}

			return [
				$this->deleteCandidateIfCurrent(
					$candidate,
					$task,
					(int)$root['USER_ID'],
				) ? $ownerOutcome : 'stale',
				0,
				null,
			];
		}

		$candidate['preparedTask'] = $task;
		if ($candidate['type'] !== ReminderTable::TYPE_SERIES)
		{
			return $this->processCompatible($candidate, $task, $now);
		}

		return $this->processSeries($candidate, $task, $now, $runId);
	}

	private function deleteCandidateIfCurrent(
		array $candidate,
		?Task $task,
		?int $ownerIdToRecheck = null,
	): bool
	{
		$root = $candidate['root'] ?? null;
		$reminder = $candidate['reminder'] ?? null;
		if (!is_array($root))
		{
			return false;
		}

		try
		{
			if ($candidate['type'] === ReminderTable::TYPE_SERIES)
			{
				$series = $candidate['series'] ?? null;
				if (!is_array($series))
				{
					return false;
				}
				return $this->repository->transaction(function () use (
					$candidate,
					$ownerIdToRecheck,
					$root,
					$series,
					$task,
				): bool {
					if ($task !== null)
					{
						$this->repository->lockTaskIfCurrent($task);
						if (
							$ownerIdToRecheck !== null
							&& $this->getCurrentOwnerOutcome($task, $ownerIdToRecheck) === null
						)
						{
							return false;
						}
					}
					$this->repository->deleteSeriesIfCurrent(
						(int)$candidate['id'],
						(int)$series['VERSION'],
						$task,
						(int)$root['TASK_ID'],
					);

					return true;
				});
			}
			if (!$reminder instanceof Reminder)
			{
				return false;
			}

			return $this->repository->transaction(function () use (
				$candidate,
				$ownerIdToRecheck,
				$reminder,
				$root,
				$task,
			): bool {
				if ($task !== null)
				{
					$this->repository->lockTaskIfCurrent($task);
					if (
						$ownerIdToRecheck !== null
						&& $this->getCurrentOwnerOutcome($task, $ownerIdToRecheck) === null
					)
					{
						return false;
					}
				}

				return $this->repository->deleteCompatibleIfCurrent(
					$candidate,
					$root,
					$reminder,
					$task,
				);
			});
		}
		catch (ReminderDispatchStateChangedException | ReminderLifecycleStateChangedException)
		{
			return false;
		}
	}

	private function processCompatible(array $candidate, Task $task, int $now): array
	{
		$reminder = $candidate['reminder'] ?? null;
		if (
			!$reminder instanceof Reminder
			|| !$this->reminderMatchesRoot($reminder, $candidate['root'], $task)
		)
		{
			return ['stale', 0, null];
		}
		// a deadline reminder without an interval comes from the old API and fires at its own date
		if ($candidate['type'] === ReminderTable::TYPE_DEADLINE && $reminder->before !== null)
		{
			$expectedRemindTs = $task->deadlineTs === null
				? null
				: $task->deadlineTs - $reminder->before;
			if ($expectedRemindTs !== (int)$candidate['effectiveTs'])
			{
				try
				{
					$this->repository->transaction(function () use (
						$candidate,
						$expectedRemindTs,
						$reminder,
						$task,
					): void {
						$this->repository->lockTaskIfCurrent($task);
						if ($expectedRemindTs === null)
						{
							$this->repository->deleteCompatibleIfCurrent(
								$candidate,
								$candidate['root'],
								$reminder,
								$task,
							);

							return;
						}

						$this->repository->rescheduleDeadlineIfCurrent(
							$candidate,
							$expectedRemindTs,
							$candidate['root'],
							$reminder,
							$task,
						);
					});
				}
				catch (ReminderDispatchStateChangedException)
				{
				}

				return ['stale', 0, null];
			}
		}
		$nextLegacyRemindTs = $candidate['type'] === ReminderTable::TYPE_RECURRING
			? $this->reminderService->calculateNextLegacyRemindTs($reminder)
			: null;

		$recipients = $this->getDeliveryRecipients($candidate, $reminder, $task);
		$outcome = $this->deliveryOutcome($this->reminderService->sendPrepared($reminder, $task, $recipients));
		// the delivered occurrence is settled by its own identity only: a changed task must not resend it
		$isFinalized = $this->repository->transaction(
			fn (): bool => $candidate['type'] === ReminderTable::TYPE_RECURRING
				? $this->repository->advanceLegacyIfCurrent($candidate, (int)$nextLegacyRemindTs)
				: $this->repository->deleteCompatibleIfCurrent($candidate),
		);

		return [$outcome, 0, $isFinalized ? null : ['finalization_skipped' => 1]];
	}

	private function processSeries(array $candidate, Task $task, int $now, string $runId): array
	{
		$series = $candidate['series'] ?? null;
		if ($series === null)
		{
			return ['integrity_error', 0, null];
		}
		$reminder = $candidate['reminder'] ?? null;
		if (
			!$reminder instanceof Reminder
			|| !$this->reminderMatchesRoot($reminder, $candidate['root'], $task)
		)
		{
			return ['stale', 0, null];
		}

		$lifecycleOutcome = $this->reconcileLifecycle($task, $series, $candidate['exceptions'] ?? [], $now);
		if ($lifecycleOutcome !== null)
		{
			return [$lifecycleOutcome, 0, null];
		}

		$plan = isset($candidate['plan'])
			&& (int)($candidate['preparedVersion'] ?? -1) === (int)$series['VERSION']
			&& ($candidate['preparedDeadlineTs'] ?? null) === $task->deadlineTs
			&& ($candidate['preparedExceptions'] ?? null) === ($candidate['exceptions'] ?? [])
			? $candidate['plan']
			: $this->overdueSelector->buildPlan(
				(int)$candidate['id'],
				$series,
				$now,
				$task->deadlineTs,
				$candidate['exceptions'] ?? [],
			);
		$plan['expectedExceptions'] = $candidate['exceptions'] ?? [];
		$deliveryCandidate = $plan['deliveryCandidate'];
		$outcome = 'no_delivery';
		$extraCounters = [];
		if ($plan['dueEarlyDeliveredCount'] > 0)
		{
			$extraCounters['early_delivered_settled'] = (int)$plan['dueEarlyDeliveredCount'];
		}
		if ($deliveryCandidate !== null)
		{
			$reminder = $this->withDeliveryCandidate($reminder, $deliveryCandidate);
			$recipients = $this->getDeliveryRecipients($candidate, $reminder, $task);
			$outcome = $this->deliveryOutcome($this->reminderService->sendPrepared($reminder, $task, $recipients));
			if (
				$deliveryCandidate['kind'] === 'override'
				&& $deliveryCandidate['originalTs'] > $now
				&& $outcome === 'sent'
			)
			{
				$extraCounters['early_delivery_sent'] = 1;
			}
		}

		$state = $this->finalizeSeries($plan, $task, $now, $outcome);
		if ($state === null)
		{
			unset($extraCounters['early_delivered_settled']);
			$extraCounters['finalization_skipped'] = 1;

			return [$outcome, 0, $extraCounters];
		}

		$recoveredFrom = $plan['lostAnchorAt'] ?? $state['staleCursorAt'];
		if ($recoveredFrom !== null)
		{
			$extraCounters['series_cursor_recovered'] = 1;
			$this->logger->logSeriesCursorRecovered(
				$runId,
				(int)$plan['reminderId'],
				$recoveredFrom,
				$state['nextBaseSlotAt'],
			);
		}

		return [$outcome, (int)$plan['suppressedBaseCount'], $extraCounters];
	}

	/**
	 * Settles the processed slots by the series version alone: a concurrent change of the task does not keep
	 * a delivered occurrence due. Only a series bounded by the task deadline reads the deadline again,
	 * under the task lock, because its next slot depends on it.
	 */
	private function finalizeSeries(array $plan, Task $task, int $now, string $outcome): ?array
	{
		try
		{
			return $this->repository->transaction(function () use ($plan, $task, $now, $outcome): array {
				$deadlineTs = $plan['rule']->endType === RecurrenceEndType::TaskDeadline
					? $this->repository->lockTaskDeadline($task->getId())
					: $task->deadlineTs;
				$state = $this->nextSeriesState($plan, $deadlineTs, $now, $outcome);
				$this->writeSeriesState($plan, $state, $now);

				return $state;
			});
		}
		catch (ReminderDispatchStateChangedException)
		{
			return null;
		}
	}

	private function nextSeriesState(array $plan, ?int $deadlineTs, int $now, string $outcome): array
	{
		$selectedOverrideId = ($plan['deliveryCandidate']['kind'] ?? null) === 'override'
			? (int)$plan['deliveryCandidate']['exceptionId']
			: null;
		$nextBaseSlotAt = $plan['nextBaseSlotAt'];
		$staleCursorAt = null;
		if ($nextBaseSlotAt !== null && $nextBaseSlotAt <= $now)
		{
			// a cursor left in the past would select the series on every run without any progress
			$staleCursorAt = $nextBaseSlotAt;
			$nextBaseSlotAt = $this->overdueSelector->getFirstBaseAfter($plan['rule'], $now, $deadlineTs);
		}
		$pauseReason = null;
		if ($plan['rule']->endType === RecurrenceEndType::TaskDeadline)
		{
			if ($deadlineTs === null)
			{
				$nextBaseSlotAt = null;
				$pauseReason = SeriesTable::PAUSE_REASON_NO_DEADLINE;
			}
			elseif ($nextBaseSlotAt === null || $nextBaseSlotAt > $deadlineTs)
			{
				$nextBaseSlotAt = null;
				$pauseReason = SeriesTable::PAUSE_REASON_DEADLINE_BOUNDARY;
			}
		}
		$preserveFutureOverrides = $plan['rule']->endType === RecurrenceEndType::TaskDeadline
			&& $nextBaseSlotAt === null;
		$selectedOverrideSent = $selectedOverrideId !== null && $outcome === 'sent';
		$projectedExceptions = $this->projectSettledExceptions(
			$plan['expectedExceptions'],
			$now,
			$nextBaseSlotAt,
			$selectedOverrideId,
			$selectedOverrideSent,
			$preserveFutureOverrides,
		);

		return [
			'nextBaseSlotAt' => $nextBaseSlotAt,
			'nextExecutionAt' => $this->minTimestamp(
				$nextBaseSlotAt,
				$this->getNextExceptionWorkAt($projectedExceptions),
			),
			'nextOccurrenceAt' => $this->overdueSelector->getNextOccurrenceAt(
				(int)$plan['reminderId'],
				$plan['rule'],
				$nextBaseSlotAt,
				$deadlineTs,
				$projectedExceptions,
			),
			'pauseReason' => $pauseReason,
			'preserveFutureOverrides' => $preserveFutureOverrides,
			'selectedOverrideId' => $selectedOverrideId,
			'selectedOverrideSent' => $selectedOverrideSent,
			'staleCursorAt' => $staleCursorAt,
		];
	}

	private function writeSeriesState(array $plan, array $state, int $now): void
	{
		$reminderId = (int)$plan['reminderId'];
		$expectedVersion = (int)$plan['expectedVersion'];
		if ($state['nextExecutionAt'] === null && $state['nextOccurrenceAt'] === null)
		{
			if ($plan['rule']->endType !== RecurrenceEndType::TaskDeadline)
			{
				$this->repository->deleteSeriesIfCurrent($reminderId, $expectedVersion);

				return;
			}

			$this->repository->updateSeriesState(
				$reminderId,
				$expectedVersion,
				(int)$plan['consumedCount'],
				null,
				null,
				null,
				$state['pauseReason'] ?? SeriesTable::PAUSE_REASON_DEADLINE_BOUNDARY,
			);
		}
		else
		{
			$this->repository->updateSeriesState(
				$reminderId,
				$expectedVersion,
				(int)$plan['consumedCount'],
				$state['nextBaseSlotAt'],
				$state['nextExecutionAt'],
				$state['nextOccurrenceAt'],
				$state['pauseReason'],
			);
		}
		$this->repository->settleExceptions(
			$reminderId,
			$now,
			$state['nextBaseSlotAt'],
			$state['selectedOverrideId'],
			$state['selectedOverrideSent'],
			$state['preserveFutureOverrides'],
		);
	}

	private function projectSettledExceptions(
		array $exceptions,
		int $now,
		?int $nextBaseSlotAt,
		?int $selectedOverrideId,
		bool $selectedOverrideSent,
		bool $preserveFutureOverrides = false,
	): array
	{
		$projected = [];
		foreach ($exceptions as $exception)
		{
			$action = $exception['ACTION'] ?? null;
			$originalTs = (int)($exception['ORIGINAL_SLOT_AT'] ?? 0);
			$effectiveTs = (int)($exception['EFFECTIVE_AT'] ?? 0);
			if (
				in_array(
					$action,
					[ExceptionTable::ACTION_SKIP, ExceptionTable::ACTION_EARLY_DELIVERED],
					true,
				)
				&& $originalTs <= $now
			)
			{
				continue;
			}
			if (
				$action === ExceptionTable::ACTION_OVERRIDE
				&& $effectiveTs <= $now
				&& ($nextBaseSlotAt === null || $originalTs < $nextBaseSlotAt)
			)
			{
				if ($preserveFutureOverrides && $originalTs > $now)
				{
					$exception['ACTION'] = (
						$selectedOverrideSent
						&& (int)($exception['ID'] ?? 0) === $selectedOverrideId
					)
						? ExceptionTable::ACTION_EARLY_DELIVERED
						: ExceptionTable::ACTION_SKIP;
					$exception['TRANSPORT'] = null;
					$exception['RECIPIENTS'] = [];
					$projected[] = $exception;
				}

				continue;
			}
			if (
				$nextBaseSlotAt !== null
				&& $action === ExceptionTable::ACTION_OVERRIDE
				&& $effectiveTs <= $now
				&& $originalTs >= $nextBaseSlotAt
			)
			{
				$exception['ACTION'] = (
					$selectedOverrideSent
					&& (int)($exception['ID'] ?? 0) === $selectedOverrideId
				)
					? ExceptionTable::ACTION_EARLY_DELIVERED
					: ExceptionTable::ACTION_SKIP;
				$exception['TRANSPORT'] = null;
				$exception['RECIPIENTS'] = [];
			}

			$projected[] = $exception;
		}

		return $projected;
	}

	private function getNextExceptionWorkAt(array $exceptions): ?int
	{
		$timestamps = [];
		foreach ($exceptions as $exception)
		{
			$timestamp = ($exception['ACTION'] ?? null) === ExceptionTable::ACTION_OVERRIDE
				? (int)($exception['EFFECTIVE_AT'] ?? 0)
				: (int)($exception['ORIGINAL_SLOT_AT'] ?? 0);
			if ($timestamp > 0)
			{
				$timestamps[] = $timestamp;
			}
		}

		return empty($timestamps) ? null : min($timestamps);
	}

	private function reconcileLifecycle(Task $task, array $series, array $exceptions, int $now): ?string
	{
		$pauseReason = $series['PAUSE_REASON'] ?? null;
		if ($pauseReason === SeriesTable::PAUSE_REASON_COMPLETED)
		{
			return $this->runWithCurrentTask(
				$task,
				fn () => $this->lifecycleService->onTaskUpdate(
					$task->cloneWith(['status' => Task\Status::Completed]),
					$task,
					$now,
					manageTransaction: false,
				),
			)
				? 'lifecycle_reconciled'
				: 'stale';
		}
		if (($series['END_TYPE'] ?? null) !== SeriesTable::END_TASK_DEADLINE)
		{
			return null;
		}
		if ($task->deadlineTs === null && $pauseReason !== SeriesTable::PAUSE_REASON_NO_DEADLINE)
		{
			return $this->runWithCurrentTask(
				$task,
				fn () => $this->pauseWithoutDeadline($series, $exceptions, $task),
			)
				? 'lifecycle_reconciled'
				: 'stale';
		}
		if ($task->deadlineTs !== null && $pauseReason === SeriesTable::PAUSE_REASON_NO_DEADLINE)
		{
			return $this->runWithCurrentTask(
				$task,
				fn () => $this->lifecycleService->onTaskUpdate(
					$task->cloneWith(['deadlineTs' => null]),
					$task,
					$now,
					manageTransaction: false,
				),
			)
				? 'lifecycle_reconciled'
				: 'stale';
		}
		if ($task->deadlineTs !== null && $pauseReason === SeriesTable::PAUSE_REASON_DEADLINE_BOUNDARY)
		{
			$rule = RecurrenceRule::fromSeries($series);
			if ($this->overdueSelector->getFirstBaseAfter($rule, $now - 1, $task->deadlineTs) === null)
			{
				return null;
			}

			return $this->runWithCurrentTask(
				$task,
				fn () => $this->resumeFromBoundary($series, $task, $now, $exceptions),
			)
				? 'lifecycle_reconciled'
				: 'stale';
		}

		return null;
	}

	private function runWithCurrentTask(Task $task, callable $operation): bool
	{
		try
		{
			$this->repository->transaction(function () use ($task, $operation): void {
				$this->repository->lockTaskIfCurrent($task);
				$operation();
			});
		}
		catch (ReminderDispatchStateChangedException)
		{
			return false;
		}

		return true;
	}

	private function pauseWithoutDeadline(array $series, array $exceptions, Task $task): void
	{
		$reminderId = (int)$series['REMINDER_ID'];
		$rule = RecurrenceRule::fromSeries($series);
		$nextExceptionWorkAt = $this->getNextExceptionWorkAt($exceptions);
		$nextOccurrenceAt = $this->overdueSelector->getNextOccurrenceAt(
			$reminderId,
			$rule,
			null,
			null,
			$exceptions,
		);
		$expectedVersion = (int)$series['VERSION'];
		$this->repository->updateSeriesState(
			$reminderId,
			$expectedVersion,
			(int)$series['CONSUMED_COUNT'],
			null,
			$nextExceptionWorkAt,
			$nextOccurrenceAt,
			SeriesTable::PAUSE_REASON_NO_DEADLINE,
			$task,
		);
	}

	private function resumeFromBoundary(
		array $series,
		Task $task,
		int $now,
		array $exceptions,
	): void
	{
		$reminderId = (int)$series['REMINDER_ID'];
		$rule = RecurrenceRule::fromSeries($series);
		$deadlineTs = $task->deadlineTs;
		if ($deadlineTs === null)
		{
			return;
		}
		$nextBaseSlotAt = $this->overdueSelector->getFirstBaseAfter($rule, $now - 1, $deadlineTs);
		$nextExceptionWorkAt = $this->getNextExceptionWorkAt($exceptions);
		$nextExecutionAt = $this->minTimestamp($nextBaseSlotAt, $nextExceptionWorkAt);
		$nextOccurrenceAt = $this->overdueSelector->getNextOccurrenceAt(
			$reminderId,
			$rule,
			$nextBaseSlotAt,
			$deadlineTs,
			$exceptions,
		);
		$expectedVersion = (int)$series['VERSION'];
		$this->repository->updateSeriesState(
			$reminderId,
			$expectedVersion,
			(int)$series['CONSUMED_COUNT'],
			$nextBaseSlotAt,
			$nextExecutionAt,
			$nextOccurrenceAt,
			$nextExecutionAt === null && $nextOccurrenceAt === null
				? SeriesTable::PAUSE_REASON_DEADLINE_BOUNDARY
				: null,
			$task,
		);
	}

	private function withDeliveryCandidate(Reminder $reminder, array $candidate): Reminder
	{
		if ($candidate['kind'] !== 'override')
		{
			return $reminder->cloneWith(['nextRemindTs' => (int)$candidate['effectiveTs']]);
		}

		$recipientRoles = array_key_exists('recipients', $candidate)
			? (array)$candidate['recipients']
			: $this->repository->getExceptionRecipients((int)$candidate['exceptionId']);
		$recipients = array_values(array_filter(array_map(
			static fn (string $role): ?Reminder\Recipient => match ($role)
			{
				ReminderTable::RECIPIENT_TYPE_RESPONSIBLE => Reminder\Recipient::Responsible,
				ReminderTable::RECIPIENT_TYPE_ORIGINATOR => Reminder\Recipient::Creator,
				ReminderTable::RECIPIENT_TYPE_ACCOMPLICE => Reminder\Recipient::Accomplice,
				ReminderTable::RECIPIENT_TYPE_SELF => Reminder\Recipient::Myself,
				default => null,
			},
			$recipientRoles,
		)));
		$remindVia = match ($candidate['transport'])
		{
			ReminderTable::TRANSPORT_EMAIL => Reminder\RemindVia::Email,
			ReminderTable::TRANSPORT_JABBER => Reminder\RemindVia::Notification,
			default => $reminder->remindVia,
		};

		return $reminder->cloneWith([
			'nextRemindTs' => (int)$candidate['effectiveTs'],
			'recipients' => empty($recipients) ? $reminder->recipients : $recipients,
			'remindVia' => $remindVia,
		]);
	}

	private function deliveryOutcome(\Bitrix\Main\Result $result): string
	{
		if ($result->isSuccess())
		{
			return 'sent';
		}

		foreach ($result->getErrors() as $error)
		{
			if (str_contains(mb_strtolower($error->getMessage()), 'recipient'))
			{
				return 'no_recipients';
			}
		}

		return 'channel_error';
	}

	private function initialCounters(array $candidates): array
	{
		$counters = [
			'selected' => count($candidates),
			'selected_common' => 0,
			'selected_deadline' => 0,
			'selected_legacy' => 0,
			'selected_series' => 0,
			'processed' => 0,
			'system_error' => 0,
			'full_batch' => count($candidates) === self::BATCH_LIMIT ? 1 : 0,
		];
		foreach ($candidates as $candidate)
		{
			$key = 'selected_' . $this->kind((string)$candidate['type']);
			$counters[$key]++;
		}

		return $counters;
	}

	private function prepareCandidate(array $candidate, int $now): array
	{
		if ($candidate['type'] !== ReminderTable::TYPE_SERIES)
		{
			return $candidate;
		}

		$series = array_key_exists('series', $candidate)
			? $candidate['series']
			: $this->repository->getSeries((int)$candidate['id']);
		$root = array_key_exists('root', $candidate)
			? $candidate['root']
			: $this->repository->getRoot((int)$candidate['id']);
		$task = array_key_exists('task', $candidate)
			? $candidate['task']
			: ($root === null ? null : $this->repository->getTask((int)$root['TASK_ID']));
		if ($series === null || $task === null || $this->requiresLifecycleReconciliation($series, $task))
		{
			return $candidate;
		}

		$exceptions = $candidate['exceptions'] ?? [];
		$plan = $this->overdueSelector->buildPlan(
			(int)$candidate['id'],
			$series,
			$now,
			$task->deadlineTs,
			$exceptions,
		);
		$candidate['plan'] = $plan;
		$candidate['preparedVersion'] = (int)$series['VERSION'];
		$candidate['preparedDeadlineTs'] = $task->deadlineTs;
		$candidate['preparedExceptions'] = $exceptions;
		$candidate['technicalOriginalTs'] = $plan['deliveryCandidate']['originalTs']
			?? $this->timestampOrNull($series['NEXT_BASE_SLOT_AT'] ?? null)
			?? (int)$candidate['effectiveTs'];

		return $candidate;
	}

	private function hydrateCandidates(array $candidates, int $now): array
	{
		if (empty($candidates))
		{
			return [];
		}

		$candidates = $this->refreshOwnerOutcomes(
			$this->repository->hydrateCandidates($candidates, $now),
		);
		$reminders = [];
		foreach ($this->reminderReadRepository->getByIds(array_column($candidates, 'id')) as $reminder)
		{
			$reminders[$reminder->getId()] = $reminder;
		}
		foreach ($candidates as &$candidate)
		{
			$candidate['reminder'] = $reminders[(int)$candidate['id']] ?? null;
		}
		unset($candidate);

		return $candidates;
	}

	private function isolateHydrationFailures(
		array $candidates,
		int $now,
		string $runId,
		array &$counters,
		int &$remainingAttempts,
		Throwable $lastThrowable,
	): array
	{
		if ($remainingAttempts <= 0)
		{
			return $this->markHydrationFailures($candidates, $runId, $counters, $lastThrowable);
		}

		$remainingAttempts--;
		try
		{
			return $this->hydrateCandidates($candidates, $now);
		}
		catch (Throwable $throwable)
		{
			return $this->splitHydrationFailures(
				$candidates,
				$now,
				$runId,
				$counters,
				$remainingAttempts,
				$throwable,
			);
		}
	}

	private function splitHydrationFailures(
		array $candidates,
		int $now,
		string $runId,
		array &$counters,
		int &$remainingAttempts,
		Throwable $throwable,
	): array
	{
		if (count($candidates) === 1)
		{
			return $this->markHydrationFailures($candidates, $runId, $counters, $throwable);
		}

		$middle = intdiv(count($candidates), 2);

		return array_merge(
			$this->isolateHydrationFailures(
				array_slice($candidates, 0, $middle),
				$now,
				$runId,
				$counters,
				$remainingAttempts,
				$throwable,
			),
			$this->isolateHydrationFailures(
				array_slice($candidates, $middle),
				$now,
				$runId,
				$counters,
				$remainingAttempts,
				$throwable,
			),
		);
	}

	private function markHydrationFailures(
		array $candidates,
		string $runId,
		array &$counters,
		Throwable $throwable,
	): array
	{
		foreach ($candidates as &$candidate)
		{
			$this->logger->logSystemError($runId, $this->technicalKey($candidate), $throwable);
			$counters['system_error']++;
			$candidate['preparationFailed'] = true;
		}
		unset($candidate);

		return $candidates;
	}

	private function refreshOwnerOutcomes(array $candidates): array
	{
		$ownerIds = [];
		$ownerIdsByTaskId = [];
		foreach ($candidates as $candidate)
		{
			$root = $candidate['root'] ?? null;
			$task = $candidate['task'] ?? null;
			if (!is_array($root) || !$task instanceof Task)
			{
				continue;
			}

			$ownerId = (int)$root['USER_ID'];
			if ($ownerId > 0)
			{
				$ownerIds[$ownerId] = $ownerId;
				$ownerIdsByTaskId[$task->getId()][$ownerId] = $ownerId;
			}
		}

		$activeOwnerIds = [];
		if (!empty($ownerIds))
		{
			foreach ($this->userRepository->getActiveByIds(array_values($ownerIds)) as $owner)
			{
				$activeOwnerIds[$owner->getId()] = true;
			}
		}
		foreach ($ownerIdsByTaskId as &$taskOwnerIds)
		{
			$taskOwnerIds = array_values(array_intersect_key($taskOwnerIds, $activeOwnerIds));
		}
		unset($taskOwnerIds);
		$rights = $this->taskRightService->getUserRightBatchForTasks(
			ActionDictionary::TASK_ACTIONS['read'],
			$ownerIdsByTaskId,
		);

		foreach ($candidates as &$candidate)
		{
			$root = $candidate['root'] ?? null;
			$task = $candidate['task'] ?? null;
			if (is_array($root) && $task instanceof Task)
			{
				$ownerId = (int)$root['USER_ID'];
				$candidate['ownerOutcome'] = isset($activeOwnerIds[$ownerId])
					? (($rights[$task->getId()][$ownerId] ?? false) ? null : 'access_lost')
					: 'owner_inactive';
			}
		}
		unset($candidate);

		return $candidates;
	}

	private function getCurrentOwnerOutcome(Task $task, int $ownerId): ?string
	{
		if ($ownerId <= 0 || $this->userRepository->getActiveByIds([$ownerId])->findOneById($ownerId) === null)
		{
			return 'owner_inactive';
		}

		$rights = $this->taskRightService->getUserRightBatchForTasks(
			ActionDictionary::TASK_ACTIONS['read'],
			[$task->getId() => [$ownerId]],
		);

		return ($rights[$task->getId()][$ownerId] ?? false) ? null : 'access_lost';
	}

	private function prepareDeliveryBatch(array $candidates): array
	{
		$remindersById = [];
		$tasksById = [];
		foreach ($candidates as &$candidate)
		{
			if (($candidate['preparationFailed'] ?? false) === true)
			{
				continue;
			}
			if (
				!($candidate['current'] ?? false)
				|| ($candidate['ownerOutcome'] ?? null) !== null
			)
			{
				continue;
			}

			$reminder = $candidate['reminder'] ?? null;
			$task = $candidate['task'] ?? null;
			if (
				!$reminder instanceof Reminder
				|| !$task instanceof Task
				|| $task->status === Task\Status::Completed
			)
			{
				continue;
			}

			if ($candidate['type'] === ReminderTable::TYPE_SERIES)
			{
				$deliveryCandidate = $candidate['plan']['deliveryCandidate'] ?? null;
				if (!is_array($deliveryCandidate))
				{
					continue;
				}
				$reminder = $this->withDeliveryCandidate($reminder, $deliveryCandidate);
			}

			$reminderId = (int)$candidate['id'];
			$candidate['deliveryReminder'] = $reminder;
			$remindersById[$reminderId] = $reminder;
			$tasksById[$task->getId()] = $task;
		}
		unset($candidate);

		if (empty($remindersById))
		{
			return $candidates;
		}

		$recipientsByReminderId = $this->reminderService->prepareRecipientsBatch(
			$remindersById,
			$tasksById,
		);
		foreach ($candidates as &$candidate)
		{
			$reminderId = (int)$candidate['id'];
			if (isset($candidate['deliveryReminder']))
			{
				$candidate['deliveryRecipients'] = $recipientsByReminderId[$reminderId]
					?? new UserCollection();
			}
		}
		unset($candidate);

		return $candidates;
	}

	private function getDeliveryRecipients(
		array $candidate,
		Reminder $reminder,
		Task $task,
	): UserCollection
	{
		$preparedReminder = $candidate['deliveryReminder'] ?? null;
		$preparedTask = $candidate['preparedTask'] ?? null;
		$preparedRecipients = $candidate['deliveryRecipients'] ?? null;
		if (
			$preparedReminder instanceof Reminder
			&& $preparedTask instanceof Task
			&& $preparedRecipients instanceof UserCollection
			&& $preparedReminder->toArray() === $reminder->toArray()
			&& $this->tasksMatchForDelivery($preparedTask, $task)
		)
		{
			return $preparedRecipients;
		}

		return $this->reminderService->prepareRecipientsBatch(
			[(int)$candidate['id'] => $reminder],
			[$task->getId() => $task],
		)[(int)$candidate['id']] ?? new UserCollection();
	}

	private function tasksMatchForDelivery(Task $left, Task $right): bool
	{
		$accompliceIds = static function (Task $task): array {
			$ids = $task->accomplices?->getIdList() ?? [];
			sort($ids);

			return $ids;
		};
		$projection = static fn (Task $task): array => [
			'id' => $task->getId(),
			'title' => $task->title,
			'creatorId' => $task->creator?->getId(),
			'responsibleId' => $task->responsible?->getId(),
			'groupId' => $task->group?->getId(),
			'accompliceIds' => $accompliceIds($task),
			'status' => $task->status?->value,
			'deadlineTs' => $task->deadlineTs,
			'changedTs' => $task->changedTs,
			'siteId' => $task->siteId,
		];

		return $projection($left) === $projection($right);
	}

	private function reminderMatchesRoot(Reminder $reminder, array $root, Task $task): bool
	{
		$remindBy = match ($root['TYPE'] ?? null)
		{
			ReminderTable::TYPE_COMMON, ReminderTable::TYPE_SERIES => Reminder\RemindBy::Date,
			ReminderTable::TYPE_DEADLINE => Reminder\RemindBy::Deadline,
			ReminderTable::TYPE_RECURRING => Reminder\RemindBy::Recurring,
			default => null,
		};
		$remindVia = match ($root['TRANSPORT'] ?? null)
		{
			ReminderTable::TRANSPORT_EMAIL => Reminder\RemindVia::Email,
			ReminderTable::TRANSPORT_JABBER => Reminder\RemindVia::Notification,
			default => null,
		};
		$recipient = match ($root['RECEPIENT_TYPE'] ?? null)
		{
			ReminderTable::RECIPIENT_TYPE_RESPONSIBLE => Reminder\Recipient::Responsible,
			ReminderTable::RECIPIENT_TYPE_ORIGINATOR => Reminder\Recipient::Creator,
			ReminderTable::RECIPIENT_TYPE_ACCOMPLICE => Reminder\Recipient::Accomplice,
			ReminderTable::RECIPIENT_TYPE_SELF => Reminder\Recipient::Myself,
			default => null,
		};
		$nextRemindTsMatches = $reminder->nextRemindTs === $this->timestampOrNull($root['REMIND_DATE'] ?? null)
			|| (
				($root['TYPE'] ?? null) === ReminderTable::TYPE_SERIES
				&& $reminder->nextRemindTs === null
			);

		return (int)$reminder->getId() === (int)$root['ID']
			&& (int)$reminder->taskId === $task->getId()
			&& (int)$reminder->taskId === (int)$root['TASK_ID']
			&& (int)$reminder->userId === (int)$root['USER_ID']
			&& $nextRemindTsMatches
			&& $reminder->remindBy === $remindBy
			&& $reminder->remindVia === $remindVia
			&& $reminder->recipient === $recipient
			&& $reminder->rrule === ($root['RRULE'] ?: null)
			&& $reminder->before === (
				isset($root['BEFORE_DEADLINE']) ? (int)$root['BEFORE_DEADLINE'] : null
			);
	}

	private function requiresLifecycleReconciliation(array $series, Task $task): bool
	{
		$pauseReason = $series['PAUSE_REASON'] ?? null;
		if ($pauseReason === SeriesTable::PAUSE_REASON_COMPLETED)
		{
			return true;
		}
		if (($series['END_TYPE'] ?? null) !== SeriesTable::END_TASK_DEADLINE)
		{
			return false;
		}

		return ($task->deadlineTs === null && $pauseReason !== SeriesTable::PAUSE_REASON_NO_DEADLINE)
			|| (
				$task->deadlineTs !== null
				&& in_array(
					$pauseReason,
					[
						SeriesTable::PAUSE_REASON_NO_DEADLINE,
						SeriesTable::PAUSE_REASON_DEADLINE_BOUNDARY,
					],
					true,
				)
			);
	}

	private function kind(string $type): string
	{
		return match ($type)
		{
			ReminderTable::TYPE_COMMON => 'common',
			ReminderTable::TYPE_DEADLINE => 'deadline',
			ReminderTable::TYPE_RECURRING => 'legacy',
			default => 'series',
		};
	}

	private function technicalKey(array $candidate): string
	{
		return implode(':', [
			$candidate['type'],
			$candidate['id'],
			$candidate['technicalOriginalTs'] ?? $candidate['effectiveTs'],
		]);
	}

	private function millisecondsSince(int $startedAt): int
	{
		return (int)round((hrtime(true) - $startedAt) / 1_000_000);
	}
}
