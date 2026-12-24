<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\AiAssistant\Core\Helper\GuestUserHelper;
use Bitrix\AiAssistant\RemoteMcp\Context\ContextProvider;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpServerWithAuthDto;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpUserAuthDto;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;

class MessageMcpSelectionValidator
{
	private const REASON_FEATURE_DISABLED = 'feature_disabled';
	private const REASON_TARIFF = 'tariff';
	private const REASON_AUTHORIZATION_REVOKED = 'authorization_revoked';

	public function __construct(
		private readonly ContextProvider $contextProvider,
		private readonly AuthorizationService $authService,
	)
	{
	}

	public function getUnavailableReason(int $userId, int $mcpAuthId): ?string
	{
		return $this->getFirstUnavailable($userId, [$mcpAuthId])['reason'] ?? null;
	}

	/**
	 * @param list<int> $mcpAuthIds
	 * @return array{mcpAuthId: int, reason: string}|null
	 */
	public function getFirstUnavailable(int $userId, array $mcpAuthIds): ?array
	{
		if ($mcpAuthIds === [])
		{
			return null;
		}

		if ($this->isRemoteMcpLocked())
		{
			return [
				'mcpAuthId' => $mcpAuthIds[0],
				'reason' => $this->mapFeatureLockReason($this->getRemoteMcpLockReason()),
			];
		}

		if (!$this->isMcpAllowed($userId))
		{
			return [
				'mcpAuthId' => $mcpAuthIds[0],
				'reason' => self::REASON_AUTHORIZATION_REVOKED,
			];
		}

		$selectedAuthInfos = $this->contextProvider->getSelectedAuthInfoList(
			$userId,
			$mcpAuthIds,
			fn(?McpServerWithAuthDto $selectedAuthInfo): bool => $this->isAuthorizationAvailable($selectedAuthInfo),
		);
		foreach ($mcpAuthIds as $index => $mcpAuthId)
		{
			$selectedAuthInfo = $selectedAuthInfos[$index] ?? null;
			if (!$this->isAuthorizationAvailable($selectedAuthInfo))
			{
				return [
					'mcpAuthId' => $mcpAuthId,
					'reason' => self::REASON_AUTHORIZATION_REVOKED,
				];
			}
		}

		return null;
	}

	public function isRemoteMcpLocked(): bool
	{
		return RemoteMcpFeature::getInstance()->isLocked();
	}

	protected function getRemoteMcpLockReason(): string
	{
		return RemoteMcpFeature::getInstance()->getLockReason();
	}

	/**
	 * Availability check for callers that run while the user waits: it must not block on the token
	 * refresh request, so the expiry of a refreshable token is left to the context assembly, which
	 * refreshes it anyway. A refresh that keeps failing deactivates the authorization, and an
	 * inactive one is rejected here.
	 */
	public function getUnavailableReasonWithoutTokenRefresh(int $userId, int $mcpAuthId): ?string
	{
		if ($this->isRemoteMcpLocked())
		{
			return $this->mapFeatureLockReason($this->getRemoteMcpLockReason());
		}

		if (!$this->isMcpAllowed($userId))
		{
			return self::REASON_AUTHORIZATION_REVOKED;
		}

		$selectedAuthInfo = $this->getSelectedAuthInfoWithoutRefresh($userId, $mcpAuthId);
		if (!$this->isAuthorizationConnected($selectedAuthInfo))
		{
			return self::REASON_AUTHORIZATION_REVOKED;
		}

		if ($this->isExpiredBeyondRefresh($selectedAuthInfo->authorization))
		{
			return self::REASON_AUTHORIZATION_REVOKED;
		}

		return null;
	}

	protected function getSelectedAuthInfoWithoutRefresh(int $userId, int $mcpAuthId): ?McpServerWithAuthDto
	{
		return $this->contextProvider->getSelectedAuthInfoWithoutRefresh($userId, $mcpAuthId);
	}

	protected function isMcpAllowed(int $userId): bool
	{
		return GuestUserHelper::isMcpAllowed($userId);
	}

	private function isAuthorizationAvailable(?McpServerWithAuthDto $selectedAuthInfo): bool
	{
		return $this->isAuthorizationConnected($selectedAuthInfo)
			&& $selectedAuthInfo->authorization->isValid()
		;
	}

	private function isAuthorizationConnected(?McpServerWithAuthDto $selectedAuthInfo): bool
	{
		$authorization = $selectedAuthInfo?->authorization;

		return $selectedAuthInfo !== null
			&& $selectedAuthInfo->server->isActive === true
			&& $selectedAuthInfo->isAuthorized
			&& $authorization !== null
			&& $authorization->id !== null
			&& $authorization->id > 0
			&& $authorization->isActive
		;
	}

	/**
	 * An expired authorization is left to the refreshing check only while a refresh could actually
	 * happen: a wrong type or incomplete stored data means it stays expired forever, and passing it
	 * on would make the full validator reject the whole request instead of running without MCP.
	 *
	 * The window matched here is the one the full path acts on, not the one the clock shows: that
	 * path starts refreshing a few minutes before the deadline, so an authorization that cannot be
	 * refreshed is already doomed there while it is still formally valid here.
	 */
	private function isExpiredBeyondRefresh(?McpUserAuthDto $authorization): bool
	{
		return $authorization !== null
			&& !$this->canRefreshToken($authorization)
			&& (
				$authorization->isExpired()
				|| $this->authService->isTokenRefreshRequired($authorization)
			)
		;
	}

	protected function canRefreshToken(McpUserAuthDto $authorization): bool
	{
		return $this->authService->canRefreshToken($authorization);
	}

	private function mapFeatureLockReason(string $reason): string
	{
		return match ($reason)
		{
			'tariff', 'tariff-vibe', 'no-subscription' => self::REASON_TARIFF,
			default => self::REASON_FEATURE_DISABLED,
		};
	}
}
