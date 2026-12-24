<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\HistoryBackfill;

/**
 * Tempo of the history steppers: the delay before the next step and the limits one step may use.
 *
 * The write limit of a 60 s window is kept by construction: with steps at least a pause apart a window holds
 * ⌈60 / pause⌉ starts, so a step limit cut to the share of the window keeps the window limit.
 */
final class StepPacer
{
	private const WINDOW_SECONDS = 60;

	private readonly BackfillSettings $settings;

	public function __construct(?BackfillSettings $settings = null)
	{
		$this->settings = $settings ?? BackfillSettings::read();
	}

	/**
	 * Seconds from the start of a step to the start of the next one: the latest of the lower bounds — the pause,
	 * t + t × k after a slow step, and 60 s × ⌈rows / window limit⌉ after an indivisible component.
	 */
	public function nextDelay(float $t, int $rows, bool $oversized): int
	{
		$delay = $this->settings->stepPause;

		if ($t > $this->settings->slowStepThreshold)
		{
			$delay = max($delay, (int)ceil($t + $t * $this->settings->slowStepFactor));
		}

		if ($oversized && $rows > 0)
		{
			$windows = (int)ceil($rows / max(1, $this->settings->projectionWindowRows));
			$delay = max($delay, self::WINDOW_SECONDS * $windows);
		}

		return $delay;
	}

	/** Limit of one step such that every step of a window at this limit stays within the window limit. */
	public function effectiveLimit(int $step, int $window): int
	{
		$startsInWindow = (int)ceil(self::WINDOW_SECONDS / max(1, $this->settings->stepPause));

		// At least one: a pass that cannot move at all would never end.
		return max(1, min($step, intdiv($window, $startsInWindow)));
	}
}
