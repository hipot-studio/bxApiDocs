<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Service;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24\PortalMemberId;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsCache;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsClient;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\BaseEndpointProvider;
use Bitrix\Vibecodeconnector\Public\Dto\AiSubscriptionState;
use Bitrix\Vibecodeconnector\Public\Provider\AiSubscriptionStateProvider;
use Psr\Log\LoggerInterface;

/**
 * AI limits of a user and of the portal as the Vibecode platform reports them.
 *
 * The answers are passed through without interpretation; any failure gives null and a warning
 * in the module log.
 */
final class AiLimitsService
{
	public const ERROR_MEMBER_ID_UNAVAILABLE = 'MEMBER_ID_UNAVAILABLE';
	public const ERROR_PROTOCOL = 'PROTOCOL_ERROR';
	public const ERROR_SUBSCRIPTION_STATE_UNAVAILABLE = 'SUBSCRIPTION_STATE_UNAVAILABLE';
	public const ERROR_UNEXPECTED = 'UNEXPECTED_ERROR';
	public const DEFAULT_RETRY_AFTER_SECONDS = 60;
	public const FAILURE_PAUSE_SECONDS = 60;
	public const REFUSAL_PAUSE_SECONDS = 300;

	private const LOGGER_ID = 'vibecodeconnector.ai_limits';
	private const FAILURE_MESSAGE = 'AI limits request failed';
	private const ERROR_RATE_LIMITED = 'RATE_LIMITED';
	// Deliberate refusals of the platform: they do not go away within seconds.
	private const REFUSAL_CODES = ['FEATURE_DISABLED', 'NOT_REGISTERED', 'PORTAL_SUSPENDED'];
	// Rejected by the client before a request: the platform was not involved.
	private const LOCAL_CODES = [
		AiLimitsClient::ERROR_INVALID_USER_IDS,
		AiLimitsClient::ERROR_TOO_MANY_USER_IDS,
	];
	private const SCOPE_PORTAL = 'portal';
	private const SCOPE_USER = 'user';

	private readonly \Closure $clock;

	public function __construct(
		private ?AiLimitsClient $client = null,
		private ?AiLimitsCache $cache = null,
		private ?AiSubscriptionStateProvider $subscriptionProvider = null,
		private ?PortalMemberId $memberId = null,
		private ?LoggerInterface $logger = null,
		?\Closure $clock = null,
	)
	{
		$this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
	}

	public function getUser(int $userId): ?array
	{
		if ($userId <= 0)
		{
			return null;
		}

		return $this->getUsers([$userId])[$userId];
	}

	/**
	 * Limits of several users: fresh cache entries as they are, the rest by aiLimits.user.get
	 * in batches of AiLimitsClient::MAX_USER_IDS. Paused users are not requested.
	 *
	 * @param int[] $userIds positive ids; duplicates are collapsed, other values are dropped
	 * @return array<int, array|null> a key for every valid requested id, in the order of the input
	 */
	public function getUsers(array $userIds): array
	{
		$userIds = $this->normalizeUserIds($userIds);

		try
		{
			return $this->loadUsers($userIds);
		}
		catch (\Throwable $exception)
		{
			$this->handleUnexpected($exception, [], $this->userContext($userIds));

			return array_fill_keys($userIds, null);
		}
	}

	public function getPortal(): ?array
	{
		$context = ['scope' => self::SCOPE_PORTAL];

		try
		{
			return $this->loadPortal($context);
		}
		catch (\Throwable $exception)
		{
			$this->handleUnexpected($exception, [], $context);

			return null;
		}
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, array|null>
	 */
	private function loadUsers(array $userIds): array
	{
		$users = [];
		$missing = [];
		$now = ($this->clock)();
		foreach ($userIds as $userId)
		{
			$users[$userId] = $this->getCache()->readUser($userId, $now);
			if ($users[$userId] === null && !$this->isPaused(AiLimitsCache::userKey($userId)))
			{
				$missing[] = $userId;
			}
		}

		if ($missing === [])
		{
			return $users;
		}

		$memberId = $this->resolveMemberId($this->userContext($missing));
		if ($memberId === null)
		{
			return $users;
		}

		foreach (array_chunk($missing, AiLimitsClient::MAX_USER_IDS) as $batch)
		{
			$users = array_replace($users, $this->fetchUsers($memberId, $batch));
		}

		return $users;
	}

	private function loadPortal(array $context): ?array
	{
		$cached = $this->getCache()->readPortal(($this->clock)());
		if ($cached !== null)
		{
			return $cached;
		}

		if ($this->isPaused(AiLimitsCache::portalKey()))
		{
			return null;
		}

		$memberId = $this->resolveMemberId($context);
		if ($memberId === null)
		{
			return null;
		}

		$subscription = $this->resolveSubscriptionState($context);
		if ($subscription === null)
		{
			return null;
		}

		return $this->fetchPortal($memberId, $subscription, $context);
	}

	private function fetchPortal(string $memberId, AiSubscriptionState $subscription, array $context): ?array
	{
		$keys = [AiLimitsCache::portalKey()];

		try
		{
			$result = $this->getClient()->fetchPortal($memberId, $subscription);
			if (!$result->isSuccess())
			{
				$this->handleFailure($result, $keys, $context);

				return null;
			}

			$data = $result->getData();
			$this->getCache()->writePortal($data);

			return $data;
		}
		catch (\Throwable $exception)
		{
			$this->handleUnexpected($exception, $keys, $context);

			return null;
		}
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, array> the users the platform answered for
	 */
	private function fetchUsers(string $memberId, array $userIds): array
	{
		try
		{
			$result = $this->getClient()->fetchUsers($memberId, $userIds);
			if (!$result->isSuccess())
			{
				$this->handleFailure($result, $this->userKeys($userIds), $this->userContext($userIds));

				return [];
			}

			$data = $result->getData();
			$users = $this->indexUsers($data['users'] ?? null, $userIds);
			if (is_int($data['version'] ?? null))
			{
				foreach ($users as $userId => $user)
				{
					$this->getCache()->writeUser($userId, $user, $data['version']);
				}
			}

			$absent = array_values(array_diff($userIds, array_keys($users)));
			if ($absent !== [])
			{
				$this->pauseAndLog(
					self::ERROR_PROTOCOL,
					$this->userKeys($absent),
					$this->userContext($absent),
					self::FAILURE_PAUSE_SECONDS,
				);
			}

			return $users;
		}
		catch (\Throwable $exception)
		{
			$this->handleUnexpected($exception, $this->userKeys($userIds), $this->userContext($userIds));

			return [];
		}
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

	/**
	 * @param int[] $userIds
	 */
	private function userContext(array $userIds): array
	{
		return ['scope' => self::SCOPE_USER]
			+ (count($userIds) === 1 ? ['userId' => $userIds[0]] : ['userIds' => $userIds]);
	}

	private function isPaused(string $key): bool
	{
		return $this->getCache()->isPaused($key);
	}

	private function resolveMemberId(array $context): ?string
	{
		$memberId = ($this->memberId ??= new PortalMemberId())->get();
		if ($memberId === null)
		{
			$this->logFailure(self::ERROR_MEMBER_ID_UNAVAILABLE, $context);
		}

		return $memberId;
	}

	private function resolveSubscriptionState(array $context): ?AiSubscriptionState
	{
		try
		{
			return $this->getSubscriptionProvider()->getState();
		}
		catch (\Throwable)
		{
			$this->logFailure(self::ERROR_SUBSCRIPTION_STATE_UNAVAILABLE, $context);

			return null;
		}
	}

	/**
	 * @param string[] $keys
	 */
	private function handleFailure(Result $result, array $keys, array $context): void
	{
		$error = $result->getErrors()[0] ?? null;
		$code = $error instanceof Error ? (string)$error->getCode() : '';

		if (in_array($code, self::LOCAL_CODES, true))
		{
			$this->logFailure($code, $context);

			return;
		}

		if ($code === self::ERROR_RATE_LIMITED)
		{
			$seconds = $this->retryAfterSeconds($error->getCustomData());
			$this->pauseAndLog($code, $keys, $context + ['retryAfterSeconds' => $seconds], $seconds);

			return;
		}

		$seconds = in_array($code, self::REFUSAL_CODES, true)
			? self::REFUSAL_PAUSE_SECONDS
			: self::FAILURE_PAUSE_SECONDS;
		$this->pauseAndLog($code, $keys, $context, $seconds);
	}

	/**
	 * The warning is written once per pause: while it lasts, the keys are not requested.
	 *
	 * @param string[] $keys
	 */
	private function pauseAndLog(string $code, array $keys, array $context, int $seconds): void
	{
		foreach ($keys as $key)
		{
			$this->getCache()->pause($key, $seconds);
		}

		$this->logFailure($code, $context);
	}

	/**
	 * @param string[] $keys keys to pause; empty when the failure is not on the way to the platform
	 */
	private function handleUnexpected(\Throwable $exception, array $keys, array $context): void
	{
		try
		{
			foreach ($keys as $key)
			{
				$this->getCache()->pause($key, self::FAILURE_PAUSE_SECONDS);
			}
		}
		catch (\Throwable)
		{
			// A broken cache cannot hold a pause; the warning below still reports the failure.
		}

		$this->logFailure(self::ERROR_UNEXPECTED, $context + ['exception' => $exception::class]);
	}

	private function retryAfterSeconds(mixed $customData): int
	{
		$value = is_array($customData) ? ($customData['retryAfterSeconds'] ?? null) : null;
		$seconds = is_int($value) || is_string($value)
			? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
			: false;

		if ($seconds === false)
		{
			return self::DEFAULT_RETRY_AFTER_SECONDS;
		}

		return min($seconds, AiLimitsCache::MAX_PAUSE_SECONDS);
	}

	private function logFailure(string $code, array $context): void
	{
		$this->getLogger()->warning(self::FAILURE_MESSAGE, ['code' => $code] + $context);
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

	private function getLogger(): LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory())->createById(self::LOGGER_ID);
	}
}
