<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Result;
use Bitrix\Main\Service\MicroService\Client as MicroserviceClient;
use Bitrix\Vibecodeconnector\Internal\Dto\AiLimits\AiSubscriptionState;
use Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24\PortalMemberId;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\BaseEndpointProvider;

class AiLimitsReader
{
	public const DEFAULT_RETRY_AFTER_SECONDS = AiLimitsRateLimit::DEFAULT_RETRY_AFTER_SECONDS;
	public const FAILURE_PAUSE_SECONDS = 60;
	public const REFUSAL_PAUSE_SECONDS = 300;

	private const ERROR_RATE_LIMITED = 'RATE_LIMITED';
	// Deliberate refusals of the platform: they do not go away within seconds.
	private const REFUSAL_CODES = ['FEATURE_DISABLED', 'NOT_REGISTERED', 'PORTAL_SUSPENDED'];
	// Rejected by the client before a request: the platform was not involved.
	private const LOCAL_CODES = [
		AiLimitsClient::ERROR_INVALID_USER_IDS,
		AiLimitsClient::ERROR_TOO_MANY_USER_IDS,
	];

	public function __construct(
		private ?AiLimitsClient $client = null,
		private ?AiLimitsCache $cache = null,
		private ?AiSubscriptionStateProvider $subscriptionProvider = null,
		private ?PortalMemberId $memberId = null,
	)
	{
	}

	public function getUserSnapshot(int $userId, bool $refresh = false): array
	{
		return $userId > 0 ? $this->userSnapshots([$userId], $refresh)[$userId] : AiLimitsCache::UNAVAILABLE;
	}

	public function getPortalSnapshot(): array
	{
		return $this->portalSnapshot();
	}

	public function refreshPortalSnapshot(): array
	{
		return $this->portalSnapshot(true);
	}

	private function portalSnapshot(bool $refresh = false): array
	{
		$key = AiLimitsCache::portalKey();
		if (!AiLimitsAvailability::isEnabled('company'))
		{
			return AiLimitsCache::UNAVAILABLE;
		}

		try
		{
			$snapshot = $this->getCache()->getSnapshot($key);
			if (!$this->getCache()->shouldRefresh($key, $snapshot, $refresh))
			{
				return $snapshot;
			}

			$memberId = $this->resolveMemberId();
			if ($memberId === null || ($subscription = $this->resolveSubscriptionState()) === null)
			{
				return $snapshot;
			}

			$token = $this->getCache()->portalRequestToken();
			try
			{
				$result = $this->getClient()->fetchPortal($memberId, $subscription);
			}
			catch (\Throwable)
			{
				$this->pauseKeys([$key], self::FAILURE_PAUSE_SECONDS);

				return $this->withRefreshStatus($this->getCache()->getSnapshot($key), $refresh, 'error');
			}
			if (!$result->isSuccess())
			{
				$this->handleFailure($result, [$key]);

				return $this->withRefreshStatus($this->getCache()->getSnapshot($key), $refresh, 'error');
			}

			$data = $result->getData();

			return $this->acceptSnapshot($key, $data, $data, $token, $refresh);
		}
		catch (\Throwable)
		{
			return AiLimitsCache::UNAVAILABLE;
		}
	}

	public function getUser(int $userId): ?array
	{
		return $this->freshPayload($this->getUserSnapshot($userId));
	}

	public function getPortal(): ?array
	{
		return $this->freshPayload($this->getPortalSnapshot());
	}

	/** @return array<int, array|null> Fresh payload for each valid requested id, in input order. */
	public function getUsers(array $userIds): array
	{
		return array_map($this->freshPayload(...), $this->userSnapshots($this->normalizeUserIds($userIds)));
	}

	private function freshPayload(array $snapshot): ?array
	{
		return $snapshot['availability'] === 'fresh' ? $snapshot['payload'] : null;
	}

	private function userSnapshots(array $userIds, bool $refresh = false): array
	{
		$snapshots = array_fill_keys($userIds, AiLimitsCache::UNAVAILABLE);
		try
		{
			$missing = [];
			foreach ($userIds as $userId)
			{
				if (!AiLimitsAvailability::isEnabled('personal', $userId))
				{
					continue;
				}
				$key = AiLimitsCache::userKey($userId);
				$snapshots[$userId] = $this->getCache()->getSnapshot($key);
				if ($this->getCache()->shouldRefresh($key, $snapshots[$userId], $refresh))
				{
					$missing[] = $userId;
				}
			}

			if ($missing !== [] && ($memberId = $this->resolveMemberId()) !== null)
			{
				foreach (array_chunk($missing, AiLimitsClient::MAX_USER_IDS) as $batch)
				{
					$answers = $this->fetchUsers($memberId, $batch, $refresh);
					foreach ($batch as $userId)
					{
						$snapshots[$userId] = $answers[$userId] ?? $this->withRefreshStatus(
							$this->getCache()->getSnapshot(AiLimitsCache::userKey($userId)), $refresh, 'error',
						);
					}
				}
			}
		}
		catch (\Throwable)
		{
			return $snapshots;
		}

		return $snapshots;
	}

	private function fetchUsers(string $memberId, array $userIds, bool $refresh): array
	{
		$tokens = [];
		foreach ($userIds as $userId)
		{
			$tokens[$userId] = $this->getCache()->userRequestToken($userId);
		}

		$keys = $this->userKeys($userIds);
		try
		{
			$result = $this->getClient()->fetchUsers($memberId, $userIds);
		}
		catch (\Throwable)
		{
			$this->pauseKeys($keys, self::FAILURE_PAUSE_SECONDS);

			return [];
		}
		if (!$result->isSuccess())
		{
			$this->handleFailure($result, $keys);

			return [];
		}

		$data = $result->getData();
		$users = $this->indexUsers($data['users'] ?? null, $userIds);
		$absent = array_values(array_diff($userIds, array_keys($users)));
		$this->pauseKeys($this->userKeys($absent), self::FAILURE_PAUSE_SECONDS);

		$envelopeNoBlockMode = ($data['personalCuetNoBlockMode'] ?? null) === true;
		$snapshots = [];
		foreach ($users as $userId => $user)
		{
			if ($envelopeNoBlockMode || ($user['personalCuetNoBlockMode'] ?? null) === true)
			{
				$user['personalCuetNoBlockMode'] = true;
			}
			else
			{
				unset($user['personalCuetNoBlockMode']);
			}
			$snapshots[$userId] = $this->acceptSnapshot(
				AiLimitsCache::userKey($userId), $user, $data, $tokens[$userId], $refresh,
			);
		}

		return $snapshots;
	}

	private function acceptSnapshot(string $key, array $payload, array $envelope, array $token, bool $refresh): array
	{
		$version = $envelope['version'] ?? null;
		$superseded = $refresh ? false : null;
		$snapshot = $this->getCache()->acceptResponse(
			$key, $payload, $envelope['actualAt'] ?? null, $version, $token, $superseded,
		);
		if ($superseded)
		{
			return $snapshot;
		}
		// An invalid response can still return a newer cached snapshot for display.
		$accepted = $snapshot['availability'] === 'fresh' && $snapshot['version'] === $version;

		return $this->withRefreshStatus($snapshot, $refresh, $accepted ? 'success' : 'error');
	}

	private function withRefreshStatus(array $snapshot, bool $refresh, string $status): array
	{
		return $refresh ? $snapshot + ['refreshStatus' => $status] : $snapshot;
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, array>
	 */
	private function indexUsers(mixed $list, array $userIds): array
	{
		if (!is_array($list))
		{
			return [];
		}

		$requested = array_flip($userIds);
		$users = [];
		foreach ($list as $user)
		{
			$userId = is_array($user) ? $this->parseUserId($user['bitrixUserId'] ?? null) : null;
			if ($userId !== null && isset($requested[$userId]) && !isset($users[$userId]))
			{
				$users[$userId] = $user;
			}
		}

		return $users;
	}

	/**
	 * @return int[]
	 */
	private function normalizeUserIds(array $userIds): array
	{
		$normalized = [];
		foreach ($userIds as $userId)
		{
			$userId = $this->parseUserId($userId);
			if ($userId !== null)
			{
				$normalized[$userId] = $userId;
			}
		}

		return array_values($normalized);
	}

	private function parseUserId(mixed $value): ?int
	{
		$userId = is_int($value) || is_string($value)
			? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
			: false;

		return $userId === false ? null : $userId;
	}

	/**
	 * @param int[] $userIds
	 * @return string[]
	 */
	private function userKeys(array $userIds): array
	{
		return array_map(AiLimitsCache::userKey(...), $userIds);
	}

	private function resolveMemberId(): ?string
	{
		return ($this->memberId ??= new PortalMemberId())->get();
	}

	private function resolveSubscriptionState(): ?AiSubscriptionState
	{
		try
		{
			$current = $this->getSubscriptionProvider()->getState();
			if (MicroserviceClient::getPortalType() === MicroserviceClient::TYPE_BITRIX24)
			{
				return (new PortalAiSubscriptionConfirmation())->confirm($current);
			}

			return $current;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function handleFailure(Result $result, array $keys): void
	{
		$error = $result->getErrors()[0] ?? null;
		$code = (string)$error?->getCode();
		if (in_array($code, self::LOCAL_CODES, true))
		{
			return;
		}

		$seconds = match (true)
		{
			$code === self::ERROR_RATE_LIMITED => AiLimitsRateLimit::retryAfterSeconds($error->getCustomData()),
			in_array($code, self::REFUSAL_CODES, true) => self::REFUSAL_PAUSE_SECONDS,
			default => self::FAILURE_PAUSE_SECONDS,
		};
		$this->pauseKeys($keys, $seconds);
	}

	private function pauseKeys(array $keys, int $seconds): void
	{
		foreach ($keys as $key)
		{
			try
			{
				$this->getCache()->pause($key, $seconds);
			}
			catch (\Throwable)
			{
				// Keep the available snapshots if the cache cannot record a pause.
				return;
			}
		}
	}

	private function getClient(): AiLimitsClient
	{
		return $this->client ??= new AiLimitsClient((new BaseEndpointProvider())->getBaseUrl());
	}

	private function getCache(): AiLimitsCache
	{
		return $this->cache ??= new AiLimitsCache();
	}

	private function getSubscriptionProvider(): AiSubscriptionStateProvider
	{
		return $this->subscriptionProvider ??= ServiceLocator::getInstance()->get(AiSubscriptionStateProvider::class);
	}
}
