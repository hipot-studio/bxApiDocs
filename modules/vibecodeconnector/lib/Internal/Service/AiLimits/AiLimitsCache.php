<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Application;
use Bitrix\Main\Data\Cache;

/**
 * Shared cache of the AI limits answers of the Vibecode platform.
 *
 * Portal and user entries keep their own response versions and never compare them with each
 * other. A push drops an entry unconditionally and raises the version floor of the key, so a
 * response produced before the push is neither cached nor served afterwards. Pauses set on failed requests
 * live next to the entries and survive pushes. A write compares and stores its entry under a named database
 * lock of the key, so two concurrent writers cannot overwrite a newer version with an older one. A push raises
 * the floor under the same lock, waiting briefly for it, so two concurrent pushes cannot lower the floor.
 */
class AiLimitsCache
{
	public const TTL = 300;
	public const DIR = '/vibecodeconnector/ai_limits/';
	public const MAX_PAUSE_SECONDS = 3600;

	private const ENTRY_PREFIX = 'entry_';
	private const FLOOR_PREFIX = 'floor_';
	private const PAUSE_PREFIX = 'pause_';
	private const LOCK_PREFIX = 'vibecodeconnector.ai_limits.';
	private const DROP_LOCK_TIMEOUT = 2;
	// A floor outlives any entry written while it was raised: a late write lands at most one request
	// after the push, so its entry expires before the floor that hides it.
	private const FLOOR_TTL = 2 * self::TTL;

	private readonly \Closure $clock;

	public function __construct(
		private readonly string $dir = self::DIR,
		?\Closure $clock = null,
	)
	{
		$this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
	}

	public static function portalKey(): string
	{
		return 'portal';
	}

	public static function userKey(int $userId): string
	{
		return 'user_' . $userId;
	}

	public function readPortal(\DateTimeImmutable $now): ?array
	{
		return $this->readFresh(self::portalKey(), $now);
	}

	public function readUser(int $userId, \DateTimeImmutable $now): ?array
	{
		return $this->readFresh(self::userKey($userId), $now);
	}

	public function writePortal(array $data): bool
	{
		return $this->writeVersioned(self::portalKey(), $data, $data['version'] ?? null);
	}

	public function writeUser(int $userId, array $user, int $version): bool
	{
		return $this->writeVersioned(self::userKey($userId), $user, $version);
	}

	public function dropPortal(int $pushVersion): void
	{
		$this->drop(self::portalKey(), $pushVersion);
	}

	public function dropUsers(array $userIds, int $pushVersion): void
	{
		foreach (array_unique(array_map('intval', $userIds)) as $userId)
		{
			if ($userId > 0)
			{
				$this->drop(self::userKey($userId), $pushVersion);
			}
		}
	}

	public function pause(string $key, int $seconds): void
	{
		$seconds = min(max($seconds, 1), self::MAX_PAUSE_SECONDS);

		$this->store(
			self::PAUSE_PREFIX . $key,
			['expiresAt' => $this->timestamp() + $seconds],
			$seconds,
		);
	}

	public function isPaused(string $key): bool
	{
		return $this->load(self::PAUSE_PREFIX . $key, self::MAX_PAUSE_SECONDS, $this->timestamp()) !== null;
	}

	private function readFresh(string $key, \DateTimeImmutable $now): ?array
	{
		$timestamp = $now->getTimestamp();
		$entry = $this->load(self::ENTRY_PREFIX . $key, self::TTL, $timestamp);
		if ($entry === null || !is_array($entry['payload'] ?? null))
		{
			return null;
		}

		// The floor check of a write is not atomic with a push: a write that passed it may land after
		// the push, so an entry below the floor is treated as absent.
		if ((int)($entry['version'] ?? 0) < $this->floor($key, $timestamp))
		{
			return null;
		}

		$nextResetAt = $this->parseMoment($entry['payload']['nextResetAt'] ?? null);
		if ($nextResetAt !== null && $nextResetAt <= $now)
		{
			return null;
		}

		return $entry['payload'];
	}

	private function writeVersioned(string $key, array $payload, mixed $version): bool
	{
		if (!is_int($version))
		{
			return false;
		}

		// Another writer holds the key: skip caching instead of waiting, the caller still gets its answer.
		if (!$this->lockKey($key))
		{
			return false;
		}

		try
		{
			$now = $this->timestamp();
			$current = $this->load(self::ENTRY_PREFIX . $key, self::TTL, $now);
			if ($current !== null && $version < (int)$current['version'])
			{
				return false;
			}

			if ($version < $this->floor($key, $now))
			{
				return false;
			}

			$this->store(
				self::ENTRY_PREFIX . $key,
				[
					'version' => $version,
					'payload' => $payload,
					'expiresAt' => $now + self::TTL,
				],
				self::TTL,
			);

			return true;
		}
		finally
		{
			$this->unlockKey($key);
		}
	}

	protected function lockKey(string $key, int $timeout = 0): bool
	{
		return Application::getConnection()->lock(self::LOCK_PREFIX . $key, $timeout);
	}

	protected function unlockKey(string $key): void
	{
		Application::getConnection()->unlock(self::LOCK_PREFIX . $key);
	}

	private function drop(string $key, int $pushVersion): void
	{
		// A push must not be lost: without the lock the entry is still dropped and the floor raised.
		$locked = $this->lockKey($key, self::DROP_LOCK_TIMEOUT);

		try
		{
			$now = $this->timestamp();

			Cache::createInstance()->clean(self::ENTRY_PREFIX . $key, $this->dir);
			$this->store(
				self::FLOOR_PREFIX . $key,
				[
					'version' => max($this->floor($key, $now), $pushVersion),
					'expiresAt' => $now + self::FLOOR_TTL,
				],
				self::FLOOR_TTL,
			);
		}
		finally
		{
			if ($locked)
			{
				$this->unlockKey($key);
			}
		}
	}

	private function floor(string $key, int $now): int
	{
		$floor = $this->load(self::FLOOR_PREFIX . $key, self::FLOOR_TTL, $now);

		return $floor !== null ? (int)$floor['version'] : 0;
	}

	private function load(string $name, int $ttl, int $now): ?array
	{
		$cache = Cache::createInstance();
		if (!$cache->initCache($ttl, $name, $this->dir))
		{
			return null;
		}

		$value = $cache->getVars();
		if (!is_array($value) || !is_int($value['expiresAt'] ?? null) || $value['expiresAt'] <= $now)
		{
			return null;
		}

		return $value;
	}

	private function store(string $name, array $value, int $ttl): void
	{
		$cache = Cache::createInstance();
		$cache->forceRewriting(true);
		if ($cache->startDataCache($ttl, $name, $this->dir))
		{
			$cache->endDataCache($value);
		}
	}

	private function parseMoment(mixed $value): ?\DateTimeImmutable
	{
		if (!is_string($value) || $value === '')
		{
			return null;
		}

		try
		{
			return new \DateTimeImmutable($value);
		}
		catch (\Exception)
		{
			return null;
		}
	}

	private function timestamp(): int
	{
		return ($this->clock)()->getTimestamp();
	}
}
