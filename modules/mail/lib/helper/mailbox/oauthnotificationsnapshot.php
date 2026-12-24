<?php

declare(strict_types=1);

namespace Bitrix\Mail\Helper\Mailbox;

use Bitrix\Main\Data\Cache;
use Bitrix\Main\Security\Random;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Web\Json;

class OAuthNotificationSnapshot
{
	public const TTL = 900;
	public const CHUNK_SIZE = 256;
	private const PURPOSE = 'mail.oauthRecovery.v1';
	private const RECOVERY_PURPOSE = 'mail.oauthRecovery.context.v1';
	private \Closure $cacheFactory;

	public function __construct(?callable $cacheFactory = null)
	{
		$this->cacheFactory = \Closure::fromCallable($cacheFactory ?? static fn() => Cache::createInstance());
	}

	public function scope(int $userId, string $sessionScope): string
	{
		return hash('sha256', $userId . ':' . $sessionScope);
	}

	public function create(int $userId, string $sessionScope, string $groupKey, iterable $members, int $now): ?array
	{
		$payload = [
			'v' => 1, 'snapshotId' => bin2hex(Random::getBytes(32)), 'userId' => $userId,
			'sessionScope' => $this->scope($userId, $sessionScope), 'groupKey' => $groupKey,
			'expiresAt' => $now + self::TTL,
		];
		$dir = $this->directory($payload);
		$chunk = [];
		$index = 0;
		$count = 0;
		foreach ($members as $member)
		{
			$chunk[] = $member;
			$count++;
			if (count($chunk) === self::CHUNK_SIZE)
			{
				if (!$this->writeChunk($dir, $index++, $chunk, self::TTL))
				{
					return null;
				}
				$chunk = [];
			}
		}
		if ($chunk !== [] && !$this->writeChunk($dir, $index++, $chunk, self::TTL))
		{
			return null;
		}
		$manifest = [
			'v' => 1, 'createdAt' => $now, 'expiresAt' => $payload['expiresAt'],
			'groupKey' => $groupKey, 'count' => $count, 'chunkCount' => $index,
		];
		if (!$this->write('manifest', $dir, $manifest, self::TTL))
		{
			return null;
		}

		if ($this->load($payload, $now) === null)
		{
			return null;
		}

		return $payload + ['token' => (new Signer())->sign(Json::encode($payload), self::PURPOSE)];
	}

	public function validate(int $userId, string $sessionScope, string $token): array
	{
		try
		{
			if (strlen($token) > 2048)
			{
				throw new \UnexpectedValueException();
			}
			$data = Json::decode((new Signer())->unsign($token, self::PURPOSE));
			if (!is_array($data) || count($data) !== 6 || ($data['v'] ?? null) !== 1
				|| ($data['userId'] ?? null) !== $userId || $userId <= 0
				|| !is_string($data['snapshotId'] ?? null)
				|| preg_match('/^[a-f0-9]{64}$/D', $data['snapshotId']) !== 1
				|| !is_string($data['sessionScope'] ?? null)
				|| !hash_equals($this->scope($userId, $sessionScope), $data['sessionScope'])
				|| !is_string($data['groupKey'] ?? null)
				|| preg_match('/^[a-f0-9]{64}$/D', $data['groupKey']) !== 1
				|| !is_int($data['expiresAt'] ?? null) || $data['expiresAt'] <= 0)
			{
				throw new \UnexpectedValueException();
			}

			return $data;
		}
		catch (\Throwable)
		{
			throw new \UnexpectedValueException('OAUTH_SNAPSHOT_INVALID');
		}
	}

	/** All chunks are validated before any membership is exposed to a consumer. */
	public function load(array $payload, int $now): ?array
	{
		$ttl = $payload['expiresAt'] - $now;
		if ($ttl <= 0 || $ttl > self::TTL)
		{
			return null;
		}
		$dir = $this->directory($payload);
		$manifest = $this->read('manifest', $dir, self::TTL);
		if (!is_array($manifest) || ($manifest['v'] ?? null) !== 1
			|| ($manifest['groupKey'] ?? null) !== $payload['groupKey']
			|| ($manifest['expiresAt'] ?? null) !== $payload['expiresAt']
			|| !is_int($manifest['createdAt'] ?? null) || $manifest['createdAt'] > $now
			|| $manifest['expiresAt'] - $manifest['createdAt'] !== self::TTL
			|| !is_int($manifest['count'] ?? null) || $manifest['count'] < 0
			|| !is_int($manifest['chunkCount'] ?? null)
			|| $manifest['chunkCount'] !== (int)ceil($manifest['count'] / self::CHUNK_SIZE))
		{
			return null;
		}
		$members = [];
		$lastId = 0;
		for ($index = 0; $index < $manifest['chunkCount']; $index++)
		{
			$chunk = $this->read('chunk:' . $index, $dir, self::TTL);
			$expected = min(self::CHUNK_SIZE, $manifest['count'] - $index * self::CHUNK_SIZE);
			if (!is_array($chunk) || ($chunk['v'] ?? null) !== 1 || ($chunk['index'] ?? null) !== $index
				|| !is_array($chunk['members'] ?? null) || count($chunk['members']) !== $expected)
			{
				return null;
			}
			foreach ($chunk['members'] as $member)
			{
				if (!is_array($member) || count($member) !== 2 || !is_int($member['mailboxId'] ?? null)
					|| $member['mailboxId'] <= $lastId || !is_string($member['episodeKey'] ?? null)
					|| preg_match('/^[a-f0-9]{32}$/D', $member['episodeKey']) !== 1)
				{
					return null;
				}
				$lastId = $member['mailboxId'];
				$members[$lastId] = $member['episodeKey'];
			}
		}

		return $members;
	}

	public function signRecoveryContext(
		int $userId, string $sessionScope, int $mailboxId, string $episodeKey,
		int $credentialEpoch, string $credentialIdentity, int $now,
	): string
	{
		return (new Signer())->sign(Json::encode([
			'v' => 1, 'userId' => $userId, 'scopeHash' => $this->scope($userId, $sessionScope),
			'mailboxId' => $mailboxId, 'episodeKey' => $episodeKey, 'credentialEpoch' => $credentialEpoch,
			'credentialIdentity' => $credentialIdentity, 'expiresAt' => $now + self::TTL,
		]), self::RECOVERY_PURPOSE);
	}

	public function verifyRecoveryContext(int $userId, string $sessionScope, string $token, int $now): array
	{
		try
		{
			if (strlen($token) > 2048)
			{
				throw new \UnexpectedValueException();
			}
			$data = Json::decode((new Signer())->unsign($token, self::RECOVERY_PURPOSE));
			if (!is_array($data) || count($data) !== 8 || ($data['v'] ?? null) !== 1
				|| $userId <= 0 || ($data['userId'] ?? null) !== $userId
				|| !is_string($data['scopeHash'] ?? null)
				|| !hash_equals($this->scope($userId, $sessionScope), $data['scopeHash'])
				|| !is_int($data['mailboxId'] ?? null) || $data['mailboxId'] <= 0
				|| !is_string($data['episodeKey'] ?? null)
				|| preg_match('/^[a-f0-9]{32}$/D', $data['episodeKey']) !== 1
				|| !is_int($data['credentialEpoch'] ?? null) || $data['credentialEpoch'] < 0
				|| !is_string($data['credentialIdentity'] ?? null)
				|| preg_match('/^[a-f0-9]{64}$/D', $data['credentialIdentity']) !== 1
				|| !is_int($data['expiresAt'] ?? null) || $data['expiresAt'] <= $now
				|| $data['expiresAt'] - $now > self::TTL)
			{
				throw new \UnexpectedValueException();
			}

			return $data;
		}
		catch (\Throwable)
		{
			throw new \UnexpectedValueException('OAUTH_RECOVERY_CONFLICT');
		}
	}

	public function current(int $userId, string $sessionScope, int $now): ?array
	{
		$data = $this->read('current', $this->currentDirectory($userId, $sessionScope), self::TTL);

		if (!is_array($data) || !is_int($data['expiresAt'] ?? null) || $data['expiresAt'] <= $now
			|| $data['expiresAt'] - $now > self::TTL || !is_string($data['version'] ?? null)
			|| preg_match('/^[a-f0-9]{64}$/D', $data['version']) !== 1 || !is_array($data['groups'] ?? null))
		{
			return null;
		}
		foreach ($data['groups'] as $key => $reference)
		{
			if (!is_string($key) || preg_match('/^[a-f0-9]{64}$/D', $key) !== 1
				|| !is_array($reference) || !is_string($reference['token'] ?? null)
				|| strlen($reference['token']) > 2048 || !is_int($reference['expiresAt'] ?? null)
				|| $reference['expiresAt'] < $data['expiresAt'] || $reference['expiresAt'] - $now > self::TTL)
			{
				return null;
			}
		}

		return $data;
	}

	public function saveCurrent(int $userId, string $sessionScope, array $data, int $now): void
	{
		$this->write('current', $this->currentDirectory($userId, $sessionScope), $data, $data['expiresAt'] - $now);
	}

	private function writeChunk(string $dir, int $index, array $members, int $ttl): bool
	{
		return $this->write('chunk:' . $index, $dir, ['v' => 1, 'index' => $index, 'members' => $members], $ttl);
	}

	private function directory(array $payload): string
	{
		$scope = $payload['sessionScope'];

		return '/mail/oauth-recovery/snapshots/' . substr(md5($scope), 2, 2) . '/' . $scope
			. '/' . $payload['snapshotId'] . '/';
	}

	private function currentDirectory(int $userId, string $sessionScope): string
	{
		$scope = $this->scope($userId, $sessionScope);

		return '/mail/oauth-recovery/snapshot-current/' . substr(md5($scope), 2, 2) . '/' . $scope . '/';
	}

	private function read(string $key, string $dir, int $ttl): mixed
	{
		$cache = ($this->cacheFactory)();

		try
		{
			return $cache->initCache($ttl, $key, $dir) ? $cache->getVars() : null;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function write(string $key, string $dir, array $data, int $ttl): bool
	{
		if ($ttl <= 0)
		{
			return false;
		}
		$cache = ($this->cacheFactory)();
		try
		{
			if ($key === 'current')
			{
				$cache->forceRewriting(true);
			}
			if (!$cache->startDataCache($ttl, $key, $dir))
			{
				return false;
			}
			$cache->endDataCache($data);

			return true;
		}
		catch (\Throwable)
		{
			$cache->abortDataCache();

			return false;
		}
	}
}
