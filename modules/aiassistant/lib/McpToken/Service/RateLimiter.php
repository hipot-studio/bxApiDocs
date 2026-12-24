<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpToken\Service;

use Bitrix\Main\Application;
use Bitrix\Main\Data\Cache;

/**
 * Sliding-window limiter for the MCP token surfaces. Counters live in Main\Data\Cache: a cache
 * drop resets them, which is acceptable - these limits are hygiene against probing, the strength
 * of a token comes from its 256-bit secret.
 *
 * allowWithOutcome() is the only mode: an atomic hit-and-check under a named DB lock, with
 * contention distinct from an exhausted window for protocol callers that can return a retryable
 * transport error.
 */
class RateLimiter
{
	public const OUTCOME_ALLOWED = 'allowed';
	public const OUTCOME_EXHAUSTED = 'exhausted';
	public const OUTCOME_CONTENDED = 'contended';
	/**
	 * Non-blocking lock attempt: a busy lock is reported to the caller, never relabelled as quota.
	 */
	protected const LOCK_TIMEOUT = 0;

	private const LOCK_PREFIX = 'aiassistant_mcp_rl_';

	private string $cacheDir = '/aiassistant/mcptoken/ratelimit/';

	public function allow(string $key, int $limit, int $windowSec): bool
	{
		return $this->allowWithOutcome($key, $limit, $windowSec) === self::OUTCOME_ALLOWED;
	}

	/**
	 * A lock collision is operationally different from an exhausted quota. Callers that can expose
	 * a transport error use this result instead of falsely telling a valid concurrent client it used
	 * all 60 calls. The limiter remains fail-closed: contention never consumes an extra quota slot.
	 */
	public function allowWithOutcome(string $key, int $limit, int $windowSec): string
	{
		if ($key === '' || $limit <= 0 || $windowSec <= 0)
		{
			return self::OUTCOME_EXHAUSTED;
		}

		$lockName = $this->buildLockName($key);
		if (!$this->acquireLock($lockName))
		{
			return self::OUTCOME_CONTENDED;
		}

		try
		{
			$hits = $this->readHits($key, $windowSec);
			if (count($hits) >= $limit)
			{
				return self::OUTCOME_EXHAUSTED;
			}

			$hits[] = $this->now();
			$this->writeHits($key, $hits, $windowSec);

			return self::OUTCOME_ALLOWED;
		}
		finally
		{
			$this->releaseLock($lockName);
		}
	}

	protected function now(): int
	{
		return time();
	}

	protected function acquireLock(string $lockName): bool
	{
		return Application::getConnection()->lock($lockName, static::LOCK_TIMEOUT);
	}

	protected function releaseLock(string $lockName): void
	{
		Application::getConnection()->unlock($lockName);
	}

	/**
	 * @return int[] timestamps inside the current window
	 */
	private function readHits(string $key, int $windowSec): array
	{
		$cache = Cache::createInstance();
		if (!$cache->initCache($windowSec, $this->buildCacheKey($key), $this->cacheDir))
		{
			return [];
		}

		$windowStart = $this->now() - $windowSec;
		$hits = array_filter(
			(array)$cache->getVars(),
			static fn($timestamp): bool => is_int($timestamp) && $timestamp > $windowStart,
		);

		return array_values($hits);
	}

	/**
	 * @param int[] $hits
	 */
	private function writeHits(string $key, array $hits, int $windowSec): void
	{
		$cache = Cache::createInstance();
		$cache->forceRewriting(true);
		if ($cache->startDataCache($windowSec, $this->buildCacheKey($key), $this->cacheDir))
		{
			$cache->endDataCache(array_values($hits));
		}
	}

	private function buildCacheKey(string $key): string
	{
		return 'mcp_token_rl_' . md5($key);
	}

	/**
	 * DB lock names are limited in length and charset, while a key carries an IP or an id: the
	 * digest keeps every key inside both limits and distinct from every other key.
	 */
	private function buildLockName(string $key): string
	{
		return self::LOCK_PREFIX . md5($key);
	}
}
