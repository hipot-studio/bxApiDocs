<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office\DayStart;

use Bitrix\Main\Data\Cache;

/**
 * The limit of the checks of the place before the start of the day: one in ten minutes for an employee (AC-027), shared
 * by the automatic start and the question "in the office now?". The moment of the last check is kept in the cache of
 * the portal for no longer than the limit itself (AC-028), and nothing else of the check is kept anywhere: nothing goes
 * to the database or the options.
 *
 * The check at the start of the window of the automatic start passes the limit once per period - a day or a shift -
 * and puts the regular mark down after itself. The period is remembered by its key alone, without a moment, until the
 * period ends.
 *
 * The cache keeps its entries by its own clock, so the moment of a mark is kept inside the entry and weighed against
 * the moment of the check. A portal without a cache - or with one that fails - limits nothing: the tab keeps the limit
 * then, and a repeated start is shut out by the lock of work time tracking.
 */
class CheckRateLimiter
{
	/** Seconds between two checks of an employee. */
	public const INTERVAL_SEC = 600;

	public const CACHE_DIR = '/stafftrack/day_start_check';

	/**
	 * The age a period key is read up to. The file cache weighs an entry by the time it is read with rather than the
	 * time it was written with, and the key of a period is unique to it, so a day covers any window of a period.
	 */
	private const PERIOD_READ_TTL = 86400;

	/**
	 * @return int 0 when the check may go on - its moment is kept then - or the seconds until the next check may
	 */
	public function acquire(int $userId, int $now): int
	{
		$markedAt = $this->read(self::markIdOf($userId), self::INTERVAL_SEC)['at'] ?? null;
		if (is_int($markedAt) && $now - $markedAt < self::INTERVAL_SEC)
		{
			return min(self::INTERVAL_SEC, self::INTERVAL_SEC - ($now - $markedAt));
		}

		$this->write(self::markIdOf($userId), ['at' => $now], self::INTERVAL_SEC);

		return 0;
	}

	/**
	 * The check at the start of the window of the period, past the regular limit once per period. A refused one is
	 * left to the regular limit by the caller.
	 *
	 * @param int $periodEndAt the moment the period stops being worth a check of its start: the key is kept until then
	 */
	public function acquireWindowStart(int $userId, string $periodKey, int $periodEndAt, int $now): bool
	{
		if ($periodEndAt <= $now)
		{
			return false;
		}

		$windowId = self::windowIdOf($userId, $periodKey);
		if ($this->read($windowId, self::PERIOD_READ_TTL) !== null)
		{
			return false;
		}

		$this->write($windowId, ['passed' => true], $periodEndAt - $now);
		$this->write(self::markIdOf($userId), ['at' => $now], self::INTERVAL_SEC);

		return true;
	}

	/**
	 * @return mixed the entry as it is kept, null when there is none or it is older than $ttl
	 */
	protected function load(string $entryId, int $ttl): mixed
	{
		$cache = Cache::createInstance();

		return $cache->initCache($ttl, $entryId, self::CACHE_DIR) ? $cache->getVars() : null;
	}

	/**
	 * Writes the entry over the one kept: a mark past its ten minutes may still be alive by the clock of the cache.
	 */
	protected function store(string $entryId, array $entry, int $ttl): void
	{
		$cache = Cache::createInstance();
		$cache->forceRewriting(true);
		if ($cache->startDataCache($ttl, $entryId, self::CACHE_DIR))
		{
			$cache->endDataCache($entry);
		}
	}

	private function read(string $entryId, int $ttl): ?array
	{
		try
		{
			$entry = $this->load($entryId, $ttl);
		}
		catch (\Throwable)
		{
			return null;
		}

		return is_array($entry) ? $entry : null;
	}

	private function write(string $entryId, array $entry, int $ttl): void
	{
		try
		{
			$this->store($entryId, $entry, $ttl);
		}
		catch (\Throwable)
		{
			// an entry the cache could not keep lets the next check through, which is all a lost one costs
		}
	}

	private static function markIdOf(int $userId): string
	{
		return 'user_' . $userId;
	}

	private static function windowIdOf(int $userId, string $periodKey): string
	{
		return 'window_' . $userId . '_' . $periodKey;
	}
}
