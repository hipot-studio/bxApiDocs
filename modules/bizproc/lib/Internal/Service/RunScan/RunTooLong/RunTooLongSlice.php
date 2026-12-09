<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\RunTooLong;

/**
 * The estimate of the slice of STARTED one read of the queue goes up to, so a read of a dense second does not sort
 * the whole tail of the queue and a read of a sparse history does not take a step at a time. One estimate per stream
 * of reads; it knows neither the database nor the time, the moments are Unix seconds.
 *
 * A full batch tells the actual density of its slice: the limit over the seconds up to its last run. A batch that is
 * not full tells the density of the whole slice, averaged with the estimate. The next step holds the limit at the
 * density; it grows at most GROWTH times after an underfilled slice and does not grow after a filled one.
 */
final class RunTooLongSlice
{
	private const MIN_STEP_SECONDS = 1;

	private readonly int $step;
	private readonly int $growth;
	private readonly int $underfillPercent;
	private readonly int $decayPercent;
	/** runs per second, null - no estimate yet */
	private ?float $density = null;
	private ?int $nextStep = null;

	public function __construct(?RunTooLongSliceSettings $settings = null)
	{
		$settings ??= new RunTooLongSliceSettings();
		$this->step = $settings->getStepSeconds();
		$this->growth = $settings->getGrowthFactor();
		$this->underfillPercent = $settings->getUnderfillPercent();
		$this->decayPercent = $settings->getDecayPercent();
	}

	/** The end of the slice a read from the moment goes up to, never past the upper bound. */
	public function getEnd(int $from, int $upper): int
	{
		return min($upper, $from + max(self::MIN_STEP_SECONDS, $this->nextStep ?? $this->step));
	}

	/**
	 * @param int $rows the runs the read of the slice (from; end] got
	 * @param int $limit the runs the read asked for at most
	 * @param int|null $lastStarted the start of the last run of the read, null - none
	 */
	public function record(int $from, int $end, int $rows, int $limit, ?int $lastStarted): void
	{
		$span = max(self::MIN_STEP_SECONDS, $end - $from);
		if ($rows >= $limit && $lastStarted !== null)
		{
			$this->density = $limit / max(self::MIN_STEP_SECONDS, $lastStarted - $from);
		}
		else
		{
			$observed = $rows / $span;
			$this->density = $this->density === null
				? $observed
				: $this->density * (100 - $this->decayPercent) / 100 + $observed * $this->decayPercent / 100
			;
		}

		$next = $this->density > 0 ? (int)min(PHP_INT_MAX, floor($limit / $this->density)) : PHP_INT_MAX;
		$isUnderfilled = $rows * 100 < $limit * $this->underfillPercent;
		$cap = $isUnderfilled ? $span * $this->growth : $span;

		$this->nextStep = max(self::MIN_STEP_SECONDS, min($next, $cap));
	}

	/** Forgets the estimate: the next slice is the step again. */
	public function reset(): void
	{
		$this->density = null;
		$this->nextStep = null;
	}
}
