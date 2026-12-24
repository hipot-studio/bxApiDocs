<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Trigger\Schedule;

/**
 * Lets flagged schedules of the whole portal start one by one, no faster than the configured number of starts per
 * minute.
 *
 * The runner sends the messages for the slots of the portal, a step apart, so that they come one by one. The queue
 * may hand them out later and together all the same, so the receiver admits a start only a step after the end of the
 * previous one and puts any other message off till then. The order of the starts is not kept, the pace is.
 *
 * The state is one record of the next free slot, the previous start, the lease of a start in progress with the mark
 * of its owner and the count of the messages put off. It is changed under a named lock, held only while the record is
 * read and written: once by a pass of the runner, once by a check of a message and once by the end of a start. A pass
 * whose messages are not all sent gives the rest of its slots back. A receiver holds a portion of the queue while it
 * checks a message and ends a start, so it waits for the lock a moment only: a check puts the message off when the
 * lock is busy, and an end not recorded leaves its lease to stand for it.
 */
final class ScheduleSpreadAllocator
{
	public const MODULE_ID = 'bizproc';
	public const OPTION_RATE = 'schedule_spread_starts_per_minute';
	public const DEFAULT_RATE = 5;

	// a message put off spreads its next check over as many steps as messages wait, but no more than this
	private const SPREAD_STEPS_LIMIT = 300;
	// an admitted start holds the next one this long at most, should its worker fall before it ends
	private const START_LEASE = 60;
	private const RECEIVER_LOCK_TIMEOUT = 1;

	private const KEY_NEXT_SLOT = 'nextSlot';
	private const KEY_LAST_START = 'lastStart';
	private const KEY_STARTING_UNTIL = 'startingUntil';
	private const KEY_STARTING_ID = 'startingId';
	private const KEY_WAITING = 'waiting';
	private const KEY_WAITING_AT = 'waitingAt';

	/**
	 * @param \Closure(): int|null $clock unix time; the current time when null
	 * @param \Closure(int, int): int|null $random a random number between the two given ones; random_int() when null
	 * @param \Closure(): ?string|null $rate the raw value of the rate; the value of the portal in the options table
	 *     when null
	 */
	public function __construct(
		private readonly ScheduleSpreadStateStorage $storage = new ScheduleSpreadStateStorage(),
		private readonly ?\Closure $clock = null,
		private readonly ?\Closure $random = null,
		private readonly ?\Closure $rate = null,
	)
	{
	}

	public function getStepSeconds(): int
	{
		return (int)ceil(60 / $this->getRate());
	}

	/**
	 * Reserves the slots for the messages of a pass of the runner with one write.
	 *
	 * @return array{slots: list<array{slot: int, delay: int}>, end: int, step: int}|null the slots in unix time and
	 *     their delays from now, the next slot after them and the step between them; null when the lock is not taken
	 */
	public function allocate(int $count): ?array
	{
		if ($count <= 0)
		{
			return ['slots' => [], 'end' => 0, 'step' => 0];
		}

		$step = $this->getStepSeconds();
		if (!$this->storage->lock())
		{
			return null;
		}

		try
		{
			$now = $this->getNow();
			$state = $this->readState();
			$slot = max($now, $state[self::KEY_NEXT_SLOT]);

			$slots = [];
			for ($index = 0; $index < $count; $index++)
			{
				$slots[] = ['slot' => $slot, 'delay' => $slot - $now];
				$slot += $step;
			}

			$state[self::KEY_NEXT_SLOT] = $slot;
			$this->writeState($state);

			return ['slots' => $slots, 'end' => $slot, 'step' => $step];
		}
		finally
		{
			$this->storage->unlock();
		}
	}

	/**
	 * Gives back the slots of a pass after the ones its sent messages took, so that the next message does not wait
	 * for the slots of the messages that are not in the queue. The slots of the pass are its first ones, as the runner
	 * hands a slot of a message not sent to the next one. The reserve is kept when a later pass has reserved after it.
	 * The rate is not read again: the reserve is given back by its own step, whatever the rate is now.
	 *
	 * @param array{slots: list<array{slot: int, delay: int}>, end: int, step: int} $reserve what the pass reserved
	 * @param int $usedCount how many of the slots the sent messages took
	 */
	public function release(array $reserve, int $usedCount): void
	{
		$unusedCount = count($reserve['slots']) - $usedCount;
		if ($unusedCount <= 0)
		{
			return;
		}

		if (!$this->storage->lock())
		{
			return;
		}

		try
		{
			$state = $this->readState();
			if ($state[self::KEY_NEXT_SLOT] !== $reserve['end'])
			{
				return;
			}

			$state[self::KEY_NEXT_SLOT] = $reserve['end'] - $unusedCount * $reserve['step'];
			$this->writeState($state);
		}
		finally
		{
			$this->storage->unlock();
		}
	}

	/**
	 * Admits a start a step after the end of the previous one and leases it till completeStart() is called with the
	 * mark of the lease; a message put off is counted as waiting.
	 */
	public function admit(): ScheduleSpreadAdmission
	{
		$step = $this->getStepSeconds();
		if (!$this->storage->lock(self::RECEIVER_LOCK_TIMEOUT))
		{
			// the lock is busy, so another message is checked meanwhile: the two are spread over a step
			return ScheduleSpreadAdmission::putOff($step + $this->getSpread($step, 2.0));
		}

		try
		{
			$now = $this->getNow();
			$state = $this->readState();
			$waiting = $this->fadeWaiting($state, $now, $step);
			$state[self::KEY_WAITING_AT] = $now;
			$isStarting = $state[self::KEY_STARTING_UNTIL] > $now;
			// the start in progress ends no sooner than now; a lease run out with no end recorded ends with the lease
			$lastEnd = $isStarting ? $now : $state[self::KEY_STARTING_UNTIL];
			$earliest = max($state[self::KEY_LAST_START], $lastEnd) + $step;
			if (!$isStarting && $now >= $earliest)
			{
				$state[self::KEY_LAST_START] = $now;
				$state[self::KEY_STARTING_UNTIL] = $now + self::START_LEASE;
				$state[self::KEY_STARTING_ID] = bin2hex(random_bytes(8));
				$state[self::KEY_WAITING] = round(max($waiting - 1, 0.0), 3);
				$this->writeState($state);

				return ScheduleSpreadAdmission::admitted($state[self::KEY_STARTING_ID]);
			}

			$state[self::KEY_WAITING] = round($waiting + 1, 3);
			$this->writeState($state);
		}
		finally
		{
			$this->storage->unlock();
		}

		return ScheduleSpreadAdmission::putOff($earliest - $now + $this->getSpread($step, $state[self::KEY_WAITING]));
	}

	/**
	 * Records the end of an admitted start, failed or not: the next one is admitted a step after it. Without the lock
	 * the end is not recorded and the lease stands for it: the next start is admitted a step after the lease runs out.
	 * A start whose lease has run out and been given to another one leaves the state alone: the lease is not its own
	 * any more.
	 *
	 * @param string $startingId the mark of the lease admit() gave the start
	 */
	public function completeStart(string $startingId): void
	{
		if (!$this->storage->lock(self::RECEIVER_LOCK_TIMEOUT))
		{
			return;
		}

		try
		{
			$state = $this->readState();
			if ($state[self::KEY_STARTING_ID] !== $startingId)
			{
				return;
			}

			$state[self::KEY_LAST_START] = max($state[self::KEY_LAST_START], $this->getNow());
			$state[self::KEY_STARTING_UNTIL] = 0;
			$state[self::KEY_STARTING_ID] = '';
			$this->writeState($state);
		}
		finally
		{
			$this->storage->unlock();
		}
	}

	/**
	 * The messages put off together come back at different moments, not all at once: as many other messages wait, so
	 * many steps the next check is spread over. Then each of them checks about once in its window, and the checks of
	 * the backlog stay a few per start, while a pair of messages waits a step or two, not the lateness of the pair.
	 * A message that waits alone comes back right when the step is over: there is nothing to spread it from.
	 *
	 * @param float $waiting the count of the waiting messages, this one included
	 */
	private function getSpread(int $step, float $waiting): int
	{
		$steps = min((int)ceil($waiting) - 1, self::SPREAD_STEPS_LIMIT);
		if ($steps < 1)
		{
			return 0;
		}

		$max = $step * $steps - 1;

		return $this->random === null ? random_int(0, $max) : ($this->random)(0, $max);
	}

	/**
	 * The count of the waiting messages is made of the waits that came within about the last window of the spread:
	 * a message that waits checks once in it, while the waits of a former backlog fade away.
	 */
	private function fadeWaiting(array $state, int $now, int $step): float
	{
		$waiting = $state[self::KEY_WAITING];
		$elapsed = $now - $state[self::KEY_WAITING_AT];
		if ($elapsed <= 0)
		{
			return $waiting;
		}

		return $waiting * exp(-$elapsed / ($step * max($waiting, 1.0)));
	}

	/**
	 * The mark of the owner of the lease is empty when no start is leased; a state written before the mark was kept
	 * is read with an empty one.
	 *
	 * @return array{
	 *     nextSlot: int,
	 *     lastStart: int,
	 *     startingUntil: int,
	 *     startingId: string,
	 *     waiting: float,
	 *     waitingAt: int,
	 * }
	 */
	private function readState(): array
	{
		$stored = $this->storage->read();
		$data = $stored === null ? null : json_decode($stored, true);
		$data = is_array($data) ? $data : [];
		$waiting = $data[self::KEY_WAITING] ?? null;
		$startingId = $data[self::KEY_STARTING_ID] ?? null;

		return [
			self::KEY_NEXT_SLOT => $this->readMoment($data, self::KEY_NEXT_SLOT),
			self::KEY_LAST_START => $this->readMoment($data, self::KEY_LAST_START),
			self::KEY_STARTING_UNTIL => $this->readMoment($data, self::KEY_STARTING_UNTIL),
			self::KEY_STARTING_ID => is_string($startingId) ? $startingId : '',
			self::KEY_WAITING => is_numeric($waiting) ? max((float)$waiting, 0.0) : 0.0,
			self::KEY_WAITING_AT => $this->readMoment($data, self::KEY_WAITING_AT),
		];
	}

	private function readMoment(array $data, string $key): int
	{
		return is_numeric($data[$key] ?? null) ? (int)$data[$key] : 0;
	}

	private function writeState(array $state): void
	{
		$this->storage->write(json_encode($state, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
	}

	private function getNow(): int
	{
		return $this->clock === null ? time() : ($this->clock)();
	}

	private function getRate(): int
	{
		$rate = $this->rate === null ? $this->readRate() : ($this->rate)();
		if (!is_numeric($rate) || (int)$rate < 1)
		{
			return self::DEFAULT_RATE;
		}

		return (int)$rate;
	}

	/**
	 * The shared state is stepped by one value of the portal, whatever site the worker serves. It is read from the
	 * table and not through Option: a long-living worker would keep the value cached when it started.
	 */
	private function readRate(): ?string
	{
		return (new ScheduleSpreadStateStorage(self::OPTION_RATE))->read();
	}
}
