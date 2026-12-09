<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task;

use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\Internals\Task\Reminder\ExceptionTable;
use Bitrix\Tasks\Internals\Task\ReminderTable;
use Bitrix\Tasks\V2\Internal\Access\Task\ActionDictionary;
use Bitrix\Tasks\V2\Internal\Access\Service\TaskRightService;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Entity\UserCollection;
use Bitrix\Tasks\V2\Internal\LoggerInterface;
use Bitrix\Tasks\V2\Internal\Exception\Task\ReminderException;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\ReminderMapper;
use Bitrix\Tasks\V2\Internal\Repository\ReminderReadRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\ReminderRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\TaskRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\UserRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\Link\LinkService;
use Bitrix\Tasks\V2\Internal\Service\Recurring\RRuleService;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\OccurrenceId;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceCalculator;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceDefaults;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceRule;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderError;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderStoredIntervalValidator;
use CEvent;
use CTaskNotifications;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;
use Bitrix\Tasks\V2\Internal\Traits\TimestampTrait;
use Bitrix\Tasks\V2\Internal\Exception\Task\RecurrenceValidationException;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceEndType;

class ReminderService
{
	use TimestampTrait;

	private readonly RecurrenceCalculator $recurrenceCalculator;

	public function __construct(
		private readonly LinkService $linkService,
		private readonly TaskRightService $taskRightService,
		private readonly RRuleService $rruleService,
		private readonly TaskRepositoryInterface $taskRepository,
		private readonly UserRepositoryInterface $userRepository,
		private readonly ReminderRepositoryInterface $reminderRepository,
		private readonly ReminderReadRepositoryInterface $reminderReadRepository,
		private readonly ReminderMapper $reminderMapper,
		private readonly LoggerInterface $logger,
		?RecurrenceCalculator $recurrenceCalculator = null,
	)
	{
		$this->recurrenceCalculator = $recurrenceCalculator ?? new RecurrenceCalculator();
	}

	public function addMulti(Task\ReminderCollection $reminders): array
	{
		$prepared = [];
		foreach ($reminders as $reminder)
		{
			$prepared[] = $this->prepareForSave($reminder);
		}

		$prepared = new Task\ReminderCollection(...$prepared);
		$ids = $this->reminderRepository->saveBatch($prepared);
		foreach ($prepared as $index => $reminder)
		{
			$this->sendAddEvent($ids[$index], $reminder);
		}

		return $ids;
	}

	public function replaceMulti(int $taskId, int $userId, Task\ReminderCollection $reminders): array
	{
		$prepared = [];
		foreach ($reminders as $reminder)
		{
			$prepared[] = $this->prepareForSave($reminder);
		}

		$prepared = new Task\ReminderCollection(...$prepared);
		$ids = $this->reminderRepository->replaceForOwner($taskId, $userId, $prepared);
		foreach ($prepared as $index => $reminder)
		{
			$this->sendAddEvent($ids[$index], $reminder);
		}

		return $ids;
	}

	public function add(Reminder $reminder): int
	{
		$reminder = $this->prepareForSave($reminder);

		$id = $this->reminderRepository->save($reminder);
		$this->sendAddEvent($id, $reminder);

		return $id;
	}

	public function update(
		Reminder $changes,
		string $scope = 'series',
		?string $occurrenceId = null,
		?int $expectedSeriesVersion = null,
		bool $confirmClearFutureExceptions = false,
	): void
	{
		$current = $this->reminderReadRepository->getById((int)$changes->getId());
		if ($current === null)
		{
			throw ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'id');
		}
		if ($scope === 'occurrence')
		{
			$this->updateOccurrence($current, $changes, $occurrenceId);

			return;
		}
		if ($scope !== 'series')
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'scope');
		}
		if ($changes->recurrence !== null && $current->recurrence === null)
		{
			$this->promoteToSeries($current, $changes);

			return;
		}
		if ($current->recurrence !== null && $expectedSeriesVersion === null)
		{
			throw ReminderException::fromReminderError(ReminderError::SERIES_CHANGED, 'expectedSeriesVersion');
		}

		$props = $this->compatibleChangeProps($current, $changes);
		if ($changes->recurrence !== null && $current->recurrence !== null)
		{
			$props['recurrence'] = array_replace($current->recurrence, $changes->recurrence);
			$props['recurrence']['timeZoneId'] = $current->recurrence['timeZoneId'];
		}
		$ruleChanged = isset($props['recurrence']) && $props['recurrence'] !== $current->recurrence;
		if ($current->recurrence !== null)
		{
			unset($props['nextRemindTs']);
		}

		$deleteExceptionIds = [];
		if ($ruleChanged)
		{
			$newRule = $this->createRecurrenceRule(
				$props['recurrence'],
				(string)($props['recurrence']['startDate'] ?? ''),
				(string)($props['recurrence']['timeZoneId'] ?? 'UTC'),
				(int)($current->series['consumedCount'] ?? 0),
			);
			[$current, $deleteExceptionIds] = $this->prepareScheduleReplacement(
				$current,
				$this->getAggregate($current),
				$confirmClearFutureExceptions,
				$newRule,
			);
		}
		$reminder = $this->prepareForSave($current->cloneWith($props), recalculateSeries: $ruleChanged);
		if ($reminder->recurrence !== null)
		{
			$reminder = $reminder->cloneWith([
				'series' => array_replace(
					$reminder->series ?? [],
					['version' => (int)($current->series['version'] ?? 0) + 1],
				),
			]);
		}

		if ($reminder->recurrence !== null)
		{
			$this->reminderRepository->mutateSeries(
				$reminder,
				$expectedSeriesVersion,
				deleteExceptionIds: $deleteExceptionIds,
			);
		}
		else
		{
			$this->reminderRepository->save($reminder);
		}
	}

	/**
	 * Turns a stored one-time reminder into a series. There is no previous grid of slots and no series
	 * version yet, so neither the schedule replacement nor the version bump of a live series applies:
	 * the series is born at version 0 and the stored root row itself guards against a concurrent edit.
	 */
	private function promoteToSeries(Reminder $current, Reminder $changes): void
	{
		// legacy TYPE_RECURRING rows keep their own semantics until an explicit conversion
		if ($current->compatibilityMode === 'legacyReadOnly' || $current->rrule !== null)
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'reminder.recurrence');
		}

		$reminder = $this->prepareForSave($current->cloneWith([
			// a rule and a deadline interval exclude each other, so a stored interval cannot be inherited;
			// an interval sent together with the rule overrides this null and validateReminderRule rejects it
			'before' => null,
			...$this->compatibleChangeProps($current, $changes),
			'series' => null,
			'seriesState' => null,
		]));

		$this->reminderRepository->promoteToSeries($reminder, $current);
	}

	/**
	 * The record the compatible update path is authorized against, built the way the controller has always
	 * built it. Recipients follow its narrowing rule: a single sent recipient authorizes itself, and only a
	 * sent recipient that contradicts a stored set of several roles falls back to that stored set. This is
	 * deliberately not the set the write ends up with - authorizing the wider stored set would start
	 * refusing edits that pass today, over roles the edit does not touch.
	 */
	public function buildCompatibleUpdateCandidate(Reminder $current, Reminder $changes): Reminder
	{
		$props = $this->compatibleChangeProps($current, $changes);
		if (
			$changes->recipients === null
			&& $changes->recipient !== null
			&& $changes->recipient === $current->recipient
		)
		{
			$props['recipients'] = [$changes->recipient];
		}

		return $current->cloneWith($props);
	}

	private function compatibleChangeProps(Reminder $current, Reminder $changes): array
	{
		$props = array_filter(
			$changes->toArray(),
			static fn (mixed $value): bool => $value !== null,
		);
		unset(
			$props['id'],
			$props['userId'],
			$props['taskId'],
			$props['series'],
			$props['seriesState'],
			$props['compatibilityMode'],
		);
		if (
			$changes->recipients === null
			&& $changes->recipient !== null
			&& count($current->recipients ?? []) <= 1
		)
		{
			$props['recipients'] = [$changes->recipient];
		}
		elseif ($changes->recipients === null)
		{
			unset($props['recipient'], $props['recipients']);
		}

		return $props;
	}

	public function buildCompositeMutation(
		Reminder $current,
		array $aggregate,
		?array $seriesPatch,
		?array $occurrencePatch,
		bool $confirmClearFutureExceptions = false,
	): array
	{
		if ($current->recurrence === null || $current->compatibilityMode === 'legacyReadOnly')
		{
			throw ReminderException::fromReminderError(ReminderError::LEGACY_RECURRING_UNSUPPORTED);
		}
		if ($this->userRepository->getActiveByIds([(int)$current->userId])->findOneById((int)$current->userId) === null)
		{
			throw ReminderException::fromReminderError(ReminderError::OWNER_INACTIVE);
		}

		$task = $this->taskRepository->getById((int)$current->taskId);
		if ($task === null)
		{
			throw ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'taskId');
		}
		if ($task->status === Task\Status::Completed)
		{
			throw ReminderException::fromReminderError(ReminderError::TASK_COMPLETED);
		}

		$occurrence = $occurrencePatch === null
			? null
			: $this->resolveOccurrence($current, $aggregate, (string)$occurrencePatch['occurrenceId']);
		$props = $seriesPatch ?? [];
		$comparisonCurrent = $current;
		if (array_key_exists('recipients', $props))
		{
			$props['recipients'] = $this->normalizeCompositeRecipients($props['recipients']);
			$comparisonCurrent = $comparisonCurrent->cloneWith([
				'recipients' => $this->normalizeCompositeRecipients($current->recipients ?? []),
			]);
		}
		if (array_key_exists('recurrence', $props) && is_array($props['recurrence']))
		{
			$props['recurrence'] = $this->normalizeCompositeRecurrence($props['recurrence'], $current);
			$comparisonCurrent = $comparisonCurrent->cloneWith([
				'recurrence' => $this->normalizeCompositeRecurrence($current->recurrence, $current),
			]);
		}
		$this->validateCompositeSeriesState($current->cloneWith($props), $task);
		$scheduleChanged = $this->hasChangedSeriesField(
			$comparisonCurrent,
			$props,
			['recurrence', 'remindBy', 'before'],
		);
		$clearsRecurrence = array_key_exists('recurrence', $props) && $props['recurrence'] === null;
		$recipientsChanged = array_key_exists('recipients', $props)
			&& $props['recipients'] !== $comparisonCurrent->recipients;
		$remindViaChanged = array_key_exists('remindVia', $props)
			&& $props['remindVia'] !== $current->remindVia;
		$mutationRequired = $scheduleChanged
			|| $recipientsChanged
			|| $remindViaChanged
			|| $occurrencePatch !== null;
		if ($clearsRecurrence)
		{
			$this->assertRecurrenceClearKeepsRemindTime($current->cloneWith($props), $occurrencePatch);
		}

		$deleteExceptionIds = [];
		if ($scheduleChanged)
		{
			$newRule = is_array($props['recurrence'] ?? null)
				? $this->createRecurrenceRule(
					$props['recurrence'],
					(string)($props['recurrence']['startDate'] ?? ''),
					(string)($props['recurrence']['timeZoneId'] ?? 'UTC'),
					(int)($current->series['consumedCount'] ?? 0),
				)
				: null;
			[$current, $deleteExceptionIds] = $this->prepareScheduleReplacement(
				$current,
				$aggregate,
				$confirmClearFutureExceptions,
				$newRule,
			);
			if ($clearsRecurrence)
			{
				$deleteExceptionIds = array_values(array_unique([
					...$deleteExceptionIds,
					...array_map(
						static fn (array $exception): int => (int)($exception['ID'] ?? 0),
						(array)($aggregate['EXCEPTIONS'] ?? []),
					),
				]));
			}
		}
		[$clearRecipientExceptionIds, $clearTransportExceptionIds] = $this->prepareSelectiveCleanup(
			$aggregate,
			$recipientsChanged,
			$remindViaChanged,
			$confirmClearFutureExceptions,
		);

		try
		{
			$reminder = $current->cloneWith($props);
			if ($clearsRecurrence)
			{
				$reminder = $reminder->cloneWith([
					'series' => null,
					'seriesState' => null,
				]);
			}
			$reminder = $this->prepareForSave($reminder, recalculateSeries: $scheduleChanged);
		}
		catch (ReminderException $exception)
		{
			throw $this->remapSeriesPatchException($exception);
		}

		$effectiveAggregate = $this->withoutExceptions($aggregate, $deleteExceptionIds);
		$exception = null;
		$seriesAccessCandidates = [$reminder];
		$occurrenceAccessCandidates = [];
		if ($occurrencePatch !== null && is_array($occurrence))
		{
			if ($reminder->recurrence === null)
			{
				if (
					$reminder->remindBy === Reminder\RemindBy::Deadline
					&& array_key_exists('nextRemindTs', $occurrencePatch)
				)
				{
					throw ReminderException::fromReminderError(
						ReminderError::INVALID_RULE,
						'occurrencePatch.nextRemindTs',
					);
				}
				$originalTs = $this->timestamp($occurrence['originalTs'] ?? null);
				$existing = $this->findException($aggregate, $originalTs);
				$occurrenceProps = [
					'nextRemindTs' => $reminder->remindBy === Reminder\RemindBy::Deadline
						? $reminder->nextRemindTs
						: (array_key_exists('nextRemindTs', $occurrencePatch)
							? $occurrencePatch['nextRemindTs']
							: $this->timestamp($occurrence['effectiveTs'] ?? null)),
					'recipients' => array_key_exists('recipients', $occurrencePatch)
						? $occurrencePatch['recipients']
						: ($this->exceptionRecipients($existing) ?? $reminder->recipients),
					'remindVia' => array_key_exists('remindVia', $occurrencePatch)
						? $occurrencePatch['remindVia']
						: ($this->exceptionRemindVia($existing) ?? $reminder->remindVia),
				];
				$reminder = $reminder->cloneWith($occurrenceProps);
				$this->assertFutureRemindTs(
					(int)$reminder->nextRemindTs,
					'occurrencePatch.nextRemindTs',
				);
				$occurrenceAccessCandidates = [$reminder];

				return [
					'mutationRequired' => $mutationRequired,
					'reminder' => $reminder,
					'exception' => null,
					'deleteExceptionIds' => $deleteExceptionIds,
					'clearRecipientExceptionIds' => [],
					'clearTransportExceptionIds' => [],
					'seriesAccessCandidates' => $seriesAccessCandidates,
					'occurrenceAccessCandidates' => $occurrenceAccessCandidates,
				];
			}

			$exception = $this->buildCompositeOccurrenceException(
				$reminder,
				$occurrencePatch,
				$effectiveAggregate,
				$occurrence,
				$recipientsChanged || $scheduleChanged,
				$remindViaChanged || $scheduleChanged,
			);
			$reminder = $this->withExceptionState(
				$reminder,
				$effectiveAggregate,
				$exception,
				$task->deadlineTs,
				false,
			);
			$occurrenceAccessCandidates[] = $reminder->cloneWith([
				'recipients' => $exception['recipients'] ?? $reminder->recipients,
				'remindVia' => $exception['remindVia'] ?? $reminder->remindVia,
			]);
		}

		return [
			'mutationRequired' => $mutationRequired,
			'reminder' => $reminder,
			'exception' => $exception,
			'deleteExceptionIds' => $deleteExceptionIds,
			'clearRecipientExceptionIds' => $clearRecipientExceptionIds,
			'clearTransportExceptionIds' => $clearTransportExceptionIds,
			'seriesAccessCandidates' => $seriesAccessCandidates,
			'occurrenceAccessCandidates' => $occurrenceAccessCandidates,
		];
	}

	private function hasChangedSeriesField(Reminder $current, array $props, array $fields): bool
	{
		foreach ($fields as $field)
		{
			if (array_key_exists($field, $props) && $props[$field] !== $current->{$field})
			{
				return true;
			}
		}

		return false;
	}

	private function normalizeCompositeRecipients(array $recipients): array
	{
		$byValue = [];
		foreach ($recipients as $recipient)
		{
			if ($recipient instanceof Reminder\Recipient)
			{
				$byValue[$recipient->value] = $recipient;
			}
		}

		$order = array_flip(array_map(
			static fn (Reminder\Recipient $recipient): string => $recipient->value,
			Reminder\Recipient::cases(),
		));
		uasort(
			$byValue,
			static fn (Reminder\Recipient $left, Reminder\Recipient $right): int => (
				$order[$left->value] <=> $order[$right->value]
			),
		);

		return array_values($byValue);
	}

	private function normalizeCompositeRecurrence(array $recurrence, Reminder $current): array
	{
		$timeZoneId = (string)($current->recurrence['timeZoneId'] ?? 'UTC');
		try
		{
			return $this->createRecurrenceRule(
				array_replace($recurrence, ['timeZoneId' => $timeZoneId]),
				(string)($recurrence['startDate'] ?? ''),
				$timeZoneId,
				(int)($current->series['consumedCount'] ?? 0),
			)->toArray();
		}
		catch (ReminderException $exception)
		{
			throw $this->remapSeriesPatchException($exception);
		}
	}

	private function resolveOccurrence(Reminder $current, array $aggregate, string $occurrenceId): array
	{
		$occurrence = $current->series['nextOccurrence'] ?? null;
		if (
			!is_array($occurrence)
			|| ($occurrence['occurrenceId'] ?? null) !== $occurrenceId
			|| !OccurrenceId::matches(
				$occurrenceId,
				$current->getId(),
				$this->timestamp($occurrence['originalTs'] ?? 0),
			)
			|| (int)($aggregate['ID'] ?? 0) !== $current->getId()
		)
		{
			throw ReminderException::fromReminderError(
				ReminderError::OCCURRENCE_NOT_FOUND,
				'occurrencePatch.occurrenceId',
			);
		}

		return $occurrence;
	}

	private function prepareScheduleReplacement(
		Reminder $current,
		array $aggregate,
		bool $confirmed,
		?RecurrenceRule $newRule = null,
	): array
	{
		$now = time();
		$hasFutureUserExceptions = false;
		$earlyDeliveredToConsume = 0;
		$deleteIds = [];
		foreach ((array)($aggregate['EXCEPTIONS'] ?? []) as $exception)
		{
			$action = (string)($exception['ACTION'] ?? '');
			$originalTs = $this->timestamp($exception['ORIGINAL_SLOT_AT'] ?? null);
			$effectiveTs = $this->timestamp($exception['EFFECTIVE_AT'] ?? null);
			$belongsToFutureRule = $originalTs >= $now
				|| ($action === ExceptionTable::ACTION_OVERRIDE && $effectiveTs >= $now);
			if (!$belongsToFutureRule)
			{
				continue;
			}

			$deleteIds[] = (int)($exception['ID'] ?? 0);
			$settledFutureSlot = $originalTs >= $now && (
				$action === ExceptionTable::ACTION_EARLY_DELIVERED
				|| ($action === ExceptionTable::ACTION_OVERRIDE && $effectiveTs < $now)
			);
			if ($settledFutureSlot && ($aggregate['SERIES']['PAUSE_REASON'] ?? null) === null)
			{
				$earlyDeliveredToConsume++;
			}
			elseif (in_array($action, [ExceptionTable::ACTION_SKIP, ExceptionTable::ACTION_OVERRIDE], true))
			{
				$hasFutureUserExceptions = true;
			}
		}
		if ($hasFutureUserExceptions && !$confirmed)
		{
			throw ReminderException::fromReminderError(
				ReminderError::CONFIRM_CLEAR_EXCEPTIONS,
				'confirmClearFutureExceptions',
			);
		}

		$consumed = $this->replacementConsumedCount($current, $newRule, $now);

		return [
			$current->cloneWith([
				'series' => array_replace(
					$current->series ?? [],
					['consumedCount' => $consumed + $earlyDeliveredToConsume],
				),
			]),
			$deleteIds,
		];
	}

	private function validateCompositeSeriesState(Reminder $reminder, Task $task): void
	{
		if ($reminder->recurrence !== null && $reminder->remindBy !== Reminder\RemindBy::Date)
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'seriesPatch.remindBy');
		}
		if ($reminder->remindBy === Reminder\RemindBy::Date && $reminder->before !== null)
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'seriesPatch.before');
		}
		if ($reminder->remindBy !== Reminder\RemindBy::Deadline)
		{
			return;
		}
		if ($reminder->before === null || $task->deadlineTs === null)
		{
			throw ReminderException::fromReminderError(ReminderError::DEADLINE_REQUIRED, 'seriesPatch.before');
		}
		if ($reminder->before <= 0)
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'seriesPatch.before');
		}

		$storedIntervals = $this->reminderReadRepository->getDeadlineIntervals(
			(int)$reminder->taskId,
			(int)$reminder->userId,
		);
		if (ReminderStoredIntervalValidator::hasStoredInterval($storedIntervals, $reminder))
		{
			throw ReminderException::fromReminderError(
				ReminderError::INTERVAL_ALREADY_EXISTS,
				'seriesPatch.before',
			);
		}
	}

	/**
	 * A cleared recurrence turns the series into a one-time reminder, so the remaining reminder
	 * still needs a moment to fire at. A paused series has no upcoming occurrence and therefore
	 * no such moment: reject it here instead of letting calculateNextRemindTs() fail uncoded.
	 */
	private function assertRecurrenceClearKeepsRemindTime(Reminder $reminder, ?array $occurrencePatch): void
	{
		if ($occurrencePatch !== null && array_key_exists('nextRemindTs', $occurrencePatch))
		{
			return;
		}
		if ($reminder->remindBy === Reminder\RemindBy::Deadline && $reminder->before > 0)
		{
			return;
		}
		if ($reminder->remindBy === Reminder\RemindBy::Recurring && $reminder->rrule !== null)
		{
			return;
		}
		if ($reminder->nextRemindTs !== null)
		{
			return;
		}

		throw ReminderException::fromReminderError(
			ReminderError::NO_FUTURE_OCCURRENCE,
			'seriesPatch.recurrence',
		);
	}

	private function withoutExceptions(array $aggregate, array $deleteExceptionIds): array
	{
		if ($deleteExceptionIds === [])
		{
			return $aggregate;
		}

		$deleteMap = array_fill_keys(array_map('intval', $deleteExceptionIds), true);
		$aggregate['EXCEPTIONS'] = array_values(array_filter(
			(array)($aggregate['EXCEPTIONS'] ?? []),
			static fn (array $item): bool => !isset($deleteMap[(int)($item['ID'] ?? 0)]),
		));

		return $aggregate;
	}

	private function remapSeriesPatchException(ReminderException $exception): ReminderException
	{
		$field = $exception->getField();
		if ($field === 'reminder')
		{
			$field = 'seriesPatch';
		}
		elseif (str_starts_with((string)$field, 'reminder.'))
		{
			$field = 'seriesPatch.' . substr((string)$field, strlen('reminder.'));
		}

		return ReminderException::fromReminderError(
			(string)$exception->getReminderErrorCode(),
			$field,
			$exception->getReason(),
		);
	}

	private function prepareSelectiveCleanup(
		array $aggregate,
		bool $recipientsChanged,
		bool $remindViaChanged,
		bool $confirmed,
	): array
	{
		$recipientIds = [];
		$transportIds = [];
		$now = time();
		foreach ((array)($aggregate['EXCEPTIONS'] ?? []) as $exception)
		{
			$action = (string)($exception['ACTION'] ?? '');
			$workAt = $action === ExceptionTable::ACTION_OVERRIDE
				? $this->timestamp($exception['EFFECTIVE_AT'] ?? null)
				: $this->timestamp($exception['ORIGINAL_SLOT_AT'] ?? null);
			if ($workAt < $now)
			{
				continue;
			}

			$id = (int)($exception['ID'] ?? 0);
			if ($recipientsChanged && !empty($exception['RECIPIENTS']))
			{
				$recipientIds[] = $id;
			}
			if ($remindViaChanged && ($exception['TRANSPORT'] ?? null) !== null)
			{
				$transportIds[] = $id;
			}
		}
		if ((!empty($recipientIds) || !empty($transportIds)) && !$confirmed)
		{
			throw ReminderException::fromReminderError(
				ReminderError::CONFIRM_CLEAR_EXCEPTIONS,
				'confirmClearFutureExceptions',
			);
		}

		return [$recipientIds, $transportIds];
	}

	private function buildCompositeOccurrenceException(
		Reminder $reminder,
		array $patch,
		array $aggregate,
		array $occurrence,
		bool $recipientsCleared,
		bool $remindViaCleared,
	): array
	{
		$originalTs = $this->timestamp($occurrence['originalTs'] ?? null);
		$existing = $this->findException($aggregate, $originalTs);
		$recipients = array_key_exists('recipients', $patch)
			? $patch['recipients']
			: ($recipientsCleared ? null : $this->exceptionRecipients($existing));
		$remindVia = array_key_exists('remindVia', $patch)
			? $patch['remindVia']
			: ($remindViaCleared ? null : $this->exceptionRemindVia($existing));

		$exception = [
			'originalTs' => $originalTs,
			'effectiveTs' => array_key_exists('nextRemindTs', $patch)
				? $patch['nextRemindTs']
				: $this->timestamp($occurrence['effectiveTs'] ?? null),
			'action' => ExceptionTable::ACTION_OVERRIDE,
			'remindVia' => $remindVia,
			'recipients' => $recipients,
		];
		$this->assertFutureRemindTs($exception['effectiveTs'], 'occurrencePatch.nextRemindTs');

		return $exception;
	}

	public function delete(
		int $id,
		string $scope = 'series',
		?string $occurrenceId = null,
		?int $expectedSeriesVersion = null,
	): void
	{
		$current = $this->reminderReadRepository->getById($id);
		if ($current === null)
		{
			throw ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'id');
		}
		$task = $this->taskRepository->getById((int)$current->taskId);
		if ($task === null)
		{
			throw ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'taskId');
		}
		if ($task->status === Task\Status::Completed)
		{
			throw ReminderException::fromReminderError(ReminderError::TASK_COMPLETED);
		}

		if ($scope === 'occurrence')
		{
			$this->skipOccurrence($current, $occurrenceId, $task->deadlineTs);

			return;
		}
		if ($scope !== 'series')
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'scope');
		}
		if ($current->recurrence !== null)
		{
			if ($expectedSeriesVersion === null)
			{
				throw ReminderException::fromReminderError(ReminderError::SERIES_CHANGED, 'expectedSeriesVersion');
			}

			$this->reminderRepository->deleteSeries($id, $expectedSeriesVersion);

			return;
		}

		$this->reminderRepository->deleteByFilter(['=ID' => $id]);
	}

	private function updateOccurrence(Reminder $current, Reminder $changes, ?string $occurrenceId): void
	{
		[$reminder, $exception, $version] = $this->buildOccurrenceUpdate($current, $changes, $occurrenceId);
		$this->mutateOccurrence(
			$reminder,
			$exception,
			$version,
			function () use ($current, $changes, $occurrenceId): array {
				$fresh = $this->reminderReadRepository->getById($current->getId());
				if ($fresh === null)
				{
					throw ReminderException::fromReminderError(ReminderError::OCCURRENCE_NOT_FOUND, 'occurrenceId');
				}

				return $this->buildOccurrenceUpdate($fresh, $changes, $occurrenceId);
			},
		);
	}

	private function buildOccurrenceUpdate(Reminder $current, Reminder $changes, ?string $occurrenceId): array
	{
		if (
			($changes->recurrence !== null && $changes->recurrence !== $current->recurrence)
			|| ($changes->remindBy !== null && $changes->remindBy !== $current->remindBy)
			|| ($changes->before !== null && $changes->before !== $current->before)
			|| ($changes->rrule !== null && $changes->rrule !== $current->rrule)
			|| ($changes->recipient !== null && $changes->recipient !== $current->recipient)
		)
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'reminder');
		}
		if ($changes->recipients === [])
		{
			throw ReminderException::fromReminderError(ReminderError::RECIPIENTS_REQUIRED, 'reminder.recipients');
		}
		[$task, $aggregate, $occurrence] = $this->getCurrentOccurrence($current, $occurrenceId);

		$originalTs = $this->timestamp($occurrence['originalTs']);
		$existing = $this->findException($aggregate, $originalTs);
		$recipients = $changes->recipients
			?? $this->exceptionRecipients($existing)
			?? $current->recipients
			?? [];
		$remindVia = $changes->remindVia
			?? $this->exceptionRemindVia($existing)
			?? $current->remindVia;
		if ($remindVia === null)
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'reminder.remindVia');
		}

		$exception = [
			'originalTs' => $originalTs,
			'effectiveTs' => $changes->nextRemindTs ?? $this->timestamp($occurrence['effectiveTs']),
			'action' => ExceptionTable::ACTION_OVERRIDE,
			'remindVia' => $remindVia,
			'recipients' => $recipients,
		];
		$this->assertFutureRemindTs($exception['effectiveTs'], 'reminder.nextRemindTs');
		$reminder = $this->withExceptionState($current, $aggregate, $exception, $task->deadlineTs);

		return [$reminder, $exception, (int)($current->series['version'] ?? 0)];
	}

	private function skipOccurrence(Reminder $current, ?string $occurrenceId, ?int $deadlineTs): void
	{
		[$reminder, $exception, $version] = $this->buildOccurrenceSkip($current, $occurrenceId, $deadlineTs);
		$this->mutateOccurrence(
			$reminder,
			$exception,
			$version,
			function () use ($current, $occurrenceId): array {
				$fresh = $this->reminderReadRepository->getById($current->getId());
				if ($fresh === null)
				{
					throw ReminderException::fromReminderError(ReminderError::OCCURRENCE_NOT_FOUND, 'occurrenceId');
				}
				$task = $this->taskRepository->getById((int)$fresh->taskId);

				return $this->buildOccurrenceSkip($fresh, $occurrenceId, $task?->deadlineTs);
			},
		);

		$this->dropSpentSeries($current->getId());
	}

	/**
	 * A finished series leaves the list by itself, so one exhausted by a skip must not stay there
	 * as a row without a next occurrence. A pause is reversible: once the deadline is back,
	 * the occurrences are back too, so such a series is kept.
	 */
	private function dropSpentSeries(int $reminderId): void
	{
		$series = $this->reminderReadRepository->getById($reminderId)?->series;
		if (
			!is_array($series)
			|| ($series['pauseReason'] ?? null) !== null
			|| ($series['nextOccurrence'] ?? null) !== null
		)
		{
			return;
		}

		$this->reminderRepository->deleteSeries($reminderId, (int)($series['version'] ?? 0));
	}

	private function buildOccurrenceSkip(Reminder $current, ?string $occurrenceId, ?int $deadlineTs): array
	{
		[, $aggregate, $occurrence] = $this->getCurrentOccurrence($current, $occurrenceId);
		$originalTs = $this->timestamp($occurrence['originalTs']);
		$exception = [
			'originalTs' => $originalTs,
			'effectiveTs' => $originalTs,
			'action' => ExceptionTable::ACTION_SKIP,
			'remindVia' => $current->remindVia,
			'recipients' => [],
		];
		if ($exception['remindVia'] === null)
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'reminder.remindVia');
		}

		$reminder = $this->withExceptionState($current, $aggregate, $exception, $deadlineTs);

		return [$reminder, $exception, (int)($current->series['version'] ?? 0)];
	}

	private function mutateOccurrence(
		Reminder $reminder,
		array $exception,
		int $currentVersion,
		callable $retry,
	): void
	{
		try
		{
			$this->reminderRepository->mutateSeries($reminder, $currentVersion, $exception);
		}
		catch (ReminderException $mutationException)
		{
			if ($mutationException->getReminderErrorCode() !== ReminderError::SERIES_CHANGED)
			{
				throw $mutationException;
			}

			[$freshReminder, $freshException, $freshVersion] = $retry();
			try
			{
				$this->reminderRepository->mutateSeries($freshReminder, $freshVersion, $freshException);
			}
			catch (ReminderException $retryException)
			{
				if ($retryException->getReminderErrorCode() !== ReminderError::SERIES_CHANGED)
				{
					throw $retryException;
				}

				throw ReminderException::fromReminderError(ReminderError::OCCURRENCE_NOT_FOUND, 'occurrenceId');
			}
		}
	}

	private function getCurrentOccurrence(Reminder $current, ?string $occurrenceId): array
	{
		if ($current->recurrence === null || $occurrenceId === null)
		{
			throw ReminderException::fromReminderError(ReminderError::OCCURRENCE_NOT_FOUND, 'occurrenceId');
		}
		$task = $this->taskRepository->getById((int)$current->taskId);
		if ($task === null)
		{
			throw ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'taskId');
		}
		if ($task->status === Task\Status::Completed)
		{
			throw ReminderException::fromReminderError(ReminderError::TASK_COMPLETED);
		}
		$occurrence = $current->series['nextOccurrence'] ?? null;
		if (
			!is_array($occurrence)
			|| ($occurrence['occurrenceId'] ?? null) !== $occurrenceId
			|| !OccurrenceId::matches(
				$occurrenceId,
				$current->getId(),
				$this->timestamp($occurrence['originalTs'] ?? 0),
			)
		)
		{
			throw ReminderException::fromReminderError(ReminderError::OCCURRENCE_NOT_FOUND, 'occurrenceId');
		}

		try
		{
			$aggregate = $this->getAggregate($current);
		}
		catch (ReminderException $exception)
		{
			if ($exception->getReminderErrorCode() !== ReminderError::TASK_NOT_FOUND)
			{
				throw $exception;
			}

			throw ReminderException::fromReminderError(ReminderError::OCCURRENCE_NOT_FOUND, 'occurrenceId');
		}

		return [$task, $aggregate, $occurrence];
	}

	private function withExceptionState(
		Reminder $current,
		array $aggregate,
		array $replacement,
		?int $deadlineTs,
		bool $incrementVersion = true,
	): Reminder
	{
		$replacedTs = $replacement['originalTs'];
		$exceptions = array_values(array_filter(
			(array)($aggregate['EXCEPTIONS'] ?? []),
			fn (array $exception): bool => $this->timestamp($exception['ORIGINAL_SLOT_AT'] ?? null) !== $replacedTs,
		));
		$exceptions[] = [
			'ORIGINAL_SLOT_AT' => $replacement['originalTs'],
			'EFFECTIVE_AT' => $replacement['effectiveTs'],
			'ACTION' => $replacement['action'],
		];
		$rule = RecurrenceRule::fromArray(
			$current->recurrence,
			(string)$current->recurrence['startDate'],
			(string)$current->recurrence['timeZoneId'],
			(int)($current->series['consumedCount'] ?? 0),
		);
		$nextBaseSlotAt = $current->seriesState['nextBaseSlotAt'] ?? null;
		$nextOccurrence = $this->recurrenceCalculator->nextOccurrence(
			$rule,
			$nextBaseSlotAt,
			$exceptions,
			$deadlineTs,
		);
		$nextExecutionAt = $nextBaseSlotAt;
		foreach ($exceptions as $exception)
		{
			$workAt = ($exception['ACTION'] ?? null) === ExceptionTable::ACTION_OVERRIDE
				? $this->timestamp($exception['EFFECTIVE_AT'] ?? null)
				: $this->timestamp($exception['ORIGINAL_SLOT_AT'] ?? null);
			$nextExecutionAt = $this->minTimestamp($nextExecutionAt, $workAt);
		}

		return $current->cloneWith([
			'nextRemindTs' => $nextOccurrence?->effectiveTs,
			'seriesState' => [
				'nextBaseSlotAt' => $nextBaseSlotAt,
				'nextExecutionAt' => $nextExecutionAt,
			],
			'series' => array_replace(
				$current->series ?? [],
				[
					'version' => (int)($current->series['version'] ?? 0) + (int)$incrementVersion,
					'nextOccurrence' => $nextOccurrence?->toArray($current->getId()),
				],
			),
		]);
	}

	private function replacementConsumedCount(Reminder $current, ?RecurrenceRule $newRule, int $now): int
	{
		$rule = RecurrenceRule::fromArray(
			$current->recurrence,
			(string)$current->recurrence['startDate'],
			(string)$current->recurrence['timeZoneId'],
			(int)($current->series['consumedCount'] ?? 0),
		);

		// a new schedule builds a new grid of slots, so the counter kept for the old grid says nothing
		// about it and is re-derived from the slots the new rule itself places in the past
		if ($newRule !== null && !$this->hasSameSchedule($rule, $newRule))
		{
			return $this->recurrenceCalculator->lastOrdinalBefore($newRule, $now) + 1;
		}

		$nextBaseSlotAt = $current->seriesState['nextBaseSlotAt'] ?? null;
		$consumed = $rule->consumedCount;
		if ($nextBaseSlotAt !== null && $nextBaseSlotAt < $now)
		{
			$task = $this->taskRepository->getById((int)$current->taskId);
			$consumed += $this->recurrenceCalculator->ordinalRange(
				$rule,
				$nextBaseSlotAt,
				$now - 1,
				$task?->deadlineTs,
			)['count'];
		}

		return $consumed;
	}

	private function hasSameSchedule(RecurrenceRule $left, RecurrenceRule $right): bool
	{
		$leftSchedule = $left->toArray();
		$rightSchedule = $right->toArray();
		unset($leftSchedule['end'], $rightSchedule['end']);

		return $leftSchedule === $rightSchedule;
	}

	private function getAggregate(Reminder $reminder): array
	{
		foreach ($this->reminderRepository->getAggregatesByTaskId((int)$reminder->taskId) as $aggregate)
		{
			if ((int)($aggregate['ID'] ?? 0) === $reminder->getId())
			{
				return $aggregate;
			}
		}

		throw ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'id');
	}

	private function findException(array $aggregate, int $originalTs): ?array
	{
		foreach ((array)($aggregate['EXCEPTIONS'] ?? []) as $exception)
		{
			if ($this->timestamp($exception['ORIGINAL_SLOT_AT'] ?? null) === $originalTs)
			{
				return $exception;
			}
		}

		return null;
	}

	private function exceptionRecipients(?array $exception): ?array
	{
		if (($exception['ACTION'] ?? null) !== ExceptionTable::ACTION_OVERRIDE)
		{
			return null;
		}

		$recipients = [];
		foreach ((array)($exception['RECIPIENTS'] ?? []) as $role)
		{
			$recipient = match ((string)$role)
			{
				ReminderTable::RECIPIENT_TYPE_RESPONSIBLE => Reminder\Recipient::Responsible,
				ReminderTable::RECIPIENT_TYPE_ORIGINATOR => Reminder\Recipient::Creator,
				ReminderTable::RECIPIENT_TYPE_ACCOMPLICE => Reminder\Recipient::Accomplice,
				ReminderTable::RECIPIENT_TYPE_SELF => Reminder\Recipient::Myself,
				default => null,
			};
			if ($recipient !== null)
			{
				$recipients[] = $recipient;
			}
		}

		return $recipients ?: null;
	}

	private function exceptionRemindVia(?array $exception): ?Reminder\RemindVia
	{
		return match ($exception['TRANSPORT'] ?? null)
		{
			ReminderTable::TRANSPORT_JABBER => Reminder\RemindVia::Notification,
			ReminderTable::TRANSPORT_EMAIL => Reminder\RemindVia::Email,
			default => null,
		};
	}

	private function prepareForSave(Reminder $reminder, bool $recalculateSeries = true): Reminder
	{
		if ($reminder->recurrence !== null && $reminder->rrule !== null)
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'reminder.rrule');
		}

		$this->validateReminderRule($reminder);

		$startsSeries = $this->startsNewSeries($reminder);
		if ($reminder->getId() <= 0 || $startsSeries)
		{
			$reminder = $reminder->cloneWith([
				'series' => ['consumedCount' => 0, 'version' => 0],
				'seriesState' => null,
				'compatibilityMode' => 'native',
			]);
		}

		$task = $this->taskRepository->getById($reminder->taskId);
		if ($task === null)
		{
			throw ReminderException::fromReminderError(ReminderError::TASK_NOT_FOUND, 'taskId');
		}
		if ($task->status === Task\Status::Completed)
		{
			throw ReminderException::fromReminderError(ReminderError::TASK_COMPLETED);
		}

		if ($reminder->recurrence !== null)
		{
			if (!$recalculateSeries)
			{
				return $reminder;
			}

			$timeZoneId = $startsSeries
				? RecurrenceDefaults::normalizeTimeZoneId(
					$this->userRepository->getTimeZoneId((int)$reminder->userId),
				)
				: (string)($reminder->recurrence['timeZoneId'] ?? 'UTC');
			try
			{
				$startDate = $startsSeries
					? (new DateTimeImmutable('now', new DateTimeZone($timeZoneId)))->format('Y-m-d')
					: (string)($reminder->recurrence['startDate'] ?? '');
			}
			catch (\Exception $exception)
			{
				throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'reminder.recurrence');
			}
			$recurrence = $reminder->recurrence;
			if ($startsSeries)
			{
				unset($recurrence['timeZoneId']);
			}
			$rule = $this->createRecurrenceRule(
				$recurrence,
				$startDate,
				$timeZoneId,
				(int)($reminder->series['consumedCount'] ?? 0),
			);
			if ($rule->endType === RecurrenceEndType::TaskDeadline && !$task->deadlineTs)
			{
				throw ReminderException::fromReminderError(ReminderError::DEADLINE_REQUIRED, 'reminder.recurrence.end');
			}

			$nextOccurrence = $this->recurrenceCalculator->firstOccurrenceAfter($rule, time() - 1, $task->deadlineTs);
			if ($nextOccurrence === null)
			{
				throw ReminderException::fromReminderError(ReminderError::NO_FUTURE_OCCURRENCE, 'reminder.recurrence');
			}

			return $reminder->cloneWith([
				'nextRemindTs' => $nextOccurrence->effectiveTs,
				'recurrence' => $rule->toArray(),
				'series' => array_replace(
					$reminder->series ?? [],
					[
						'status' => 'active',
						'pauseReason' => null,
					],
				),
				'seriesState' => array_replace(
					$reminder->seriesState ?? [],
					[
						'nextBaseSlotAt' => $nextOccurrence->originalTs,
						'nextExecutionAt' => $nextOccurrence->effectiveTs,
					],
				),
			]);
		}

		$nextRemindTs = $this->calculateNextRemindTs($reminder);
		if (
			$reminder->remindBy === Reminder\RemindBy::Date
			|| $reminder->remindBy === Reminder\RemindBy::Deadline
		)
		{
			$this->assertFutureRemindTs(
				$nextRemindTs,
				$reminder->remindBy === Reminder\RemindBy::Deadline
					? 'reminder.before'
					: 'reminder.nextRemindTs',
			);
		}

		return $reminder->cloneWith(['nextRemindTs' => $nextRemindTs]);
	}

	/**
	 * Series state is born together with the rule, not with the row. A stored one-time reminder promoted to
	 * a series has an id but no series state yet, and still needs the owner profile zone and a zero counter.
	 */
	private function startsNewSeries(Reminder $reminder): bool
	{
		return $reminder->recurrence !== null && ($reminder->getId() <= 0 || $reminder->series === null);
	}

	private function validateReminderRule(Reminder $reminder): void
	{
		// legacy deadline rows keep no interval at all, so only an explicitly set one is checked
		if (
			$reminder->remindBy === Reminder\RemindBy::Deadline
			&& $reminder->before !== null
			&& $reminder->before <= 0
		)
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'reminder.before');
		}
		if ($reminder->recurrence === null)
		{
			return;
		}
		if ($reminder->remindBy !== null && $reminder->remindBy !== Reminder\RemindBy::Date)
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'reminder.remindBy');
		}
		if ($reminder->before !== null)
		{
			throw ReminderException::fromReminderError(ReminderError::INVALID_RULE, 'reminder.before');
		}
	}

	private function assertFutureRemindTs(int $nextRemindTs, string $field): void
	{
		if ($nextRemindTs <= time())
		{
			throw ReminderException::fromReminderError(ReminderError::REMIND_TIME_IN_PAST, $field);
		}
	}

	private function createRecurrenceRule(
		array $recurrence,
		string $startDate,
		string $timeZoneId,
		int $consumedCount,
	): RecurrenceRule
	{
		try
		{
			return RecurrenceRule::fromArray(
				$recurrence,
				$startDate,
				$timeZoneId,
				$consumedCount,
			);
		}
		catch (RecurrenceValidationException $exception)
		{
			$code = $exception->getReason() === RecurrenceValidationException::INVALID_END
				? ReminderError::INVALID_END
				: ReminderError::INVALID_RULE;

			throw ReminderException::fromReminderError(
				$code,
				'reminder.recurrence.' . $exception->getFieldSuffix(),
			);
		}
	}

	protected function sendAddEvent(int $id, Reminder $reminder): void
	{
		try
		{
			$fields = $this->reminderMapper->mapFromEntity($reminder);
		}
		catch (Throwable $throwable)
		{
			$this->logAddEventThrowable($throwable);

			return;
		}

		foreach ($this->getAddEvents() as $event)
		{
			try
			{
				$this->executeAddEvent($event, $id, $fields);
			}
			catch (Throwable $throwable)
			{
				$this->logAddEventThrowable($throwable);
			}
		}
	}

	protected function getAddEvents(): iterable
	{
		return GetModuleEvents('tasks', 'OnTaskReminderAdd', true);
	}

	protected function executeAddEvent(array $event, int $id, array $fields): void
	{
		ExecuteModuleEventEx($event, [$id, $fields]);
	}

	protected function logAddEventThrowable(Throwable $throwable): void
	{
		try
		{
			$this->writeAddEventThrowable($throwable);
		}
		catch (Throwable)
		{
		}
	}

	protected function writeAddEventThrowable(Throwable $throwable): void
	{
		$this->logger->logError($throwable);
	}

	public function recalculateDeadlineRemindersByTaskId(int $taskId): void
	{
		$task = $this->taskRepository->getById($taskId);
		if ($task === null || $task->deadlineTs === null)
		{
			return;
		}

		$newReminders = [];
		foreach ($this->reminderReadRepository->getRecalculableDeadlineReminders($taskId) as $reminder)
		{
			$nextRemindTs = $task->deadlineTs - $reminder->before;
			if ($nextRemindTs === $reminder->nextRemindTs)
			{
				continue;
			}

			$newReminders[] = $reminder->cloneWith(['nextRemindTs' => $nextRemindTs]);
		}

		if (empty($newReminders))
		{
			return;
		}

		$this->reminderRepository->saveBatch(new Task\ReminderCollection(...$newReminders));
	}

	public function send(Reminder $reminder): Result
	{
		$result = new Result();

		$task = $this->taskRepository->getById((int)$reminder->taskId);
		if ($task === null)
		{
			return $result->addError(new Error('Failed to find task'));
		}

		if (!$this->canSendReminderByStatus($task))
		{
			return $result;
		}

		$recipients = $this->getRecipients($reminder, $task);

		return $this->sendPrepared($reminder, $task, $recipients);
	}

	public function prepareRecipientsBatch(array $remindersById, array $tasksById): array
	{
		$recipientIdsByReminderId = [];
		$userIdsByTaskId = [];
		foreach ($remindersById as $reminderId => $reminder)
		{
			if (!$reminder instanceof Reminder)
			{
				continue;
			}

			$task = $tasksById[(int)$reminder->taskId] ?? null;
			if (!$task instanceof Task || !$this->canSendReminderByStatus($task))
			{
				continue;
			}

			$recipientIds = $this->getRecipientIds($reminder, $task);
			$recipientIdsByReminderId[(int)$reminderId] = $recipientIds;
			foreach ($recipientIds as $userId)
			{
				$userIdsByTaskId[$task->getId()][$userId] = $userId;
			}
		}

		$rights = $this->taskRightService->getUserRightBatchForTasks(
			ActionDictionary::TASK_ACTIONS['read'],
			array_map('array_values', $userIdsByTaskId),
		);
		$activeUserIds = [];
		foreach ($rights as $taskRights)
		{
			foreach ($taskRights as $userId => $canRead)
			{
				if ($canRead)
				{
					$activeUserIds[$userId] = (int)$userId;
				}
			}
		}
		$activeUsers = empty($activeUserIds)
			? new UserCollection()
			: $this->userRepository->getActiveByIds(array_values($activeUserIds));

		$recipientsByReminderId = [];
		foreach ($recipientIdsByReminderId as $reminderId => $recipientIds)
		{
			$reminder = $remindersById[$reminderId];
			$taskId = (int)$reminder->taskId;
			$readableUserIds = array_values(array_filter(
				$recipientIds,
				static fn (int $userId): bool => (bool)($rights[$taskId][$userId] ?? false),
			));
			$recipientsByReminderId[$reminderId] = $activeUsers->findAllByIds($readableUserIds);
		}

		return $recipientsByReminderId;
	}

	public function sendPrepared(Reminder $reminder, Task $task, UserCollection $recipients): Result
	{
		$result = new Result();
		if ((int)$reminder->taskId !== $task->getId())
		{
			return $result->addError(new Error('Reminder task does not match prepared task'));
		}

		if (!$this->canSendReminderByStatus($task))
		{
			return $result;
		}

		if ($recipients->isEmpty())
		{
			return $result->addError(new Error('Failed to find recipients'));
		}

		if ($reminder->remindVia === Reminder\RemindVia::Notification)
		{
			return $this->sendNotification($recipients, $task);
		}

		if ($reminder->remindVia === Reminder\RemindVia::Email)
		{
			return $this->sendEmail($recipients, $task);
		}

		return $result;
	}

	public function recalculate(Task\ReminderCollection $reminders): void
	{
		$toDelete = new Task\ReminderCollection();
		$toRecalculate = new Task\ReminderCollection();

		foreach ($reminders as $reminder)
		{
			if ($reminder->remindBy !== Reminder\RemindBy::Recurring)
			{
				$toDelete->add($reminder);

				continue;
			}

			$task = $this->taskRepository->getById($reminder->taskId);
			if ($task === null || !$this->canSendReminderByStatus($task))
			{
				$toDelete->add($reminder);

				continue;
			}

			$toRecalculate->add($reminder);
		}

		if (!$toDelete->isEmpty())
		{
			$this->reminderRepository->deleteByFilter(['@ID' => $toDelete->getIdList()]);
		}

		if (!$toRecalculate->isEmpty())
		{
			$this->recalculateRecurringReminders($toRecalculate);
		}
	}

	public function calculateNextLegacyRemindTs(Reminder $reminder): int
	{
		if ($reminder->remindBy !== Reminder\RemindBy::Recurring || $reminder->rrule === null)
		{
			throw new InvalidArgumentException('Legacy recurring reminder is required');
		}

		return $this->rruleService->getNextDate((int)$reminder->nextRemindTs, $reminder->rrule);
	}

	private function recalculateRecurringReminders(Task\ReminderCollection $reminders): void
	{
		$newReminders = [];
		foreach ($reminders as $reminder)
		{
			$nextRemindTs = $this->calculateNextLegacyRemindTs($reminder);

			$newReminders[] = $reminder->cloneWith(['nextRemindTs' => $nextRemindTs]);
		}

		$this->reminderRepository->saveBatch(new Task\ReminderCollection(...$newReminders));
	}

	private function getRecipients(Reminder $reminder, Task $task): UserCollection
	{
		$recipientIds = $this->getRecipientIds($reminder, $task);
		$rights = $this->taskRightService->getUserRightBatch(
			ActionDictionary::TASK_ACTIONS['read'],
			$reminder->taskId,
			$recipientIds,
		);
		$recipientIds = array_keys(array_filter($rights));

		return $this->userRepository->getActiveByIds($recipientIds);
	}

	private function getRecipientIds(Reminder $reminder, Task $task): array
	{
		$recipientIds = [];
		$roles = $reminder->recipients ?? [$reminder->recipient];
		foreach ($roles as $role)
		{
			if ($role === Reminder\Recipient::Myself)
			{
				$recipientIds[] = $reminder->userId;
			}
			elseif ($role === Reminder\Recipient::Creator)
			{
				$recipientIds[] = $task->creator?->getId();
			}
			elseif ($role === Reminder\Recipient::Responsible)
			{
				$recipientIds[] = $task->responsible?->getId();
			}
			elseif ($role === Reminder\Recipient::Accomplice)
			{
				array_push($recipientIds, ...(array)$task->accomplices?->getIdList());
			}
		}

		Collection::normalizeArrayValuesByInt($recipientIds, false);

		return $recipientIds;
	}

	private function sendNotification(UserCollection $users, Task $task): Result
	{
		$result = new Result();

		if (!Loader::includeModule('im'))
		{
			return $result->addError(new Error('IM module is not loaded'));
		}

		$reminderMessage = str_replace(['#TASK_TITLE#'], [$task->title], Loc::getMessage('TASKS_REMINDER_REMINDER'));

		$sent = CTaskNotifications::sendMessageEx(
			$task->getId(),
			$task->creator?->getId(),
			$users->getIdList(),
			[
				'INSTANT' => $reminderMessage,
				'EMAIL' => $reminderMessage,
				'PUSH' => $reminderMessage,
			],
			[
				'NOTIFY_EVENT' => 'reminder',
				'EXCLUDE_USERS_WITH_MUTE' => 'N',
			],
		);

		if (!$sent)
		{
			return $result->addError(new Error('Failed to send notification'));
		}

		return $result;
	}

	private function sendEmail(UserCollection $users, Task $task): Result
	{
		$result = new Result();

		foreach ($users as $user)
		{
			$event = [
				'PATH_TO_TASK' => $this->linkService->getWithServer($task->getId(), $user->getId()),
				'TASK_TITLE' => $task->title,
				'EMAIL_TO' => $user->email,
			];

			$sent = CEvent::Send('TASK_REMINDER', $task->siteId, $event, 'N');

			if (!$sent)
			{
				$result->addError(new Error('Failed to send email reminder'));
			}
		}

		return $result;
	}

	private function calculateNextRemindTs(Reminder $reminder): int
	{
		if ($reminder->remindBy === Reminder\RemindBy::Deadline && $reminder->before > 0)
		{
			$task = $this->taskRepository->getById($reminder->taskId);
			if ($task === null || $task->deadlineTs === null)
			{
				throw new ReminderException('Task not found or no deadline');
			}

			return $task->deadlineTs - $reminder->before;

		}

		if ($reminder->remindBy === Reminder\RemindBy::Recurring && $reminder->rrule !== null)
		{
			return $this->rruleService->getNextDate(time(), $reminder->rrule);
		}

		if ($reminder->nextRemindTs !== null)
		{
			return $reminder->nextRemindTs;
		}

		throw new ReminderException('Wrong remind time');
	}

	private function canSendReminderByStatus(Task $task): bool
	{
		return $task->status !== Task\Status::Completed;
	}
}
