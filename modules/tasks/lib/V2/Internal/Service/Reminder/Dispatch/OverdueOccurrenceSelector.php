<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder\Dispatch;

use Bitrix\Tasks\Internals\Task\Reminder\ExceptionTable;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceCalculator;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence\RecurrenceRule;
use DateTimeImmutable;
use DateTimeZone;
use Bitrix\Tasks\V2\Internal\Traits\TimestampTrait;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceEndType;

final class OverdueOccurrenceSelector
{
	use TimestampTrait;

	private const MAX_RANGE_QUERIES = 32;

	public function __construct(
		private readonly ReminderDispatchRepository $repository,
		private readonly RecurrenceCalculator $calculator,
	)
	{
	}

	public function buildPlan(
		int $reminderId,
		array $series,
		int $now,
		?int $taskDeadlineTs,
		?array $exceptions = null,
	): array
	{
		$rule = RecurrenceRule::fromSeries($series);
		$nextBaseSlotAt = $this->timestampOrNull($series['NEXT_BASE_SLOT_AT'] ?? null);
		$lostAnchorAt = null;
		$range = ['first' => null, 'last' => null, 'count' => 0];
		if ($nextBaseSlotAt !== null)
		{
			$anchorOrdinal = $this->calculator->ordinalOf($rule, $nextBaseSlotAt);
			if ($anchorOrdinal === null)
			{
				// the consumed part of the grid is unknown, so the series restarts after now without a delivery
				$lostAnchorAt = $nextBaseSlotAt;
				$nextBaseSlotAt = $this->calculator->firstOccurrenceAfter($rule, $now, $taskDeadlineTs)?->originalTs;
			}
			else
			{
				$nextBaseSlotAt = $this->calculator->slotAt($rule, $anchorOrdinal);
				$range = $this->calculator->ordinalRange($rule, $nextBaseSlotAt, $now, $taskDeadlineTs);
			}
		}

		$normalCandidate = null;
		if ($range['count'] > 0)
		{
			$ordinal = $this->findAvailableOrdinal(
				$reminderId,
				$rule,
				(int)$range['first'],
				(int)$range['last'],
				latest: true,
				exceptions: $exceptions,
			);
			if ($ordinal !== null)
			{
				$slotAt = $this->calculator->slotAt($rule, $ordinal);
				$normalCandidate = [
					'kind' => 'base',
					'ordinal' => $ordinal,
					'originalTs' => $slotAt,
					'effectiveTs' => $slotAt,
					'exceptionId' => null,
					'transport' => null,
				];
			}
		}

		$override = $exceptions === null
			? $this->repository->getLatestDueOverride($reminderId, $now)
			: $this->getLatestDueOverride($exceptions, $now);
		$overrideCandidate = $override === null ? null : [
			'kind' => 'override',
			'ordinal' => $this->calculator->lastOrdinalAtOrBefore(
				$rule,
				(int)$override['ORIGINAL_SLOT_AT'],
			),
			'originalTs' => (int)$override['ORIGINAL_SLOT_AT'],
			'effectiveTs' => (int)$override['EFFECTIVE_AT'],
			'exceptionId' => (int)$override['ID'],
			'transport' => $override['TRANSPORT'] ?? null,
			'recipients' => (array)($override['RECIPIENTS'] ?? []),
		];
		$deliveryCandidate = $this->later($normalCandidate, $overrideCandidate);

		$consumedCount = $rule->consumedCount + (int)$range['count'];
		$nextRule = $rule->withConsumedCount($consumedCount);
		if ($range['count'] > 0)
		{
			$lastSlotAt = $this->calculator->slotAt($rule, (int)$range['last']);
			$nextBaseSlotAt = $this->calculator
				->firstOccurrenceAfter($nextRule, $lastSlotAt, $taskDeadlineTs)
				?->originalTs
			;
		}

		return [
			'reminderId' => $reminderId,
			'expectedTaskDeadlineTs' => $taskDeadlineTs,
			'expectedVersion' => (int)($series['VERSION'] ?? 0),
			'expectedNextExecutionAt' => $this->timestampOrNull($series['NEXT_EXECUTION_AT'] ?? null),
			'range' => $range,
			'dueBaseCount' => (int)$range['count'],
			'suppressedBaseCount' => max(
				0,
				(int)$range['count'] - (($deliveryCandidate['kind'] ?? null) === 'base' ? 1 : 0),
			),
			'dueEarlyDeliveredCount' => $exceptions === null
				? $this->repository->countDueExceptionsByAction(
					$reminderId,
					ExceptionTable::ACTION_EARLY_DELIVERED,
					$now,
				)
				: $this->countDueExceptionsByAction(
					$exceptions,
					ExceptionTable::ACTION_EARLY_DELIVERED,
					$now,
				),
			'consumedCount' => $consumedCount,
			'nextBaseSlotAt' => $nextBaseSlotAt,
			'lostAnchorAt' => $lostAnchorAt,
			'deliveryCandidate' => $deliveryCandidate,
			'rule' => $nextRule,
		];
	}

	public function getNextOccurrenceAt(
		int $reminderId,
		RecurrenceRule $rule,
		?int $nextBaseSlotAt,
		?int $taskDeadlineTs,
		?array $exceptions = null,
	): ?int
	{
		$baseAt = null;
		if ($nextBaseSlotAt !== null)
		{
			$range = $this->remainingRange($rule, $nextBaseSlotAt, $taskDeadlineTs);
			if ($range['count'] > 0)
			{
				$ordinal = $this->findAvailableOrdinal(
					$reminderId,
					$rule,
					(int)$range['first'],
					(int)$range['last'],
					latest: false,
					exceptions: $exceptions,
				);
				$baseAt = $ordinal === null ? null : $this->calculator->slotAt($rule, $ordinal);
			}
		}

		$overrideAt = $exceptions === null
			? $this->repository->getEarliestOverrideAt($reminderId)
			: $this->getEarliestOverrideAt($exceptions);

		return match (true)
		{
			$baseAt === null => $overrideAt,
			$overrideAt === null => $baseAt,
			default => min($baseAt, $overrideAt),
		};
	}

	public function getFirstBaseAfter(RecurrenceRule $rule, int $moment, ?int $taskDeadlineTs): ?int
	{
		return $this->calculator->firstOccurrenceAfter($rule, $moment, $taskDeadlineTs)?->originalTs;
	}

	private function findAvailableOrdinal(
		int $reminderId,
		RecurrenceRule $rule,
		int $first,
		int $last,
		bool $latest,
		?array $exceptions = null,
	): ?int
	{
		$edge = $latest ? $last : $first;
		if ($this->getExceptionAt(
			$reminderId,
			$this->calculator->slotAt($rule, $edge),
			$exceptions,
		) === null)
		{
			return $edge;
		}

		$queries = 0;
		while ($first <= $last && $queries < self::MAX_RANGE_QUERIES)
		{
			if ($first === $last)
			{
				$slotAt = $this->calculator->slotAt($rule, $first);

				return $this->getExceptionAt($reminderId, $slotAt, $exceptions) === null ? $first : null;
			}

			$middle = intdiv($first + $last, 2);
			$preferredFirst = $latest ? $middle + 1 : $first;
			$preferredLast = $latest ? $last : $middle;
			$preferredSlots = $preferredLast - $preferredFirst + 1;
			$exceptionCount = $exceptions === null
				? $this->repository->countExceptionsInRange(
					$reminderId,
					$this->calculator->slotAt($rule, $preferredFirst),
					$this->calculator->slotAt($rule, $preferredLast),
				)
				: $this->countExceptionsInRange(
					$exceptions,
					$this->calculator->slotAt($rule, $preferredFirst),
					$this->calculator->slotAt($rule, $preferredLast),
				);
			$queries++;
			if ($exceptionCount < $preferredSlots)
			{
				$first = $preferredFirst;
				$last = $preferredLast;

				continue;
			}

			if ($latest)
			{
				$last = $middle;
			}
			else
			{
				$first = $middle + 1;
			}
		}

		if ($first !== $last)
		{
			return null;
		}

		$slotAt = $this->calculator->slotAt($rule, $first);

		return $this->getExceptionAt($reminderId, $slotAt, $exceptions) === null ? $first : null;
	}

	private function getExceptionAt(int $reminderId, int $originalTs, ?array $exceptions): ?array
	{
		if ($exceptions === null)
		{
			return $this->repository->getExceptionAt($reminderId, $originalTs);
		}

		foreach ($exceptions as $exception)
		{
			if ($this->calculator->isSameSlot((int)($exception['ORIGINAL_SLOT_AT'] ?? 0), $originalTs))
			{
				return $exception;
			}
		}

		return null;
	}

	private function countExceptionsInRange(array $exceptions, int $firstTs, int $lastTs): int
	{
		$firstTs -= RecurrenceCalculator::SLOT_MATCH_TOLERANCE;
		$lastTs += RecurrenceCalculator::SLOT_MATCH_TOLERANCE;

		return count(array_filter(
			$exceptions,
			static function (array $exception) use ($firstTs, $lastTs): bool {
				$originalTs = (int)($exception['ORIGINAL_SLOT_AT'] ?? 0);

				return $originalTs >= $firstTs && $originalTs <= $lastTs;
			},
		));
	}

	private function getLatestDueOverride(array $exceptions, int $now): ?array
	{
		$overrides = array_values(array_filter(
			$exceptions,
			static fn (array $exception): bool => (
				($exception['ACTION'] ?? null) === ExceptionTable::ACTION_OVERRIDE
				&& (int)($exception['EFFECTIVE_AT'] ?? 0) <= $now
			),
		));
		usort(
			$overrides,
			static fn (array $left, array $right): int => [
				(int)($right['EFFECTIVE_AT'] ?? 0),
				(int)($right['ORIGINAL_SLOT_AT'] ?? 0),
				(int)($right['ID'] ?? 0),
			] <=> [
				(int)($left['EFFECTIVE_AT'] ?? 0),
				(int)($left['ORIGINAL_SLOT_AT'] ?? 0),
				(int)($left['ID'] ?? 0),
			],
		);

		return $overrides[0] ?? null;
	}

	private function countDueExceptionsByAction(array $exceptions, string $action, int $now): int
	{
		return count(array_filter(
			$exceptions,
			static fn (array $exception): bool => (
				($exception['ACTION'] ?? null) === $action
				&& (int)($exception['ORIGINAL_SLOT_AT'] ?? 0) <= $now
			),
		));
	}

	private function getEarliestOverrideAt(array $exceptions): ?int
	{
		$effectiveTimestamps = [];
		foreach ($exceptions as $exception)
		{
			if (($exception['ACTION'] ?? null) === ExceptionTable::ACTION_OVERRIDE)
			{
				$effectiveTimestamps[] = (int)($exception['EFFECTIVE_AT'] ?? 0);
			}
		}

		return empty($effectiveTimestamps) ? null : min($effectiveTimestamps);
	}

	private function remainingRange(RecurrenceRule $rule, int $nextBaseSlotAt, ?int $taskDeadlineTs): array
	{
		$boundary = match ($rule->endType)
		{
			RecurrenceEndType::Count => $this->countBoundary($rule, $nextBaseSlotAt),
			RecurrenceEndType::Date => (new DateTimeImmutable(
				(string)$rule->endDate . ' 23:59:59',
				new DateTimeZone($rule->timeZoneId),
			))->getTimestamp(),
			RecurrenceEndType::TaskDeadline => $taskDeadlineTs,
			default => null,
		};
		if ($boundary === null)
		{
			return ['first' => null, 'last' => null, 'count' => 0];
		}

		return $this->calculator->ordinalRange($rule, $nextBaseSlotAt, $boundary, $taskDeadlineTs);
	}

	private function countBoundary(RecurrenceRule $rule, int $nextBaseSlotAt): int
	{
		$first = $this->calculator->lastOrdinalAtOrBefore($rule, $nextBaseSlotAt);
		$remaining = max(0, (int)$rule->endCount - $rule->consumedCount);
		$lastRepresentable = $this->calculator->lastRepresentableOrdinal($rule);
		$distance = max(0, $remaining - 1);
		$last = $distance >= $lastRepresentable - $first
			? $lastRepresentable
			: $first + $distance;

		return $this->calculator->slotAt($rule, $last);
	}

	private function later(?array $base, ?array $override): ?array
	{
		if ($base === null)
		{
			return $override;
		}
		if ($override === null)
		{
			return $base;
		}

		return $override['effectiveTs'] >= $base['effectiveTs'] ? $override : $base;
	}
}
