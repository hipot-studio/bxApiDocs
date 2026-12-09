<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository\Mapper;

use Bitrix\Tasks\Internals\Task\ReminderTable;
use Bitrix\Tasks\Internals\Task\Reminder\ExceptionTable;
use Bitrix\Tasks\Internals\Task\Reminder\SeriesTable;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Entity\Task\ReminderCollection;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\Reminder\RecipientMapper;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\Reminder\RemindByMapper;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\Reminder\RemindViaMapper;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\Trait\CastTrait;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceCalculator;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceRule;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceSummaryFormatter;
use UnexpectedValueException;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceEndType;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrencePauseReason;

class ReminderMapper
{
	use CastTrait;

	private readonly RecurrenceCalculator $recurrenceCalculator;
	private readonly RecurrenceSummaryFormatter $recurrenceSummaryFormatter;

	public function __construct(
		private readonly RecipientMapper $recipientMapper,
		private readonly RemindByMapper $remindByMapper,
		private readonly RemindViaMapper $remindViaMapper,
		?RecurrenceCalculator $recurrenceCalculator = null,
		?RecurrenceSummaryFormatter $recurrenceSummaryFormatter = null,
	)
	{
		$this->recurrenceCalculator = $recurrenceCalculator ?? new RecurrenceCalculator();
		$this->recurrenceSummaryFormatter = $recurrenceSummaryFormatter ?? new RecurrenceSummaryFormatter();
	}

	public function mapToCollection(array $reminders): ReminderCollection
	{
		$entities = [];
		foreach ($reminders as $reminder)
		{
			$entity = $this->mapToEntity($reminder);
			if ($entity !== null)
			{
				$entities[] = $entity;
			}
		}

		return new ReminderCollection(...$entities);
	}

	public function mapFromCollection(ReminderCollection $reminders): array
	{
		return $reminders->map(fn (Reminder $reminder): array => $this->mapFromEntity($reminder));
	}

	public function mapToEntity(array $reminder): ?Reminder
	{
		$remindBy = $this->remindByMapper->mapToEnum((string)($reminder['TYPE'] ?? ''));
		if ($remindBy === null)
		{
			return null;
		}

		$recipient = $this->recipientMapper->mapToEnum((string)($reminder['RECEPIENT_TYPE'] ?? ''));
		$recipients = $this->mapRecipients($recipient, (array)($reminder['ADDITIONAL_RECIPIENTS'] ?? []));
		[$recurrence, $series, $nextRemindTs, $seriesState] = $this->mapSeries($reminder);

		return new Reminder(
			id: isset($reminder['ID']) ? (int)$reminder['ID'] : null,
			userId: isset($reminder['USER_ID']) ? (int)$reminder['USER_ID'] : null,
			taskId: isset($reminder['TASK_ID']) ? (int)$reminder['TASK_ID'] : null,
			nextRemindTs: $nextRemindTs,
			remindBy: $remindBy,
			remindVia: $this->remindViaMapper->mapToEnum((string)$reminder['TRANSPORT']),
			recipient: $recipient,
			recipients: $recipients,
			rrule: !empty($reminder['RRULE']) ? $reminder['RRULE'] : null,
			before: isset($reminder['BEFORE_DEADLINE']) ? (int)$reminder['BEFORE_DEADLINE'] : null,
			recurrence: $recurrence,
			series: $series,
			seriesState: $seriesState,
			compatibilityMode: ($reminder['TYPE'] ?? null) === ReminderTable::TYPE_RECURRING
				? 'legacyReadOnly'
				: 'native',
		);
	}

	public function mapFromEntity(Reminder $reminder): array
	{
		$data = [];
		if ($reminder->id)
		{
			$data['ID'] = $reminder->id;
		}

		if ($reminder->userId)
		{
			$data['USER_ID'] = $reminder->userId;
		}

		if ($reminder->taskId)
		{
			$data['TASK_ID'] = $reminder->taskId;
		}

		if ($reminder->nextRemindTs)
		{
			$data['REMIND_DATE'] = $this->castTimestamp($reminder->nextRemindTs, false);
		}

		if ($reminder->remindBy)
		{
			$data['TYPE'] = $reminder->recurrence !== null
				? ReminderTable::TYPE_SERIES
				: $this->remindByMapper->mapFromEnum($reminder->remindBy);
		}

		if ($reminder->remindVia)
		{
			$data['TRANSPORT'] = $this->remindViaMapper->mapFromEnum($reminder->remindVia);
		}

		$recipient = $reminder->recipient;
		if ($reminder->recipients !== null)
		{
			$recipient = $this->normalizeRecipients($reminder->recipients)[0] ?? null;
		}

		if ($recipient)
		{
			$data['RECEPIENT_TYPE'] = $this->recipientMapper->mapFromEnum($recipient);
		}

		if ($reminder->rrule)
		{
			$data['RRULE'] = $reminder->rrule;
		}

		if ($reminder->before)
		{
			$data['BEFORE_DEADLINE'] = $reminder->before;
		}

		return $data;
	}

	private function mapRecipients(?Reminder\Recipient $primary, array $additional): array
	{
		$recipients = [];
		if ($primary !== null)
		{
			$recipients[$primary->value] = $primary;
		}

		foreach ($additional as $role)
		{
			$recipient = $this->recipientMapper->mapToEnum((string)$role);
			if ($recipient !== null)
			{
				$recipients[$recipient->value] = $recipient;
			}
		}

		return $this->normalizeRecipients(array_values($recipients));
	}

	private function normalizeRecipients(array $recipients): array
	{
		$normalized = [];
		foreach ($recipients as $recipient)
		{
			if ($recipient instanceof Reminder\Recipient)
			{
				$normalized[$recipient->value] = $recipient;
			}
		}

		$order = [
			Reminder\Recipient::Responsible,
			Reminder\Recipient::Creator,
			Reminder\Recipient::Accomplice,
			Reminder\Recipient::Myself,
		];

		$ordered = [];
		foreach ($order as $recipient)
		{
			if (isset($normalized[$recipient->value]))
			{
				$ordered[] = $recipient;
			}
		}

		return $ordered;
	}

	/**
	 * A skipped slot takes its place in the repeat budget without increasing CONSUMED_COUNT,
	 * so the plain endCount - consumedCount promises more than the series can still deliver.
	 * Nothing left to deliver means zero, otherwise the client shows both "finished" and "N left".
	 */
	private function remainingCount(RecurrenceRule $rule, mixed $nextOccurrence): ?int
	{
		if ($rule->endType !== RecurrenceEndType::Count)
		{
			return null;
		}

		return $nextOccurrence === null ? 0 : max(0, (int)$rule->endCount - $rule->consumedCount);
	}

	private function mapSeries(array $reminder): array
	{
		$rootNextRemindTs = $this->castDateTime($reminder['REMIND_DATE'] ?? null);
		if (($reminder['TYPE'] ?? null) !== ReminderTable::TYPE_SERIES)
		{
			return [$reminder['RECURRENCE'] ?? null, $reminder['SERIES'] ?? null, $rootNextRemindTs, null];
		}
		if (!is_array($reminder['SERIES'] ?? null))
		{
			throw new UnexpectedValueException('Reminder series aggregate is inconsistent');
		}

		$storedSeries = $reminder['SERIES'];
		$rule = RecurrenceRule::fromSeries($storedSeries);
		$pauseReason = $this->mapPauseReason($storedSeries['PAUSE_REASON'] ?? null);
		$nextBaseSlotAt = $this->castDateTime($storedSeries['NEXT_BASE_SLOT_AT'] ?? null);
		$nextOccurrence = $pauseReason === RecurrencePauseReason::Completed
			? null
			: $this->recurrenceCalculator->nextOccurrence(
				$rule,
				$nextBaseSlotAt,
				(array)($reminder['EXCEPTIONS'] ?? []),
				$this->castDateTime($reminder['TASK_DEADLINE'] ?? null),
			);
		$occurrence = $nextOccurrence?->toArray((int)($reminder['ID'] ?? 0));

		return [
			$rule->toArray(),
			[
				'status' => $pauseReason === null ? 'active' : 'paused',
				'pauseReason' => $pauseReason?->value,
				'consumedCount' => $rule->consumedCount,
				'baseFinished' => $nextBaseSlotAt === null,
				'hasPendingExceptions' => $this->hasPendingExceptions((array)($reminder['EXCEPTIONS'] ?? [])),
				'version' => (int)($storedSeries['VERSION'] ?? 0),
				'nextOccurrence' => $occurrence,
				'summary' => $this->recurrenceSummaryFormatter->format($rule),
				'summaryParts' => $this->recurrenceSummaryFormatter->formatParts($rule),
				'remainingCount' => $this->remainingCount($rule, $nextOccurrence),
			],
			$occurrence['effectiveTs'] ?? null,
			[
				'nextBaseSlotAt' => $nextBaseSlotAt,
				'nextExecutionAt' => $this->castDateTime($storedSeries['NEXT_EXECUTION_AT'] ?? null),
			],
		];
	}

	private function mapPauseReason(mixed $pauseReason): ?RecurrencePauseReason
	{
		return match ($pauseReason)
		{
			SeriesTable::PAUSE_REASON_COMPLETED => RecurrencePauseReason::Completed,
			SeriesTable::PAUSE_REASON_NO_DEADLINE => RecurrencePauseReason::NoDeadline,
			SeriesTable::PAUSE_REASON_DEADLINE_BOUNDARY => RecurrencePauseReason::DeadlineBoundary,
			default => null,
		};
	}

	private function hasPendingExceptions(array $exceptions): bool
	{
		foreach ($exceptions as $exception)
		{
			if (in_array(
				($exception['ACTION'] ?? null),
				[
					ExceptionTable::ACTION_SKIP,
					ExceptionTable::ACTION_OVERRIDE,
					ExceptionTable::ACTION_EARLY_DELIVERED,
				],
				true,
			))
			{
				return true;
			}
		}

		return false;
	}
}
