<?php

namespace Bitrix\Location\Source\Osm;

use Bitrix\Main\Data\ManagedCache;

/**
 * Lets at most one token refresh attempt through per interval, shared between hits via managed cache.
 * @internal
 */
final class TokenRefreshThrottle
{
	public const DEFAULT_INTERVAL_SECONDS = 600;

	private ManagedCache $cache;
	private string $cacheId;
	private string $cacheTable;
	private int $intervalSeconds;
	private \Closure $now;

	/**
	 * @param ManagedCache $cache
	 * @param string $cacheId
	 * @param string $cacheTable
	 * @param int $intervalSeconds
	 * @param \Closure|null $now Returns the current Unix timestamp: fn(): int.
	 */
	public function __construct(
		ManagedCache $cache,
		string $cacheId,
		string $cacheTable,
		int $intervalSeconds = self::DEFAULT_INTERVAL_SECONDS,
		?\Closure $now = null,
	)
	{
		$this->cache = $cache;
		$this->cacheId = $cacheId;
		$this->cacheTable = $cacheTable;
		$this->intervalSeconds = $intervalSeconds;
		$this->now = $now ?? static fn(): int => time();
	}

	/**
	 * Occupies the window and returns true if the interval has passed since the previous attempt.
	 *
	 * @return bool
	 */
	public function tryAcquire(): bool
	{
		$now = (int)($this->now)();

		if ($this->cache->read($this->intervalSeconds, $this->cacheId, $this->cacheTable))
		{
			$lastAttempt = (int)$this->cache->get($this->cacheId);
			if ($now - $lastAttempt < $this->intervalSeconds)
			{
				return false;
			}
		}

		$this->cache->setImmediate($this->cacheId, $now);

		return true;
	}
}
