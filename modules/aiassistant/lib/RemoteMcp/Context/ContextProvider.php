<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Context;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerWithAuthDto;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\RemoteMcp\Service\AuthorizationService;

/**
 * MCP Context Provider for integrating MCP data into AI agent context
 * Provides MCP server information and user authorization data
 */
class ContextProvider
{
	/** @var array<string, McpServerWithAuthDto|null> */
	private array $selectedAuthInfoCache = [];

	/** @var array<string, McpServerWithAuthDto|null> */
	private array $serverWithAuthCache = [];

	/** @var array<string, McpServerWithAuthDto|null> */
	private array $checkAuthInfoCache = [];

	public function __construct(
		private readonly AuthorizationService $authService,
		private readonly TracedLogger $logger,
	)
	{
	}

	/**
	 * Get MCP data for user by selected server ID
	 */
	public function getSelectedAuthInfo(int $userId, ?int $mcpAuthId): ?McpServerWithAuthDto
	{
		$cacheKey = $this->buildCacheKey($userId, $mcpAuthId);
		if (array_key_exists($cacheKey, $this->selectedAuthInfoCache))
		{
			return $this->selectedAuthInfoCache[$cacheKey];
		}

		return $this->selectedAuthInfoCache[$cacheKey] = $this->loadSelectedAuthInfo($userId, $mcpAuthId);
	}

	/**
	 * Loads the requested pairs in bulk, refreshes the eligible prefix as one bounded async batch,
	 * then finalizes it in input order. A statically rejected item is not followed by more refreshes;
	 * requests already submitted in the same batch are allowed to finish.
	 *
	 * @param list<int> $mcpAuthIds
	 * @param callable(?McpServerWithAuthDto): bool|null $continue
	 * @return list<McpServerWithAuthDto|null>
	 */
	public function getSelectedAuthInfoList(
		int $userId,
		array $mcpAuthIds,
		?callable $continue = null,
	): array
	{
		if ($mcpAuthIds === [])
		{
			return [];
		}

		$missingAuthIds = [];
		$missingAuthIdMap = [];
		foreach ($mcpAuthIds as $mcpAuthId)
		{
			$cacheKey = $this->buildCacheKey($userId, $mcpAuthId);
			if (
				!array_key_exists($cacheKey, $this->selectedAuthInfoCache)
				&& !array_key_exists($cacheKey, $this->serverWithAuthCache)
				&& !isset($missingAuthIdMap[$mcpAuthId])
			)
			{
				$missingAuthIds[] = $mcpAuthId;
				$missingAuthIdMap[$mcpAuthId] = true;
			}
		}

		if ($missingAuthIds !== [])
		{
			$loaded = $this->isRemoteMcpLocked()
				? array_fill(0, count($missingAuthIds), null)
				: $this->authService->getServersWithAuthByAuthIds($missingAuthIds, $userId)
			;

			foreach ($missingAuthIds as $index => $mcpAuthId)
			{
				$cacheKey = $this->buildCacheKey($userId, $mcpAuthId);
				$this->serverWithAuthCache[$cacheKey] = $loaded[$index] ?? null;
			}
		}

		$precheckedContinueResults = $this->refreshSelectedAuthInfoList($userId, $mcpAuthIds, $continue);

		$result = [];
		foreach ($mcpAuthIds as $position => $mcpAuthId)
		{
			$selectedAuthInfo = $this->getSelectedAuthInfo($userId, $mcpAuthId);
			$result[] = $selectedAuthInfo;
			if (
				$continue !== null
				&& !($precheckedContinueResults[$position] ?? $continue($selectedAuthInfo))
			)
			{
				break;
			}
		}

		return $result;
	}

	/**
	 * @param list<int> $mcpAuthIds
	 * @param callable(?McpServerWithAuthDto): bool|null $continue
	 * @return array<int, bool> Predicate results already evaluated before the refresh batch.
	 */
	private function refreshSelectedAuthInfoList(
		int $userId,
		array $mcpAuthIds,
		?callable $continue,
	): array
	{
		$refreshAuthIds = [];
		$serversToRefresh = [];
		$seenAuthIds = [];
		$precheckedContinueResults = [];
		foreach ($mcpAuthIds as $position => $mcpAuthId)
		{
			$cacheKey = $this->buildCacheKey($userId, $mcpAuthId);
			if (isset($seenAuthIds[$mcpAuthId]))
			{
				continue;
			}

			$seenAuthIds[$mcpAuthId] = true;
			if (array_key_exists($cacheKey, $this->selectedAuthInfoCache))
			{
				if ($continue !== null)
				{
					$precheckedContinueResults[$position] = $continue($this->selectedAuthInfoCache[$cacheKey]);
					if (!$precheckedContinueResults[$position])
					{
						break;
					}
				}

				continue;
			}

			$serverWithAuth = $this->serverWithAuthCache[$cacheKey] ?? null;
			if ($serverWithAuth === null || !$this->isStaticallyAvailable($serverWithAuth))
			{
				if ($this->precheckUnavailableSelection(
					$cacheKey,
					$position,
					$continue,
					$precheckedContinueResults,
				))
				{
					break;
				}

				continue;
			}

			if ($this->authService->isTokenRefreshRequired($serverWithAuth->authorization))
			{
				if (!$this->authService->canRefreshToken($serverWithAuth->authorization))
				{
					if ($this->precheckUnavailableSelection(
						$cacheKey,
						$position,
						$continue,
						$precheckedContinueResults,
					))
					{
						break;
					}

					continue;
				}

				$refreshAuthIds[] = $mcpAuthId;
				$serversToRefresh[] = $serverWithAuth;

				continue;
			}

			$this->selectedAuthInfoCache[$cacheKey] = $serverWithAuth;
			if ($continue !== null)
			{
				$precheckedContinueResults[$position] = $continue($serverWithAuth);
				if (!$precheckedContinueResults[$position])
				{
					break;
				}
			}
		}

		if ($serversToRefresh === [])
		{
			return $precheckedContinueResults;
		}

		$refreshResults = $this->authService->refreshTokens($serversToRefresh);
		$refreshedAuthIds = [];
		foreach ($refreshAuthIds as $index => $mcpAuthId)
		{
			$cacheKey = $this->buildCacheKey($userId, $mcpAuthId);
			$refreshResult = $refreshResults[$index] ?? null;
			if ($refreshResult === null || !$refreshResult->isSuccess())
			{
				$this->logger->debug(
					'Failed to refresh access token for user {userId} on server {mcpAuthId}: {errors}',
					[
						'userId' => $userId,
						'mcpAuthId' => $mcpAuthId,
						'errors' => $refreshResult?->getErrorMessages() ?? ['OAuth refresh result is missing'],
					],
				);
				$this->selectedAuthInfoCache[$cacheKey] = null;
				unset($this->serverWithAuthCache[$cacheKey]);

				continue;
			}

			$this->logger->debug('Access token refreshed for user {userId} on auth {mcpAuthId}', [
				'userId' => $userId,
				'mcpAuthId' => $mcpAuthId,
			]);
			$refreshedAuthIds[] = $mcpAuthId;
		}

		if ($refreshedAuthIds === [])
		{
			return $precheckedContinueResults;
		}

		$refreshedServers = $this->authService->getServersWithAuthByAuthIds($refreshedAuthIds, $userId);
		foreach ($refreshedAuthIds as $index => $mcpAuthId)
		{
			$cacheKey = $this->buildCacheKey($userId, $mcpAuthId);
			$serverWithAuth = $refreshedServers[$index] ?? null;
			$this->serverWithAuthCache[$cacheKey] = $serverWithAuth;
			$this->selectedAuthInfoCache[$cacheKey] = $serverWithAuth;
		}

		return $precheckedContinueResults;
	}

	private function isStaticallyAvailable(McpServerWithAuthDto $serverWithAuth): bool
	{
		$authorization = $serverWithAuth->authorization;

		return $serverWithAuth->server->isActive === true
			&& $serverWithAuth->isAuthorized
			&& $authorization !== null
			&& $authorization->id !== null
			&& $authorization->id > 0
			&& $authorization->isActive
		;
	}

	/**
	 * @param callable(?McpServerWithAuthDto): bool|null $continue
	 * @param array<int, bool> $precheckedContinueResults
	 */
	private function precheckUnavailableSelection(
		string $cacheKey,
		int $position,
		?callable $continue,
		array &$precheckedContinueResults,
	): bool
	{
		$this->selectedAuthInfoCache[$cacheKey] = null;
		if ($continue === null)
		{
			return false;
		}

		$precheckedContinueResults[$position] = $continue(null);

		return !$precheckedContinueResults[$position];
	}

	/**
	 * Answers the same question as getSelectedAuthInfo() for callers that run while the user waits
	 * for their message to be created. Two things such a caller must not pay for: the token refresh
	 * request to an external endpoint, and the full resolution of the pair. The refresh and the full
	 * resolution both happen later, when the context is assembled, which is past the response.
	 */
	public function getSelectedAuthInfoWithoutRefresh(int $userId, ?int $mcpAuthId): ?McpServerWithAuthDto
	{
		$cacheKey = $this->buildCacheKey($userId, $mcpAuthId);
		if (array_key_exists($cacheKey, $this->selectedAuthInfoCache))
		{
			return $this->selectedAuthInfoCache[$cacheKey];
		}

		if (array_key_exists($cacheKey, $this->checkAuthInfoCache))
		{
			return $this->checkAuthInfoCache[$cacheKey];
		}

		return $this->checkAuthInfoCache[$cacheKey] = $this->findServerWithAuthForCheck($userId, $mcpAuthId);
	}

	protected function findServerWithAuthForCheck(int $userId, ?int $mcpAuthId): ?McpServerWithAuthDto
	{
		if ($this->isRemoteMcpLocked() || !$mcpAuthId)
		{
			return null;
		}

		return $this->authService->getServerWithAuthByAuthIdForCheck(
			mcpAuthId: $mcpAuthId,
			userId: $userId,
		);
	}

	/**
	 * The lookup itself joins the server, the authorization and the user departments, and a single
	 * request resolves the same pair more than once: the message is created with the selection and
	 * the context is assembled for it afterwards. The result is kept for the request, and the
	 * refresh below replaces it, so a refreshed token is never served from a stale entry.
	 */
	protected function findServerWithAuth(int $userId, ?int $mcpAuthId): ?McpServerWithAuthDto
	{
		if ($this->isRemoteMcpLocked())
		{
			return null;
		}

		if (!$mcpAuthId)
		{
			return null;
		}

		$cacheKey = $this->buildCacheKey($userId, $mcpAuthId);
		if (array_key_exists($cacheKey, $this->serverWithAuthCache))
		{
			return $this->serverWithAuthCache[$cacheKey];
		}

		return $this->serverWithAuthCache[$cacheKey] = $this->authService->getServerWithAuthByAuthId(
			mcpAuthId: $mcpAuthId,
			userId: $userId,
		);
	}

	protected function loadSelectedAuthInfo(int $userId, ?int $mcpAuthId): ?McpServerWithAuthDto
	{
		$serverWithAuth = $this->findServerWithAuth($userId, $mcpAuthId);
		if ($mcpAuthId === null)
		{
			return $serverWithAuth;
		}

		return $this->refreshSelectedAuthInfo($userId, $mcpAuthId, $serverWithAuth);
	}

	private function refreshSelectedAuthInfo(
		int $userId,
		int $mcpAuthId,
		?McpServerWithAuthDto $serverWithAuth,
	): ?McpServerWithAuthDto
	{
		if (!$serverWithAuth)
		{
			return null;
		}

		if (!$this->authService->isTokenRefreshRequired($serverWithAuth->authorization))
		{
			return $serverWithAuth;
		}

		$result = $this->authService->refreshToken($serverWithAuth);

		if ($result->isSuccess())
		{
			$this->logger->debug('Access token refreshed for user {userId} on auth {mcpAuthId}', [
				'userId' => $userId,
				'mcpAuthId' => $mcpAuthId,
			]);

			$cacheKey = $this->buildCacheKey($userId, $mcpAuthId);

			return $this->serverWithAuthCache[$cacheKey] = $this->authService->getServerWithAuthByAuthId(
				mcpAuthId: $mcpAuthId,
				userId: $userId,
			);
		}

		$this->logger->debug('Failed to refresh access token for user {userId} on server {mcpAuthId}: {errors}', [
			'userId' => $userId,
			'mcpAuthId' => $mcpAuthId,
			'errors' => $result->getErrorMessages(),
		]);

		// A failed refresh may have deactivated the authorization, so the stored row is re-read next time.
		unset($this->serverWithAuthCache[$this->buildCacheKey($userId, $mcpAuthId)]);

		return null;
	}

	protected function isRemoteMcpLocked(): bool
	{
		return RemoteMcpFeature::getInstance()->isLocked();
	}

	private function buildCacheKey(int $userId, ?int $mcpAuthId): string
	{
		return $userId . ':' . ($mcpAuthId === null ? 'null' : (string)$mcpAuthId);
	}
}
