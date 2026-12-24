<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Trigger\Schedule;

use Bitrix\Bizproc\Internal\Entity\Trigger\TriggerSchedule;
use Bitrix\Bizproc\Internal\Repository\TriggerScheduleRepository\TriggerScheduleRepository;
use Bitrix\Bizproc\Internal\Service\Trigger\Messenger\Entity\ScheduledTriggerMessage;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Messenger\Entity\ProcessingParam\DelayParam;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Recurr\Exception\InvalidArgument;
use Recurr\Exception\InvalidRRule;
use Recurr\Exception\InvalidWeekday;

class ScheduleRunnerService
{
	private const DEFAULT_LIMIT = 200;
	private const SCHEDULED_TRIGGER_QUEUE = 'scheduled_trigger_queue';
	private const TIMEZONE = 'UTC';

	public function __construct(
		private readonly ScheduleCalculator $calculator,
		private readonly TriggerScheduleRepository $repository,
		private readonly ScheduleSpreadAllocator $spreadAllocator = new ScheduleSpreadAllocator(),
	)
	{
	}

	/**
	 * @param int $limit
	 *
	 * @return int number of schedules run; a flagged one is left due when the slots are not reserved
	 * @throws InvalidArgument
	 * @throws InvalidRRule
	 * @throws InvalidWeekday
	 * @throws PersistenceException
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function runDueSchedules(int $limit = self::DEFAULT_LIMIT): int
	{
		$now = $this->getCurrentDateTimeInUTC();

		$schedules = $this->repository->getDueSchedules($now, $limit);
		if ($schedules->isEmpty())
		{
			return 0;
		}

		$flaggedCount = 0;
		foreach ($schedules as $schedule)
		{
			$flaggedCount += $this->isSpreadable($schedule) ? 1 : 0;
		}
		// the slots are reserved before any message is sent: the lock is not held while the queue is written
		$reserve = $this->spreadAllocator->allocate($flaggedCount);

		$runCount = 0;
		$usedCount = 0;
		try
		{
			foreach ($schedules as $schedule)
			{
				if (!$this->isSpreadable($schedule))
				{
					$this->runSchedule($schedule, $now, null);
					$runCount++;

					continue;
				}

				// without the slots NEXT_RUN_AT stays due, and the next pass takes the schedule
				if ($reserve !== null)
				{
					if ($this->runSchedule($schedule, $now, $reserve['slots'][$usedCount] ?? null))
					{
						$usedCount++;
					}
					$runCount++;
				}
			}
		}
		finally
		{
			if ($reserve !== null)
			{
				$this->spreadAllocator->release($reserve, $usedCount);
			}
		}

		return $runCount;
	}

	private function isSpreadable(TriggerSchedule $schedule): bool
	{
		return
			$schedule->getScheduleData()?->spreadStart === true
			&& $schedule->getNextRunAt() !== null
			&& $schedule->getId() !== null
		;
	}

	/**
	 * @param TriggerSchedule $schedule
	 * @param DateTime $now
	 * @param array{slot: int, delay: int}|null $slot the slot reserved for a schedule that spreads its start
	 *
	 * @return bool whether the message is sent
	 * @throws ArgumentException
	 * @throws InvalidArgument
	 * @throws InvalidRRule
	 * @throws InvalidWeekday
	 * @throws SystemException
	 * @throws SqlQueryException
	 */
	private function runSchedule(TriggerSchedule $schedule, DateTime $now, ?array $slot): bool
	{
		$scheduleData = $schedule->getScheduleData();
		$scheduledAt = $schedule->getNextRunAt();

		if ($scheduledAt === null)
		{
			return false;
		}

		if ($schedule->getId() === null)
		{
			return false;
		}

		$message = new ScheduledTriggerMessage(
			templateId: $schedule->getTemplateId(),
			triggerName: $schedule->getTriggerName(),
			scheduledAt: $scheduledAt->format(DATE_ATOM),
			spreadSlot: $slot['slot'] ?? null,
		);

		$isSent = false;
		try
		{
			$this->sendMessage($message, $slot === null ? [] : [new DelayParam($slot['delay'])]);
			$isSent = true;
		}
		catch (\Throwable)
		{
		}

		$nextRunAt = $this->calculator->calculateNextRunAt($scheduleData->toArray(), $now);
		$this->repository->actualizeSchedule($schedule->getId(), $scheduledAt, $now, $nextRunAt);

		return $isSent;
	}

	/**
	 * @param DelayParam[] $params
	 */
	protected function sendMessage(ScheduledTriggerMessage $message, array $params): void
	{
		$message->send(self::SCHEDULED_TRIGGER_QUEUE, $params);
	}

	/**
	 * Calculates the next optimal time for the agent to run,
	 *
	 * @return DateTime|null
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function getNextAgentRunAt(): ?DateTime
	{
		$nearest = $this->repository->getNearestNextRunAt();
		if ($nearest === null)
		{
			return null;
		}

		$nextRunAt = DateTime::createFromTimestamp($nearest->getTimestamp());
		$nextRunAt->setTimeZone(new \DateTimeZone(self::TIMEZONE));

		return $nextRunAt;
	}

	/**
	 * @return DateTime
	 */
	public function getCurrentDateTimeInUTC(): DateTime
	{
		$now = new DateTime();
		$now->setTimeZone(new \DateTimeZone(self::TIMEZONE));

		return $now;
	}
}
