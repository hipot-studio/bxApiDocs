<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\AiAssistant\ScheduledTask\Dto\ScheduleSpec;
use Bitrix\AiAssistant\ScheduledTask\Enum\ScheduleType;
use Bitrix\Main\Type\DateTime;

final class ScheduleCalculator
{
	public function calculateNext(ScheduleSpec $schedule, DateTime $reference): ?DateTime
	{
		$timezone = new \DateTimeZone($schedule->timezone);

		return match ($schedule->type)
		{
			ScheduleType::Once => $this->calculateOnce($schedule, $reference, $timezone),
			ScheduleType::Daily => $this->calculateDaily($schedule, $reference, $timezone),
			ScheduleType::Weekly => $this->calculateWeekly($schedule, $reference, $timezone),
			ScheduleType::Monthly => $this->calculateMonthly($schedule, $reference, $timezone),
		};
	}

	private function calculateOnce(
		ScheduleSpec $schedule,
		DateTime $reference,
		\DateTimeZone $timezone,
	): ?DateTime
	{
		$localAt = (string)$schedule->localAt;
		$candidate = $this->resolveLocalMoment(
			substr($localAt, 0, 10),
			substr($localAt, 11, 5),
			$timezone,
		);

		return $candidate->getTimestamp() > $reference->getTimestamp()
			? $this->toBitrixDateTime($candidate)
			: null;
	}

	private function calculateDaily(
		ScheduleSpec $schedule,
		DateTime $reference,
		\DateTimeZone $timezone,
	): DateTime
	{
		$referenceTimestamp = $reference->getTimestamp();
		$localReference = $this->toLocalDateTime($reference, $timezone);
		$date = $localReference->setTime(0, 0);

		while (true)
		{
			$candidate = $this->resolveLocalMoment($date->format('Y-m-d'), (string)$schedule->time, $timezone);
			if ($candidate->getTimestamp() > $referenceTimestamp)
			{
				return $this->toBitrixDateTime($candidate);
			}

			$date = $date->modify('+1 day');
		}
	}

	private function calculateWeekly(
		ScheduleSpec $schedule,
		DateTime $reference,
		\DateTimeZone $timezone,
	): DateTime
	{
		$referenceTimestamp = $reference->getTimestamp();
		$date = $this->toLocalDateTime($reference, $timezone)->setTime(0, 0);

		while (true)
		{
			if (in_array((int)$date->format('N'), $schedule->weekdays, true))
			{
				$candidate = $this->resolveLocalMoment(
					$date->format('Y-m-d'),
					(string)$schedule->time,
					$timezone,
				);
				if ($candidate->getTimestamp() > $referenceTimestamp)
				{
					return $this->toBitrixDateTime($candidate);
				}
			}

			$date = $date->modify('+1 day');
		}
	}

	private function calculateMonthly(
		ScheduleSpec $schedule,
		DateTime $reference,
		\DateTimeZone $timezone,
	): DateTime
	{
		$referenceTimestamp = $reference->getTimestamp();
		$localReference = $this->toLocalDateTime($reference, $timezone);
		$month = new \DateTimeImmutable($localReference->format('Y-m-01 00:00'), $timezone);
		$day = (int)$schedule->day;

		while (true)
		{
			$year = (int)$month->format('Y');
			$monthNumber = (int)$month->format('n');
			if (checkdate($monthNumber, $day, $year))
			{
				$candidate = $this->resolveLocalMoment(
					sprintf('%04d-%02d-%02d', $year, $monthNumber, $day),
					(string)$schedule->time,
					$timezone,
				);
				if ($candidate->getTimestamp() > $referenceTimestamp)
				{
					return $this->toBitrixDateTime($candidate);
				}
			}

			$month = $month->modify('first day of next month');
		}
	}

	private function resolveLocalMoment(
		string $date,
		string $time,
		\DateTimeZone $timezone,
	): \DateTimeImmutable
	{
		$localValue = $date . ' ' . $time;
		$wallClock = \DateTimeImmutable::createFromFormat(
			'!Y-m-d H:i',
			$localValue,
			new \DateTimeZone('UTC'),
		);
		if ($wallClock === false)
		{
			throw new \LogicException('Validated local time cannot be parsed');
		}

		$wallTimestamp = $wallClock->getTimestamp();
		$transitions = $timezone->getTransitions($wallTimestamp - 172800, $wallTimestamp + 172800);
		if ($transitions === false || $transitions === [])
		{
			throw new \LogicException('Timezone transitions are unavailable');
		}

		$candidateTimestamps = [];
		foreach (array_unique(array_column($transitions, 'offset')) as $offset)
		{
			$candidateTimestamp = $wallTimestamp - (int)$offset;
			$candidate = (new \DateTimeImmutable('@' . $candidateTimestamp))->setTimezone($timezone);
			if ($candidate->format('Y-m-d H:i') === $localValue)
			{
				$candidateTimestamps[] = $candidateTimestamp;
			}
		}

		if ($candidateTimestamps !== [])
		{
			sort($candidateTimestamps, SORT_NUMERIC);

			return new \DateTimeImmutable('@' . $candidateTimestamps[0]);
		}

		$previousOffset = (int)$transitions[0]['offset'];
		foreach (array_slice($transitions, 1) as $transition)
		{
			$newOffset = (int)$transition['offset'];
			$transitionTimestamp = (int)$transition['ts'];
			if (
				$newOffset > $previousOffset
				&& $wallTimestamp >= $transitionTimestamp + $previousOffset
				&& $wallTimestamp < $transitionTimestamp + $newOffset
			)
			{
				return new \DateTimeImmutable('@' . $transitionTimestamp);
			}

			$previousOffset = $newOffset;
		}

		throw new \LogicException('Local time cannot be resolved');
	}

	private function toLocalDateTime(DateTime $value, \DateTimeZone $timezone): \DateTimeImmutable
	{
		return (new \DateTimeImmutable('@' . $value->getTimestamp()))->setTimezone($timezone);
	}

	private function toBitrixDateTime(\DateTimeImmutable $value): DateTime
	{
		return DateTime::createFromTimestamp($value->getTimestamp())
			->setTimeZone(new \DateTimeZone('UTC'))
		;
	}
}
