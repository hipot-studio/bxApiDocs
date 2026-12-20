<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Application;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Type\DateTime;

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
	public const UNAVAILABLE = ['availability' => 'unavailable', 'actualAt' => null, 'version' => null, 'payload' => null];
	public const TTL = 300;
	public const DIR = '/vibecodeconnector/ai_limits/';
	public const MAX_PAUSE_SECONDS = 3600;

	private const SNAPSHOT_PREFIX = 'snapshot_';
	private const FLOOR_PREFIX = 'floor_';
	private const PAUSE_PREFIX = 'pause_';
	private const LOCK_PREFIX = 'vibecodeconnector.ai_limits.';
	private const DROP_LOCK_TIMEOUT = 2;
	// Invalidation markers must outlive every historical percentage they can revoke.
	private const MARKER_TTL = AiLimitsLastSuccessStore::TTL;
	private const REQUEST_TTL = 2 * self::TTL;

	public function __construct(
		private readonly string $dir = self::DIR,
		private readonly ?DateTime $now = null,
	)
	{
	}

	public static function portalKey(): string
	{
		return 'portal';
	}

	public static function userKey(int $userId): string
	{
		return 'user_' . $userId;
	}

	public function portalRequestToken(): array
	{
		return $this->requestToken(self::portalKey());
	}

	public function isPortalRequestCurrent(array $requestToken): bool
	{
		return $this->requestIsCurrent(self::portalKey(), $requestToken);
	}

	public function userRequestToken(int $userId): array
	{
		return $this->requestToken(self::userKey($userId));
	}

	private function requestToken(string $key): array
	{
		return [
			'generation' => $this->generation($key),
			'startedAt' => $this->timestamp(),
		];
	}

	public function invalidatePortal(): void
	{
		(new AiLimitsUsageCache($this, $this->dir . 'usage/'))->invalidate();
		$this->invalidate(self::portalKey());
	}

	public function invalidateUser(int $userId): void
	{
		if ($userId <= 0)
		{
			return;
		}
		$this->invalidate(self::userKey($userId));
	}

	private function invalidate(string $key): void
	{
		$locked = $this->lockKey($key, self::DROP_LOCK_TIMEOUT);
		try
		{
			// Fence late current stores even if the lock timed out; historical success may still complete.
			$this->store('generation_' . $key, [
				'value' => bin2hex(random_bytes(16)), 'resetAt' => $this->timestamp(),
				'version' => $this->getLastSuccess($key)['version'] ?? null,
				'expiresAt' => $this->timestamp() + self::MARKER_TTL,
			], self::MARKER_TTL);
			Cache::createInstance()->clean(self::SNAPSHOT_PREFIX . $key, $this->dir);
		}
		finally
		{
			if ($locked)
			{
				$this->unlockKey($key);
			}
		}
	}

	private function generation(string $key): string
	{
		return $this->load('generation_' . $key, self::MARKER_TTL, $this->timestamp())['value'] ?? '';
	}

	private function requestIsCurrent(string $key, ?array $requestToken): bool
	{
		// Expired captures fail closed even after an initially empty generation marker expires.
		return $requestToken === null || (
			is_int($requestToken['startedAt'] ?? null)
			&& $this->timestamp() - $requestToken['startedAt'] < self::REQUEST_TTL
			&& ($requestToken['generation'] ?? null) === $this->generation($key)
		);
	}

	public function dropPortal(int $pushVersion): void
	{
		(new AiLimitsUsageCache($this, $this->dir . 'usage/'))->invalidate();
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
		return $this->remainingPauseSeconds($key) !== null;
	}

	public function remainingPauseSeconds(string $key): ?int
	{
		$now = $this->timestamp();
		$entry = $this->load(self::PAUSE_PREFIX . $key, self::MAX_PAUSE_SECONDS, $now);

		return $entry === null ? null : $entry['expiresAt'] - $now;
	}

	public function shouldRefresh(string $key, array $snapshot, bool $force = false): bool
	{
		if ($force)
		{
			return !$this->isPaused($key);
		}

		if ($snapshot['availability'] === 'fresh' || $this->isPaused($key))
		{
			return false;
		}

		// Cache a platform-reported outage for the normal poll interval.
		$current = $this->load(self::SNAPSHOT_PREFIX . $key, self::TTL, $this->timestamp());

		return !($current['windowsUnavailable'] ?? false)
			|| $current['generation'] !== $this->generation($key)
			|| !$this->isVersionCurrent($key, $current['version']);
	}

	public function isVersionCurrent(string $scopeKey, int $version): bool
	{
		$now = $this->timestamp();
		$current = $this->load(self::SNAPSHOT_PREFIX . $scopeKey, self::TTL, $now);
		$history = $this->getLastSuccess($scopeKey);

		return $this->validScope($scopeKey)
			&& $version >= $this->floor($scopeKey, $now)
			&& ($version >= (int)($current['version'] ?? 0) || ($current['generation'] ?? '') !== $this->generation($scopeKey))
			&& $version >= (int)($history['version'] ?? 0);
	}

	public function getLastSuccess(string $scopeKey): ?array
	{
		return $this->validScope($scopeKey) ? $this->history()->read($scopeKey) : null;
	}

	public function getSnapshot(string $scopeKey): array
	{
		return $this->snapshot($scopeKey);
	}

	/** Pass an initialized flag to detect responses discarded by the cache's version or generation checks. */
	public function acceptResponse(
		string $scopeKey, array $payload, mixed $actualAt, mixed $version, ?array $requestToken = null,
		?bool &$superseded = null,
	): array
	{
		$answer = $this->snapshot($scopeKey, $payload, $actualAt, $version, $requestToken, $superseded);
		if ($answer['availability'] !== 'fresh' && is_int($version))
		{
			// A concurrent refresh may already have stored a newer usable answer.
			$cached = $this->getSnapshot($scopeKey);
			if ($cached['availability'] !== 'unavailable' && $cached['version'] > $version)
			{
				return $cached;
			}
		}

		return $answer;
	}

	private function snapshot(
		string $scopeKey,
		?array $payload = null,
		mixed $actualAt = null,
		mixed $version = null,
		?array $requestToken = null,
		?bool &$superseded = null,
	): array
	{
		$unavailable = self::UNAVAILABLE;
		if (!$this->validScope($scopeKey))
		{
			return $unavailable;
		}

		$locked = $payload !== null && $this->lockKey($scopeKey);
		try
		{
			$now = new DateTime();
			$history = $this->getLastSuccess($scopeKey);
			$tierRecord = null;
			$candidate = $payload === null
				? $this->load(self::SNAPSHOT_PREFIX . $scopeKey, self::TTL, $now->getTimestamp())
				: [
				'payload' => $payload, 'actualAt' => $actualAt, 'version' => $version,
				'expiresAt' => $now->getTimestamp() + self::TTL,
			];
			$reset = $this->load('generation_' . $scopeKey, self::MARKER_TTL, $now->getTimestamp());
			$generation = $reset['value'] ?? '';
			$candidateGeneration = $payload === null
				? ($candidate['generation'] ?? '')
				: ($requestToken['generation'] ?? $generation);
			$source = PlatformDate::parse($candidate['actualAt'] ?? null);
			$windowsUnavailable = $candidate !== null && $this->windowsUnavailable($candidate['payload']);
			$validResponse = $candidate !== null && is_int($candidate['version'] ?? null) && (
				($windowsUnavailable && ($candidate['actualAt'] ?? null) === null)
				|| ($source !== null && PlatformDate::compare($source, $now) <= 0)
			);
			$valid = $validResponse && $candidateGeneration === $generation && (
				$source === null || $source->getTimestamp() >= ($reset['resetAt'] ?? 0)
				|| (isset($reset['version']) && $candidate['version'] > $reset['version'])
			);
			if ($valid)
			{
				$unavailable['actualAt'] = $source?->format('Y-m-d\TH:i:s\Z');
				$unavailable['version'] = $candidate['version'];
			}
			if ($valid && $this->requestIsCurrent($scopeKey, $requestToken)
				&& $this->isVersionCurrent($scopeKey, $candidate['version']))
			{
				if ($scopeKey !== self::portalKey() && ($payload !== null || $windowsUnavailable))
				{
					$tierRecord = $this->tierRecordForResponse(
						$scopeKey, $candidate, $candidateGeneration, $history, $windowsUnavailable,
					);
				}
				if ($payload !== null)
				{
					$response = [
						'actualAt' => $unavailable['actualAt'], 'version' => $version,
						'generation' => $candidateGeneration, 'payload' => $payload,
						'expiresAt' => $candidate['expiresAt'], 'windowsUnavailable' => $windowsUnavailable,
					];
					if (!$windowsUnavailable)
					{
						$history = $response;
					}
					if ($locked)
					{
						try
						{
							$this->persistSnapshot($scopeKey, $response, $source);
							if ($tierRecord !== null)
							{
								$this->store('tier_' . $scopeKey, $tierRecord, AiLimitsLastSuccessStore::TTL);
							}
						}
						catch (\Throwable)
						{
							// The response can still be used when persistence fails.
						}
					}
				}
				if ($this->requestIsCurrent($scopeKey, $requestToken)
					&& !$windowsUnavailable && $candidate['expiresAt'] > $this->timestamp()
					&& $this->withinBoundaries($candidate['payload'], new DateTime())
					&& $this->isVersionCurrent($scopeKey, $candidate['version'])
					&& $candidateGeneration === $this->generation($scopeKey))
				{
					$receivedAt = DateTime::createFromTimestamp($candidate['expiresAt'] - self::TTL);

					return array_replace($unavailable, [
						'availability' => 'fresh', 'payload' => $candidate['payload'],
						'receivedAt' => $receivedAt->setTimeZone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
					]);
				}
			}
			if ($superseded !== null && $validResponse && !$windowsUnavailable && $candidate['version'] >= 0)
			{
				$superseded = !$valid || !$this->requestIsCurrent($scopeKey, $requestToken)
					|| !$this->isVersionCurrent($scopeKey, $candidate['version']);
			}
			if ($scopeKey !== self::portalKey())
			{
				$tierRecord ??= $this->getTierRecord($scopeKey, $history);
				$tierAt = PlatformDate::parse($tierRecord['tier']['actualAt'] ?? null);
				if ($tierAt !== null && $tierAt->getTimestamp() + AiLimitsLastSuccessStore::TTL > $now->getTimestamp()
					&& PlatformDate::compare($tierAt, $now) <= 0
					&& $this->isVersionCurrent($scopeKey, $tierRecord['version'])
					&& $tierRecord['generation'] === $this->generation($scopeKey))
				{
					$unavailable['displayTier'] = $tierRecord['tier'];
				}
			}
			if ($history !== null && $this->isVersionCurrent($scopeKey, $history['version'])
				&& ($history['generation'] ?? null) === $this->generation($scopeKey))
			{
				$source = PlatformDate::parse($history['actualAt']);
				if ($source !== null && PlatformDate::compare($source, $now) <= 0
					&& $source->getTimestamp() + AiLimitsLastSuccessStore::TTL > $now->getTimestamp())
				{
					$windows = $this->historicalWindows($history['payload'], $now);
					if ($windows !== [])
					{
						return [
							'availability' => 'stale', 'actualAt' => $history['actualAt'],
							'version' => $history['version'], 'payload' => ['windows' => $windows],
						] + $unavailable;
					}
				}
			}

			return $unavailable;
		}
		finally
		{
			if ($locked)
			{
				$this->unlockKey($scopeKey);
			}
		}
	}

	private function getTierRecord(string $key, ?array $history): ?array
	{
		$record = $this->load('tier_' . $key, AiLimitsLastSuccessStore::TTL, $this->timestamp());
		if ($record !== null || $history === null)
		{
			return $record;
		}

		// User snapshots written before display tiers were cached are still usable.
		return $this->datedTierRecord($history, $history['generation'] ?? '');
	}

	private function datedTierRecord(array $entry, string $generation): array
	{
		$user = $entry['payload'];
		$code = $user['personalContext']['effectiveTier'] ?? null;
		$source = PlatformDate::parse($entry['actualAt'] ?? null);
		$tier = ($user['state'] ?? null) !== 'BLOCKED' && is_string($code) && trim($code) !== '' && $source !== null
			? ['code' => $code, 'actualAt' => $source->format('Y-m-d\TH:i:s\Z')]
			: null;

		return [
			'generation' => $generation,
			'version' => $entry['version'],
			'tier' => $tier,
			'expiresAt' => $this->timestamp() + AiLimitsLastSuccessStore::TTL,
		];
	}

	private function tierRecordForResponse(
		string $key,
		array $entry,
		string $generation,
		?array $history,
		bool $windowsUnavailable,
	): array
	{
		$current = $this->datedTierRecord($entry, $generation);
		$previous = $this->getTierRecord($key, $history);
		if ($previous === null || $previous['generation'] !== $generation)
		{
			return $current;
		}
		if ($previous['version'] > $current['version'])
		{
			return $previous;
		}

		$user = $entry['payload'];
		$context = array_key_exists('personalContext', $user) ? $user['personalContext'] : [];
		if ($windowsUnavailable && isset($previous['tier']) && ($user['state'] ?? null) !== 'BLOCKED'
			&& is_array($context) && ($user['linked'] ?? null) !== false && ($context['coworkLinked'] ?? null) !== false
			&& (!array_key_exists('effectiveTier', $context)
				|| ($entry['actualAt'] === null && $context['effectiveTier'] === $previous['tier']['code']))
			&& $this->isVersionCurrent($key, $previous['version']))
		{
			$current['tier'] = $previous['tier'];
		}

		return $current;
	}

	protected function persistSnapshot(string $scopeKey, array $response, ?DateTime $source): void
	{
		if (!$response['windowsUnavailable'] && $source !== null)
		{
			$history = $response;
			unset($history['expiresAt'], $history['windowsUnavailable']);
			$this->history()->write($scopeKey, $history, $source);
		}
		$this->store(self::SNAPSHOT_PREFIX . $scopeKey, $response, self::TTL);
	}

	private function windowsUnavailable(array $payload): bool
	{
		$windows = $payload['windows'] ?? [];
		if (!is_array($windows))
		{
			return true;
		}
		foreach ($windows as $window)
		{
			if (($window['status'] ?? null) !== 'unavailable')
			{
				return false;
			}
		}

		return $windows !== [];
	}

	private function history(): AiLimitsLastSuccessStore
	{
		return new AiLimitsLastSuccessStore($this->dir);
	}

	private function validScope(string $scopeKey): bool
	{
		return $scopeKey === 'portal' || preg_match('/^user_[1-9][0-9]*$/D', $scopeKey) === 1;
	}

	private function withinBoundaries(array $payload, DateTime $now): bool
	{
		if ($this->hasElapsedReset($payload, $now))
		{
			return false;
		}
		if (isset($payload['reset']['validUntil']))
		{
			$validUntil = PlatformDate::parse($payload['reset']['validUntil']);
			if ($validUntil === null || PlatformDate::compare($now, $validUntil) >= 0)
			{
				return false;
			}
		}
		foreach ($payload['windows'] ?? [] as $window)
		{
			if (!is_array($window) || $this->hasElapsedReset($window, $now))
			{
				return false;
			}
		}

		return true;
	}

	private function historicalWindows(array $payload, DateTime $now): array
	{
		if ($this->hasElapsedReset($payload, $now))
		{
			return [];
		}
		$windows = [];
		foreach ($payload['windows'] ?? [] as $window)
		{
			if (!is_array($window) || !is_string($window['id'] ?? null) || ($window['status'] ?? null) === 'unavailable'
				|| $this->hasElapsedReset($window, $now))
			{
				continue;
			}
			$percent = $window['usedPercent'] ?? null;
			$windows[] = [
				'id' => $window['id'],
				'usedPercent' => (is_int($percent) || is_float($percent)) && is_finite((float)$percent)
					&& $percent >= 0 ? $percent : null,
			];
		}

		return $windows;
	}

	private function hasElapsedReset(array $data, DateTime $now): bool
	{
		foreach (['nextResetAt', 'resetAt', 'blockedUntil'] as $field)
		{
			if (isset($data[$field]))
			{
				$moment = PlatformDate::parse($data[$field]);
				if ($moment === null || PlatformDate::compare($now, $moment) >= 0)
				{
					return true;
				}
			}
		}

		return false;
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

			Cache::createInstance()->clean(self::SNAPSHOT_PREFIX . $key, $this->dir);
			$this->store(
				self::FLOOR_PREFIX . $key,
				[
					'version' => max($this->floor($key, $now), $pushVersion),
					'expiresAt' => $now + self::MARKER_TTL,
				],
				self::MARKER_TTL,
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
		$floor = $this->load(self::FLOOR_PREFIX . $key, self::MARKER_TTL, $now);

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

	private function timestamp(): int
	{
		return ($this->now ?? new DateTime())->getTimestamp();
	}
}
