<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\HistoryBackfill;

use Bitrix\Main\Loader;

/**
 * Moment of start of the history processing on this portal: a pure function of the portal identifier and the
 * stored schedule, so every agent and every hit computes the same moment.
 */
final class ScheduleService
{
	private const OFFSET_SALT = 'mail.history_backfill|';
	private const CRC32_RANGE = 4294967296;
	private const MIN_SPREAD = 86400;

	public function __construct(private readonly ?string $portalId = null)
	{
	}

	/** Offset share f in [0, 1) of the portal inside a window. */
	public static function offsetShare(string $portalId): float
	{
		return crc32(self::OFFSET_SALT . $portalId) / self::CRC32_RANGE;
	}

	/** @return int timestamp; PHP_INT_MAX while a pause is open */
	public function startAt(ScheduleState $state, string $portalId): int
	{
		if ($state->noMailboxes)
		{
			return $state->anchor;
		}

		foreach ($state->pauses as [, $pauseTo])
		{
			if ($pauseTo === null)
			{
				return PHP_INT_MAX;
			}
		}

		[$from, $passed, $rest] = $this->actingSegment($state);
		$share = self::offsetShare($portalId);
		// Portals that have not started keep their order and spread over the rest of the window.
		$position = ($share <= $passed || $passed >= 1.0) ? 0.0 : ($share - $passed) / (1.0 - $passed);
		$startAt = $from + (int)floor($position * $rest);

		// A pause before the last recalculation is taken into its share passed.
		return $startAt + $this->pausedWithin($state->pauses, $from, PHP_INT_MAX);
	}

	/**
	 * Segment of the schedule acting now: its beginning, the share of the portals whose start it has passed at
	 * that moment and its length. Each recalculation of W begins a segment over the rest of the new window.
	 *
	 * @return array{0: int, 1: float, 2: int}
	 */
	private function actingSegment(ScheduleState $state): array
	{
		$from = $state->anchor;
		$passed = 0.0;
		$rest = $state->wAnchor;
		foreach ($state->recalcs as [$recalcAt, $window])
		{
			$elapsed = $recalcAt - $from - $this->pausedWithin($state->pauses, $from, $recalcAt);
			if ($rest > 0)
			{
				$passed += (1.0 - $passed) * min(1.0, max(0.0, $elapsed / $rest));
			}
			$from = $recalcAt;
			$rest = max($state->anchor + $window - $recalcAt, min($window, self::MIN_SPREAD));
		}

		return [$from, $passed, $rest];
	}

	/**
	 * @param list<array{0: int, 1: ?int}> $pauses an open pause lasts up to $to
	 */
	private function pausedWithin(array $pauses, int $from, int $to): int
	{
		$paused = 0;
		foreach ($pauses as [$pauseFrom, $pauseTo])
		{
			$paused += max(0, min($pauseTo ?? $to, $to) - max($pauseFrom, $from));
		}

		return $paused;
	}

	/**
	 * One check of the owner agent: records a recalculation of W, opens or closes a pause, marks the start.
	 *
	 * @param bool $open the flag is enabled and the stop is not set
	 * @param int $wSeen W of the settings in seconds
	 * @return ScheduleState|null null when the stored schedule stays as it is
	 */
	public function observe(ScheduleState $state, int $now, bool $open, int $wSeen): ?ScheduleState
	{
		if ($state->started)
		{
			return null;
		}

		if ($state->noMailboxes)
		{
			return ($open && $now >= $state->anchor) ? $this->withStarted($state) : null;
		}

		$recalcs = $state->recalcs;
		$pauses = $state->pauses;
		$changed = false;

		if ($wSeen > 0 && $wSeen !== $state->actingWindow())
		{
			// Pauses stay: the next segment counts the share passed without them.
			$recalcs[] = [$now, $wSeen];
			$changed = true;
		}

		$openPause = $pauses === [] ? null : $pauses[array_key_last($pauses)];
		$isPaused = $openPause !== null && $openPause[1] === null;
		if (!$open && !$isPaused)
		{
			$pauses[] = [$now, null];
			$changed = true;
		}
		elseif ($open && $isPaused)
		{
			$pauses[array_key_last($pauses)] = [$openPause[0], $now];
			$changed = true;
		}

		$next = new ScheduleState(
			anchor: $state->anchor,
			noMailboxes: false,
			wAnchor: $state->wAnchor,
			recalcs: $recalcs,
			pauses: $pauses,
		);
		if ($open && $now >= $this->startAt($next, $this->portalId()))
		{
			return $this->withStarted($next);
		}

		return $changed ? $next : null;
	}

	public function portalId(): string
	{
		if ($this->portalId !== null)
		{
			return $this->portalId;
		}

		if (Loader::includeModule('bitrix24') && class_exists(\CBitrix24::class))
		{
			$memberId = (string)\CBitrix24::getMemberId();
			if ($memberId !== '')
			{
				return $memberId;
			}
		}

		return (string)\CMain::GetServerUniqID();
	}

	private function withStarted(ScheduleState $state): ScheduleState
	{
		return new ScheduleState(
			anchor: $state->anchor,
			noMailboxes: $state->noMailboxes,
			wAnchor: $state->wAnchor,
			recalcs: $state->recalcs,
			pauses: $state->pauses,
			started: true,
		);
	}
}
