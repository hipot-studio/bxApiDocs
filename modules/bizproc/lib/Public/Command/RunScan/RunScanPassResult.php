<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\RunScan;

use Bitrix\Main\Result;

/**
 * What a pass of the run scanner did, by source (the type of the scanner node), for the agent, the CLI and tests.
 */
final class RunScanPassResult extends Result
{
	public const SKIP_FLAG_OFF = 'flag_off';
	public const SKIP_LOCKED = 'locked';
	public const SKIP_NO_SUBSCRIPTIONS = 'no_subscriptions';

	/** Runs the source selected and the pass decided. */
	public const CANDIDATES = 'candidates';
	/** Handlers started. */
	public const FIRED = 'fired';
	/** Legal waits put off until the recheck. */
	public const DEFERRED = 'deferred';
	/** Pairs "subscription - source template" refused, before the selection or by the delivery. */
	public const REFUSED = 'refused';
	/** Runs excluded for good: handlers, their descendants, test and debug runs. */
	public const EXCLUDED = 'excluded';
	/** Deliveries rolled back to be repeated by a later pass. */
	public const FAILED = 'failed';
	/** Episodes closed with «ошибка» after their last attempt. */
	public const ERRORS = 'errors';

	private const COUNTERS = [
		self::CANDIDATES,
		self::FIRED,
		self::DEFERRED,
		self::REFUSED,
		self::EXCLUDED,
		self::FAILED,
		self::ERRORS,
	];

	private ?string $skipReason = null;

	/** @var array<string, array<string, int>> */
	private array $sources = [];

	/** @var array<string, true> the sources that ask for the frequent passes of the catch-up */
	private array $catchingUp = [];

	private float $passSeconds = 0.0;

	public function skip(string $reason): self
	{
		$this->skipReason = $reason;

		return $this;
	}

	/**
	 * @return string|null one of SKIP_*, null - the pass went through
	 */
	public function getSkipReason(): ?string
	{
		return $this->skipReason;
	}

	public function add(string $source, string $counter, int $count = 1): self
	{
		if (!in_array($counter, self::COUNTERS, true))
		{
			throw new \InvalidArgumentException("Unknown counter of a run scan pass: {$counter}");
		}

		$this->sources[$source] ??= array_fill_keys(self::COUNTERS, 0);
		$this->sources[$source][$counter] += $count;

		return $this;
	}

	/**
	 * The source catches up with its queue and fires: the next pass is due sooner.
	 */
	public function markCatchingUp(string $source): self
	{
		$this->catchingUp[$source] = true;

		return $this;
	}

	/**
	 * Whether a source of the pass asks for the frequent passes of the catch-up; a skipped pass asks for none.
	 */
	public function isCatchingUp(): bool
	{
		return $this->skipReason === null && $this->catchingUp !== [];
	}

	public function setPassSeconds(float $seconds): self
	{
		$this->passSeconds = $seconds;

		return $this;
	}

	/** The time the pass took, in seconds. */
	public function getPassSeconds(): float
	{
		return $this->passSeconds;
	}

	public function getCandidates(): int
	{
		return $this->sum(self::CANDIDATES);
	}

	public function getFired(): int
	{
		return $this->sum(self::FIRED);
	}

	/**
	 * @return array<string, array<string, int>> the counters by source, every counter of a source present
	 */
	public function getSources(): array
	{
		return $this->sources;
	}

	private function sum(string $counter): int
	{
		return (int)array_sum(array_column($this->sources, $counter));
	}
}
