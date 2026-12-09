<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Contract;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentOutOfRangeException;

/**
 * The budget of a pass or of one source in it: unpackings of the states of runs and the time. The time is the real
 * one, not the moment the pass is made for. A pass shares its time among its sources ({@see self::share()}): each
 * one gets the time left over the sources left, and the time one does not use goes to the next ones.
 */
final class RunScanBudget
{
	private int $unpacksLeft;
	private float $deadline;
	private readonly \Closure $clock;

	/**
	 * @param int|float $timeLimitSeconds the time of the budget from now
	 * @param \Closure|null $clock returns the current time in seconds as a float, microtime(true) by default
	 */
	public function __construct(int $unpackLimit, int|float $timeLimitSeconds, ?\Closure $clock = null)
	{
		if ($unpackLimit < 0)
		{
			throw new ArgumentOutOfRangeException('unpackLimit', 0);
		}
		if ($timeLimitSeconds <= 0)
		{
			throw new ArgumentException('The time limit of a budget must be above 0.', 'timeLimitSeconds');
		}

		$this->unpacksLeft = $unpackLimit;
		$this->clock = $clock ?? static fn(): float => microtime(true);
		$this->deadline = ($this->clock)() + $timeLimitSeconds;
	}

	/**
	 * The share of a source: the time left over the sources left, this one included, and its own unpackings. The share
	 * of a budget that is over is over at once.
	 *
	 * @param int $sources the sources left to read in the pass, the one the share is for included
	 */
	public function share(int $sources, int $unpackLimit): self
	{
		$share = new self($unpackLimit, 1, $this->clock);
		$share->deadline = $this->getTime() + $this->getSecondsLeft() / max(1, $sources);

		return $share;
	}

	/** Takes one unpacking of the state of a run; false - none is left. */
	public function tryUnpack(): bool
	{
		if ($this->unpacksLeft < 1)
		{
			return false;
		}

		$this->unpacksLeft--;

		return true;
	}

	public function isTimeOver(): bool
	{
		return ($this->clock)() >= $this->deadline;
	}

	/**
	 * Whether a step estimated to take the given time fits into the time left: a step is not started past the
	 * budget, so only a step whose estimate is too low may overrun it.
	 */
	public function fits(int $estimateMs): bool
	{
		return !$this->isTimeOver() && $this->getSecondsLeft() * 1000 >= $estimateMs;
	}

	/** The time left, in seconds; 0 - it is over. */
	public function getSecondsLeft(): float
	{
		return max(0.0, $this->deadline - ($this->clock)());
	}

	/** The real time now, in seconds, by the clock of the budget. */
	public function getTime(): float
	{
		return ($this->clock)();
	}
}
