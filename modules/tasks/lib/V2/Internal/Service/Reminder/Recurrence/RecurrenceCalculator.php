<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence;

use Bitrix\Tasks\Internals\Task\Reminder\ExceptionTable;
use DateTimeImmutable;
use DateTimeZone;
use Bitrix\Tasks\V2\Internal\Traits\TimestampTrait;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceEndType;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder\RecurrenceFrequency;
use OutOfRangeException;

final class RecurrenceCalculator
{
	use TimestampTrait;

	/**
	 * Stored slot moments are server-local DATETIME values, so a time zone database update, a server zone change
	 * or an ambiguous DST hour moves them off the grid. Slots are at least 22 hours apart, so a stored moment
	 * within this distance belongs to exactly one slot.
	 */
	public const SLOT_MATCH_TOLERANCE = 21600;

	private const DAYS_IN_WEEK = 7;
	private const SECONDS_IN_DAY = 86400;
	private const CORRECTION_LIMIT = 8;

	private array $forwardDateLineGapsByTimeZone = [];

	public function slotAt(RecurrenceRule $rule, int $ordinal): int
	{
		$ordinal = max(0, $ordinal);
		if ($ordinal > $this->lastRepresentableOrdinal($rule))
		{
			throw new OutOfRangeException('Recurrence ordinal exceeds the representable date range');
		}

		return match ($rule->frequency)
		{
			RecurrenceFrequency::Weekly => $this->weeklySlotAt($rule, $ordinal),
			RecurrenceFrequency::Monthly => $this->monthlySlotAt($rule, $ordinal),
			default => $this->dailySlotAt($rule, $ordinal),
		};
	}

	public function lastOrdinalAtOrBefore(RecurrenceRule $rule, int $moment): int
	{
		$lastRepresentableOrdinal = $this->lastRepresentableOrdinal($rule);
		if ($lastRepresentableOrdinal < 0)
		{
			return -1;
		}

		$guess = match ($rule->frequency)
		{
			RecurrenceFrequency::Weekly => $this->weeklyOrdinalGuess($rule, $moment),
			RecurrenceFrequency::Monthly => $this->monthlyOrdinalGuess($rule, $moment),
			default => $this->dailyOrdinalGuess($rule, $moment),
		};
		$guess = min($guess, $lastRepresentableOrdinal);

		return $this->correctLastOrdinal($rule, $moment, $guess);
	}

	public function lastOrdinalBefore(RecurrenceRule $rule, int $moment): int
	{
		if ($moment === PHP_INT_MIN)
		{
			return -1;
		}

		return $this->lastOrdinalAtOrBefore($rule, $moment - 1);
	}

	public function lastRepresentableOrdinal(RecurrenceRule $rule): int
	{
		return match ($rule->frequency)
		{
			RecurrenceFrequency::Weekly => $this->lastRepresentableWeeklyOrdinal($rule),
			RecurrenceFrequency::Monthly => $this->lastRepresentableMonthlyOrdinal($rule),
			default => $this->lastRepresentableDailyOrdinal($rule),
		};
	}

	public function ordinalOf(RecurrenceRule $rule, int $slotTs): ?int
	{
		$before = $this->lastOrdinalAtOrBefore($rule, $slotTs);
		if ($before >= 0 && $this->slotAt($rule, $before) === $slotTs)
		{
			return $before;
		}

		$nearest = null;
		$nearestDistance = self::SLOT_MATCH_TOLERANCE + 1;
		$lastRepresentableOrdinal = $this->lastRepresentableOrdinal($rule);
		foreach ([$before, $before + 1] as $ordinal)
		{
			if ($ordinal < 0 || $ordinal > $lastRepresentableOrdinal)
			{
				continue;
			}

			$distance = abs($this->slotAt($rule, $ordinal) - $slotTs);
			if ($distance < $nearestDistance)
			{
				$nearest = $ordinal;
				$nearestDistance = $distance;
			}
		}

		return $nearest;
	}

	public function isSameSlot(int $storedTs, int $slotTs): bool
	{
		return abs($storedTs - $slotTs) <= self::SLOT_MATCH_TOLERANCE;
	}

	public function ordinalRange(
		RecurrenceRule $rule,
		int $firstSlotAt,
		int $lastMoment,
		?int $taskDeadlineTs = null,
		?int $remainingCount = null,
	): array
	{
		$first = $this->ordinalOf($rule, $firstSlotAt);
		if ($first === null)
		{
			return $this->emptyRange();
		}

		$boundary = $lastMoment;
		if ($rule->endType === RecurrenceEndType::Date && $rule->endDate !== null)
		{
			$boundary = min($boundary, $this->localEndOfDay($rule->endDate, $rule->timeZoneId));
		}
		elseif ($rule->endType === RecurrenceEndType::TaskDeadline)
		{
			if ($taskDeadlineTs === null)
			{
				return $this->emptyRange();
			}

			$boundary = min($boundary, $taskDeadlineTs);
		}

		$last = $this->lastOrdinalAtOrBefore($rule, $boundary);
		if ($rule->endType === RecurrenceEndType::Count)
		{
			$available = $remainingCount ?? max(0, (int)$rule->endCount - $rule->consumedCount);
			if ($available <= 0)
			{
				return $this->emptyRange();
			}

			$last = min(
				$last,
				$this->addOrdinalDistance($first, $available - 1, $this->lastRepresentableOrdinal($rule)),
			);
		}

		return $this->range($first, $last);
	}

	public function firstOccurrenceAfter(
		RecurrenceRule $rule,
		int $moment,
		?int $taskDeadlineTs = null,
	): ?Occurrence
	{
		$ordinal = $this->lastOrdinalAtOrBefore($rule, $moment) + 1;
		$isCountExhausted
			= $rule->endType === RecurrenceEndType::Count
			&& (int)$rule->endCount - $rule->consumedCount <= 0;
		if ($ordinal > $this->lastRepresentableOrdinal($rule) || $isCountExhausted)
		{
			return null;
		}

		$originalTs = $this->slotAt($rule, $ordinal);
		if (
			$rule->endType !== RecurrenceEndType::Count
			&& !$this->isInsideEnd($rule, $ordinal, $originalTs, $taskDeadlineTs)
		)
		{
			return null;
		}

		return new Occurrence($ordinal, $originalTs, $originalTs);
	}

	public function nextOccurrence(
		RecurrenceRule $rule,
		?int $nextBaseSlotAt,
		array $exceptions = [],
		?int $taskDeadlineTs = null,
	): ?Occurrence
	{
		$reservedOrdinals = [];
		$override = null;
		foreach ($exceptions as $exception)
		{
			$originalTs = $this->timestamp($exception['ORIGINAL_SLOT_AT'] ?? null);
			$effectiveTs = $this->timestamp($exception['EFFECTIVE_AT'] ?? null);
			$action = (string)($exception['ACTION'] ?? '');
			$reservedOrdinal = $this->ordinalOf($rule, $originalTs);
			if ($reservedOrdinal !== null)
			{
				$reservedOrdinals[$reservedOrdinal] = true;
			}

			if ($action === ExceptionTable::ACTION_OVERRIDE)
			{
				$ordinal = $reservedOrdinal ?? max(0, $this->lastOrdinalAtOrBefore($rule, $originalTs));

				$candidate = new Occurrence($ordinal, $originalTs, $effectiveTs, true);
				if ($override === null || $candidate->effectiveTs < $override->effectiveTs)
				{
					$override = $candidate;
				}
			}
		}

		$base = null;
		if ($nextBaseSlotAt !== null)
		{
			$ordinal = $this->ordinalOf($rule, $nextBaseSlotAt);
			if ($ordinal !== null)
			{
				$remainingCount = $rule->endType === RecurrenceEndType::Count
					? max(0, (int)$rule->endCount - $rule->consumedCount)
					: null;
				$lastOrdinal = match (true)
				{
					$remainingCount === null => $this->lastRepresentableOrdinal($rule),
					$remainingCount === 0 => $ordinal - 1,
					default => $this->addOrdinalDistance(
						$ordinal,
						$remainingCount - 1,
						$this->lastRepresentableOrdinal($rule),
					),
				};

				for ($checks = 0; $checks <= count($exceptions); $checks++, $ordinal++)
				{
					if ($ordinal > $lastOrdinal)
					{
						break;
					}

					$originalTs = $this->slotAt($rule, $ordinal);
					if (!$this->isInsideEnd($rule, $ordinal, $originalTs, $taskDeadlineTs, $lastOrdinal))
					{
						break;
					}

					if (!isset($reservedOrdinals[$ordinal]))
					{
						$base = new Occurrence($ordinal, $originalTs, $originalTs);

						break;
					}
				}
			}
		}

		$next = match (true)
		{
			$base === null => $override,
			$override === null => $base,
			$override->effectiveTs <= $base->effectiveTs => $override,
			default => $base,
		};

		return $next;
	}

	private function dailySlotAt(RecurrenceRule $rule, int $ordinal): int
	{
		$dateOffset = $ordinal * $rule->interval;
		$dateOffset += $this->dailyCorrectionDays($rule, $dateOffset);
		$start = new DateTimeImmutable($rule->startDate, new DateTimeZone('UTC'));
		$date = $start
			->modify('+' . $dateOffset . ' days')
			->format('Y-m-d')
		;

		return $this->localTimestamp($date, $rule->localTimeSeconds, $rule->timeZoneId);
	}

	private function weeklySlotAt(RecurrenceRule $rule, int $ordinal): int
	{
		$weekDays = $this->normalizedWeekDays($rule);
		$start = new DateTimeImmutable($rule->startDate, new DateTimeZone($rule->timeZoneId));
		$startDay = (int)$start->format('N');
		$firstWeekDays = array_values(array_filter($weekDays, static fn (int $day): bool => $day >= $startDay));
		$weekMonday = $start->modify('-' . ($startDay - 1) . ' days');

		if ($ordinal < count($firstWeekDays))
		{
			$block = 0;
			$day = $firstWeekDays[$ordinal];
		}
		else
		{
			$ordinal -= count($firstWeekDays);
			$block = intdiv($ordinal, count($weekDays)) + 1;
			$day = $weekDays[$ordinal % count($weekDays)];
		}

		$date = $weekMonday
			->modify('+' . ($block * $rule->interval) . ' weeks')
			->modify('+' . ($day - 1) . ' days')
			->format('Y-m-d')
		;

		return $this->localTimestamp($date, $rule->localTimeSeconds, $rule->timeZoneId);
	}

	private function monthlySlotAt(RecurrenceRule $rule, int $ordinal): int
	{
		$start = new DateTimeImmutable($rule->startDate, new DateTimeZone($rule->timeZoneId));
		$firstBlock = $this->monthlyFirstBlock($rule);
		$monthOffset = ($firstBlock + $ordinal) * $rule->interval;
		$monthIndex = ((int)$start->format('Y')) * 12 + (int)$start->format('n') - 1 + $monthOffset;
		$year = intdiv($monthIndex, 12);
		$month = $monthIndex % 12 + 1;
		$date = $this->monthlyDate($rule, $year, $month);

		return $this->localTimestamp($date, $rule->localTimeSeconds, $rule->timeZoneId);
	}

	private function dailyOrdinalGuess(RecurrenceRule $rule, int $moment): int
	{
		$zone = new DateTimeZone($rule->timeZoneId);
		$start = new DateTimeImmutable($rule->startDate, $zone);
		$momentDate = (new DateTimeImmutable('@' . $moment))->setTimezone($zone)->setTime(0, 0);
		$days = (int)$start->diff($momentDate)->format('%r%a');

		return $days < 0 ? -1 : intdiv($days, $rule->interval);
	}

	private function weeklyOrdinalGuess(RecurrenceRule $rule, int $moment): int
	{
		$zone = new DateTimeZone($rule->timeZoneId);
		$start = new DateTimeImmutable($rule->startDate, $zone);
		$startDay = (int)$start->format('N');
		$startMonday = $start->modify('-' . ($startDay - 1) . ' days');
		$momentDate = (new DateTimeImmutable('@' . $moment))->setTimezone($zone)->setTime(0, 0);
		$momentMonday = $momentDate->modify('-' . ((int)$momentDate->format('N') - 1) . ' days');
		$days = (int)$startMonday->diff($momentMonday)->format('%r%a');
		if ($days < 0)
		{
			return -1;
		}

		$weekDays = $this->normalizedWeekDays($rule);
		$firstCount = count(array_filter($weekDays, static fn (int $day): bool => $day >= $startDay));
		$weeks = intdiv($days, self::DAYS_IN_WEEK);
		$eligibleBlocks = intdiv($weeks, $rule->interval);

		return $firstCount + $eligibleBlocks * count($weekDays) - 1;
	}

	private function monthlyOrdinalGuess(RecurrenceRule $rule, int $moment): int
	{
		$zone = new DateTimeZone($rule->timeZoneId);
		$start = new DateTimeImmutable($rule->startDate, $zone);
		$localMoment = (new DateTimeImmutable('@' . $moment))->setTimezone($zone);
		$months = ((int)$localMoment->format('Y') - (int)$start->format('Y')) * 12
			+ (int)$localMoment->format('n') - (int)$start->format('n');
		$block = intdiv(max(0, $months), $rule->interval) - $this->monthlyFirstBlock($rule);

		return $months < 0 ? -1 : $block;
	}

	private function monthlyFirstBlock(RecurrenceRule $rule): int
	{
		$year = (int)substr($rule->startDate, 0, 4);
		$month = (int)substr($rule->startDate, 5, 2);
		$firstDate = $this->monthlyDate($rule, $year, $month);

		return $firstDate < $rule->startDate ? 1 : 0;
	}

	private function monthlyDate(RecurrenceRule $rule, int $year, int $month): string
	{
		$firstDay = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
		$lastDay = (int)$firstDay->format('t');
		if (!$rule->isMonthlyRelative())
		{
			return sprintf('%04d-%02d-%02d', $year, $month, min($rule->getMonthDay(), $lastDay));
		}

		$weekDay = (int)$rule->monthlyWeekDay + 1;
		if ($rule->monthlyWeekDayNum === RecurrenceRule::MONTHLY_WEEK_LAST)
		{
			$lastDate = $firstDay->setDate($year, $month, $lastDay);
			$day = $lastDay - (((int)$lastDate->format('N') - $weekDay + self::DAYS_IN_WEEK) % self::DAYS_IN_WEEK);

			return sprintf('%04d-%02d-%02d', $year, $month, $day);
		}

		$offset = ($weekDay - (int)$firstDay->format('N') + self::DAYS_IN_WEEK) % self::DAYS_IN_WEEK;
		$day = 1 + $offset + (int)$rule->monthlyWeekDayNum * self::DAYS_IN_WEEK;

		return sprintf('%04d-%02d-%02d', $year, $month, $day);
	}

	private function correctLastOrdinal(RecurrenceRule $rule, int $moment, int $guess): int
	{
		$guess = max(-1, $guess);
		$lastRepresentableOrdinal = $this->lastRepresentableOrdinal($rule);
		for ($i = 0; $guess >= 0 && $this->slotAt($rule, $guess) > $moment && $i < self::CORRECTION_LIMIT; $i++)
		{
			$guess--;
		}

		for (
			$i = 0;
			$guess < $lastRepresentableOrdinal
				&& $this->slotAt($rule, $guess + 1) <= $moment
				&& $i < self::CORRECTION_LIMIT;
			$i++
		)
		{
			$guess++;
		}

		return $guess;
	}

	private function isInsideEnd(
		RecurrenceRule $rule,
		int $ordinal,
		int $originalTs,
		?int $taskDeadlineTs,
		?int $lastCountOrdinal = null,
	): bool
	{
		return match ($rule->endType)
		{
			RecurrenceEndType::Count => $ordinal <= ($lastCountOrdinal ?? (int)$rule->endCount - 1),
			RecurrenceEndType::Date => $this->localDate($originalTs, $rule->timeZoneId) <= (string)$rule->endDate,
			RecurrenceEndType::TaskDeadline => $taskDeadlineTs !== null && $originalTs <= $taskDeadlineTs,
			default => false,
		};
	}

	private function normalizedWeekDays(RecurrenceRule $rule): array
	{
		$weekDays = $rule->getWeekDays();

		return $weekDays ?: [1];
	}

	private function localTimestamp(string $date, int $seconds, string $timeZoneId): int
	{
		$hours = intdiv($seconds, 3600);
		$minutes = intdiv($seconds % 3600, 60);
		$remainingSeconds = $seconds % 60;
		$local = sprintf('%s %02d:%02d:%02d', $date, $hours, $minutes, $remainingSeconds);
		$zone = new DateTimeZone($timeZoneId);
		$naiveTs = gmmktime(
			$hours,
			$minutes,
			$remainingSeconds,
			(int)substr($date, 5, 2),
			(int)substr($date, 8, 2),
			(int)substr($date, 0, 4),
		);
		$offsets = [];
		foreach ($zone->getTransitions($naiveTs - 172800, $naiveTs + 172800) ?: [] as $transition)
		{
			$offsets[(int)$transition['offset']] = true;
		}

		$matches = [];
		foreach (array_keys($offsets) as $offset)
		{
			$candidate = $naiveTs - $offset;
			if ((new DateTimeImmutable('@' . $candidate))->setTimezone($zone)->format('Y-m-d H:i:s') === $local)
			{
				$matches[] = $candidate;
			}
		}

		if (!empty($matches))
		{
			return max($matches);
		}

		return (new DateTimeImmutable($local, $zone))->getTimestamp();
	}

	private function localEndOfDay(string $date, string $timeZoneId): int
	{
		return $this->localTimestamp($date, 86399, $timeZoneId);
	}

	private function localDate(int $timestamp, string $timeZoneId): string
	{
		return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone($timeZoneId))->format('Y-m-d');
	}

	private function range(int $first, int $last): array
	{
		return $last < $first
			? $this->emptyRange()
			: ['first' => $first, 'last' => $last, 'count' => $last - $first + 1];
	}

	private function emptyRange(): array
	{
		return ['first' => null, 'last' => null, 'count' => 0];
	}

	private function lastRepresentableDailyOrdinal(RecurrenceRule $rule): int
	{
		$start = new DateTimeImmutable($rule->startDate, new DateTimeZone('UTC'));
		$lastDate = new DateTimeImmutable(RecurrenceRule::MAX_LOCAL_DATE, new DateTimeZone('UTC'));
		$days = (int)$start->diff($lastDate)->format('%a');
		if ($rule->interval !== 1)
		{
			return intdiv($days, $rule->interval);
		}

		$correction = $this->dailyCorrectionDays($rule, $days);

		return $days - $correction;
	}

	private function lastRepresentableWeeklyOrdinal(RecurrenceRule $rule): int
	{
		$weekDays = $this->normalizedWeekDays($rule);
		$zone = new DateTimeZone($rule->timeZoneId);
		$start = new DateTimeImmutable($rule->startDate, $zone);
		$lastDate = new DateTimeImmutable(RecurrenceRule::MAX_LOCAL_DATE, $zone);
		$startDay = (int)$start->format('N');
		$lastDay = (int)$lastDate->format('N');
		$startMonday = $start->modify('-' . ($startDay - 1) . ' days');
		$lastMonday = $lastDate->modify('-' . ($lastDay - 1) . ' days');
		if ($startMonday->getTimestamp() === $lastMonday->getTimestamp())
		{
			$count = count(array_filter(
				$weekDays,
				static fn (int $day): bool => $day >= $startDay && $day <= $lastDay,
			));

			return $count - 1;
		}

		$firstCount = count(array_filter($weekDays, static fn (int $day): bool => $day >= $startDay));
		$weeks = intdiv((int)$startMonday->diff($lastMonday)->format('%a'), self::DAYS_IN_WEEK);
		$lastBlock = intdiv($weeks, $rule->interval);
		if ($lastBlock < 1)
		{
			return $firstCount - 1;
		}

		$count = $firstCount + ($lastBlock - 1) * count($weekDays);
		$lastBlockMonday = $startMonday->modify('+' . ($lastBlock * $rule->interval) . ' weeks');
		$count += $lastBlockMonday->getTimestamp() === $lastMonday->getTimestamp()
			? count(array_filter($weekDays, static fn (int $day): bool => $day <= $lastDay))
			: count($weekDays);

		return $count - 1;
	}

	private function lastRepresentableMonthlyOrdinal(RecurrenceRule $rule): int
	{
		$startYear = (int)substr($rule->startDate, 0, 4);
		$startMonth = (int)substr($rule->startDate, 5, 2);
		$months = (9999 - $startYear) * 12 + 12 - $startMonth;
		$lastBlock = intdiv($months, $rule->interval);

		return $lastBlock - $this->monthlyFirstBlock($rule);
	}

	private function dailyCorrectionDays(RecurrenceRule $rule, int $dateOffset): int
	{
		if ($rule->interval !== 1 || $dateOffset <= 0)
		{
			return 0;
		}

		$start = new DateTimeImmutable($rule->startDate, new DateTimeZone('UTC'));
		$correction = 0;
		foreach ($this->forwardDateLineGaps($rule->timeZoneId) as [$gapStart, $gapEnd])
		{
			$missingDate = (new DateTimeImmutable('@' . ($gapStart - $rule->localTimeSeconds)))
				->setTime(0, 0)
			;
			$missingAt = $missingDate->getTimestamp() + $rule->localTimeSeconds;
			if ($missingAt < $gapStart)
			{
				$missingDate = $missingDate->modify('+1 day');
				$missingAt += self::SECONDS_IN_DAY;
			}

			while ($missingAt < $gapEnd)
			{
				$missingDateOffset = (int)$start->diff($missingDate)->format('%r%a');
				if ($missingDateOffset >= 0 && $missingDateOffset < $dateOffset + $correction)
				{
					$correction++;
				}

				$missingDate = $missingDate->modify('+1 day');
				$missingAt += self::SECONDS_IN_DAY;
			}
		}

		return $correction;
	}

	private function forwardDateLineGaps(string $timeZoneId): array
	{
		if (isset($this->forwardDateLineGapsByTimeZone[$timeZoneId]))
		{
			return $this->forwardDateLineGapsByTimeZone[$timeZoneId];
		}

		$gaps = [];
		$previousOffset = null;
		$zone = new DateTimeZone($timeZoneId);
		foreach ($zone->getTransitions() ?: [] as $transition)
		{
			$offset = (int)$transition['offset'];
			if ($previousOffset !== null && $offset - $previousOffset >= self::SECONDS_IN_DAY)
			{
				$gaps[] = [
					(int)$transition['ts'] + $previousOffset,
					(int)$transition['ts'] + $offset,
				];
			}

			$previousOffset = $offset;
		}
		$this->forwardDateLineGapsByTimeZone[$timeZoneId] = $gaps;

		return $gaps;
	}

	private function addOrdinalDistance(int $ordinal, int $distance, int $lastRepresentableOrdinal): int
	{
		if ($ordinal >= $lastRepresentableOrdinal || $distance >= $lastRepresentableOrdinal - $ordinal)
		{
			return $lastRepresentableOrdinal;
		}

		return $ordinal + $distance;
	}
}
