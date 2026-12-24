<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\RateLimit;

use Bitrix\BIConnector\Internal\Model\SqlLabRestRateLimitTable;
use Bitrix\BIConnector\Internal\Services\Builder\BuilderLockManager;
use Bitrix\BIConnector\Internal\Services\SqlLab\MasterConnectionTrait;
use Bitrix\BIConnector\Internal\Services\SqlLab\SqlLabLockManager;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Type\DateTime;

/**
 * Per-user sliding-window rate limiter for the AI-assistant BI tools.
 *
 * Every call to any tool of either BI hierarchy ({@see \Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\BaseBiTool}
 * and {@see \Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\BaseSubjectAwareBiTool}, read and write
 * alike) is counted against the same window. A user may make at
 * most {@see self::MAX_REQUESTS} calls within any {@see self::WINDOW_SECONDS}
 * window; the (MAX_REQUESTS + 1)-th call inside the window is rejected without
 * being registered, and the caller is told how many seconds to wait until the
 * oldest counted call leaves the window.
 *
 * On top of that shared window, destructive operations have a window of their
 * own: {@see self::consumeObject()} counts distinct objects a user destroys
 * within the same {@see self::WINDOW_SECONDS}, capped at
 * {@see self::DESTRUCTIVE_MAX_OBJECTS}. Repeating the same object costs nothing,
 * so a retry after a transport failure is never locked out.
 *
 * The destructive window is kept in the database, one row per counted object
 * with its first-seen time, and is read, checked and written under a named lock
 * per user: parallel calls cannot all take its last free place, and neither a
 * disabled cache nor a cache refresh empties it.
 *
 * The shared call window (a list of Unix timestamps) is stored in
 * {@see \Bitrix\Main\Data\Cache} with a TTL equal to the window, mirroring
 * {@see \Bitrix\AiAssistant\External\AiNode\Limiter\RateLimiter}, and is read, checked and written
 * under a named lock per user of its own, the same way as the destructive window.
 */
class BiToolsRateLimiter
{
	use MasterConnectionTrait;

	public const WINDOW_SECONDS = 60;
	public const MAX_REQUESTS = 60;
	public const DESTRUCTIVE_MAX_OBJECTS = 10;

	private const CACHE_DIR = '/biconnector/ai_tools_ratelimit/';
	public const DESTRUCTIVE_KEY_PREFIX = 'destructive:';
	private const DESTRUCTIVE_LOCK_PREFIX = 'biconnector_bi_destructive_';
	public const CALLS_LOCK_PREFIX = 'biconnector_bi_tools_rate_';
	private const LOCK_TIMEOUT_SECONDS = 2;

	private readonly SqlLabLockManager $lockManager;
	private readonly bool $ownsLockManager;

	/**
	 * By default the lock takes a session of its own on MySQL before 5.7.5, where a second lock of one
	 * session would drop the first: it neither loses nor drops a lock its caller holds.
	 */
	public function __construct(?SqlLabLockManager $lockManager = null)
	{
		$this->ownsLockManager = $lockManager === null;
		$this->lockManager = $lockManager ?? new BuilderLockManager(1);
	}

	/**
	 * Registers the current call for the given user and reports whether it is
	 * allowed under the sliding window.
	 *
	 * @param int $userId User whose calls are being counted.
	 * @return array{allowed: bool, retryAfter: int} `allowed` is false when the
	 *         limit is exceeded; `retryAfter` is the number of seconds until the
	 *         oldest counted call leaves the window (0 when allowed).
	 */
	public function consume(int $userId): array
	{
		return $this->underUserLock(self::CALLS_LOCK_PREFIX . $userId, function () use ($userId): array {
			$key = $this->getCacheKey($userId);
			$cacheDir = $this->getCacheDir($userId);
			$now = time();

			$timestamps = self::filterWithinWindow($this->read($key, $cacheDir), $now);

			if (count($timestamps) >= self::MAX_REQUESTS)
			{
				return [
					'allowed' => false,
					'retryAfter' => self::retryAfter($timestamps, $now),
				];
			}

			$timestamps[] = $now;
			$this->write($key, $cacheDir, $timestamps);

			return [
				'allowed' => true,
				'retryAfter' => 0,
			];
		});
	}

	/**
	 * Registers a destructive operation on the given object and reports whether
	 * it is allowed under the destructive window.
	 *
	 * An object already inside the window passes regardless of how full the
	 * window is, and its first-seen timestamp is kept as is: refreshing it would
	 * let a repeated call extend the window indefinitely, and rejecting it would
	 * lock out the retry that recovers from a failed attempt.
	 *
	 * A call that could not take the lock of the window or read it is refused with a retry in a second:
	 * an irreversible operation does not run on a count it could not check.
	 *
	 * @param int $userId User whose destructive operations are being counted.
	 * @param string $objectKey Identifies the object across calls, e.g. `dashboard:12`.
	 * @return array{allowed: bool, retryAfter: int} Same shape as {@see self::consume()}.
	 */
	public function consumeObject(int $userId, string $objectKey): array
	{
		return $this->underUserLock(
			self::DESTRUCTIVE_LOCK_PREFIX . $userId,
			function () use ($userId, $objectKey): array {
				try
				{
					return $this->consumeObjectLocked($userId, $objectKey);
				}
				catch (\Throwable)
				{
					return [
						'allowed' => false,
						'retryAfter' => 1,
					];
				}
			},
		);
	}

	/**
	 * Runs a read-check-write of a window under the named lock of the user's window: parallel calls of one
	 * user cannot all take the same free place. A call that could not take the lock in time is refused with
	 * a retry in a second.
	 *
	 * @param \Closure(): array{allowed: bool, retryAfter: int} $consume
	 * @return array{allowed: bool, retryAfter: int}
	 */
	private function underUserLock(string $lockName, \Closure $consume): array
	{
		if (!$this->lockManager->acquire($lockName, self::LOCK_TIMEOUT_SECONDS))
		{
			return [
				'allowed' => false,
				'retryAfter' => 1,
			];
		}

		try
		{
			return $consume();
		}
		finally
		{
			$this->lockManager->release($lockName);
			if ($this->ownsLockManager && $this->lockManager instanceof BuilderLockManager)
			{
				$this->lockManager->close();
			}
		}
	}

	private function consumeObjectLocked(int $userId, string $objectKey): array
	{
		return $this->withMaster(function () use ($userId, $objectKey): array {
			$now = time();
			$prefix = self::DESTRUCTIVE_KEY_PREFIX . $userId . ':';
			$rows = SqlLabRestRateLimitTable::query()
				->setSelect(['ID', 'DIMENSION_KEY', 'WINDOW_START'])
				->whereLike('DIMENSION_KEY', $prefix . '%')
				->fetchAll()
			;

			$stored = [];
			foreach ($rows as $row)
			{
				$stored[substr($row['DIMENSION_KEY'], strlen($prefix))] = [
					'id' => (int)$row['ID'],
					'firstSeen' => $row['WINDOW_START']->getTimestamp(),
				];
			}
			$window = self::filterPairsWithinWindow(
				array_map(static fn(array $entry): int => $entry['firstSeen'], $stored),
				$now,
			);

			if (array_key_exists($objectKey, $window))
			{
				return ['allowed' => true, 'retryAfter' => 0];
			}
			if (count($window) >= self::DESTRUCTIVE_MAX_OBJECTS)
			{
				return [
					'allowed' => false,
					'retryAfter' => self::retryAfterPairs($window, $now),
				];
			}

			$this->countObject($prefix . $objectKey, $stored[$objectKey]['id'] ?? null, $now);
			foreach (array_diff_key($stored, $window, [$objectKey => true]) as $expired)
			{
				SqlLabRestRateLimitTable::delete($expired['id']);
			}

			return ['allowed' => true, 'retryAfter' => 0];
		});
	}

	private function countObject(string $key, ?int $id, int $now): void
	{
		$fields = [
			'WINDOW_START' => DateTime::createFromTimestamp($now),
			'REQUEST_COUNT' => 1,
			'UPDATED_AT' => DateTime::createFromTimestamp($now),
		];
		$result = $id === null
			? SqlLabRestRateLimitTable::add(['DIMENSION_KEY' => $key] + $fields)
			: SqlLabRestRateLimitTable::update($id, $fields)
		;
		if (!$result->isSuccess())
		{
			throw new \RuntimeException('Destructive budget storage is unavailable');
		}
	}

	/**
	 * Drops timestamps that fall outside the current window.
	 *
	 * Pure helper, extracted so the windowing logic can be unit-tested without a
	 * cache backend.
	 *
	 * @param int[] $timestamps
	 * @param int $now
	 * @return int[] Re-indexed list of timestamps still inside the window.
	 */
	public static function filterWithinWindow(array $timestamps, int $now): array
	{
		$windowStart = $now - self::WINDOW_SECONDS;

		return array_values(array_filter(
			$timestamps,
			static fn($ts): bool => (int)$ts > $windowStart,
		));
	}

	/**
	 * Seconds until the window frees up, i.e. until the oldest counted call
	 * leaves the window. Always at least 1 for a full window.
	 *
	 * Pure helper, extracted for unit testing.
	 *
	 * @param int[] $timestamps Timestamps already filtered to the window.
	 * @param int $now
	 * @return int
	 */
	public static function retryAfter(array $timestamps, int $now): int
	{
		if (empty($timestamps))
		{
			return 0;
		}

		$oldest = min($timestamps);
		$retryAfter = ($oldest + self::WINDOW_SECONDS) - $now;

		return max(1, $retryAfter);
	}

	/**
	 * Drops object keys whose first appearance falls outside the current window.
	 *
	 * Pure helper, extracted for unit testing.
	 *
	 * @param array<string, int> $window Object key => first-seen timestamp.
	 * @param int $now
	 * @return array<string, int> Pairs still inside the window, keys preserved.
	 */
	public static function filterPairsWithinWindow(array $window, int $now): array
	{
		$windowStart = $now - self::WINDOW_SECONDS;

		return array_filter(
			$window,
			static fn($ts): bool => (int)$ts > $windowStart,
		);
	}

	/**
	 * Seconds until the destructive window frees up, i.e. until the object seen
	 * first leaves it.
	 *
	 * Pure helper, extracted for unit testing.
	 *
	 * @param array<string, int> $window Pairs already filtered to the window.
	 * @param int $now
	 * @return int
	 */
	public static function retryAfterPairs(array $window, int $now): int
	{
		return self::retryAfter(array_values($window), $now);
	}

	private function getCacheKey(int $userId): string
	{
		return 'bi_tools_rate_' . $userId;
	}

	private function getCacheDir(int $userId): string
	{
		return self::CACHE_DIR . $this->getUserShard($userId);
	}

	private function getUserShard(int $userId): string
	{
		return substr(md5((string)$userId), 2, 2) . '/';
	}

	/**
	 * @return array Window state as it was stored: a timestamp list, or object
	 *         key => first-seen timestamp pairs.
	 */
	private function read(string $key, string $cacheDir): array
	{
		$cache = Cache::createInstance();
		if ($cache->initCache(self::WINDOW_SECONDS, $key, $cacheDir))
		{
			return (array)$cache->getVars();
		}

		return [];
	}

	/**
	 * @param array $timestamps Window state to store.
	 */
	private function write(string $key, string $cacheDir, array $timestamps): void
	{
		$cache = Cache::createInstance();
		$cache->forceRewriting(true);
		if ($cache->startDataCache(self::WINDOW_SECONDS, $key, $cacheDir))
		{
			$cache->endDataCache($timestamps);
		}
	}
}
