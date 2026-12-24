<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;

/**
 * Collection for holding McpUserAuthDto objects
 */
final class McpUserAuthCollection extends BaseCollection
{
	/**
	 * @var McpUserAuthDto[]
	 */
	protected array $items = [];

	public function __construct(McpUserAuthDto ...$auths)
	{
		$this->items = $auths;
	}

	/**
	 * Create collection from array of auth data
	 */
	public static function createFromArray(array $authsData): self
	{
		$auths = array_map(
			fn(array $authData) => McpUserAuthDto::createFromArray($authData),
			$authsData
		);

		return new self(...$auths);
	}

	/**
	 * Create collection from array of McpUserAuthDto objects
	 */
	public static function createFromDtos(array $auths): self
	{
		return new self(...$auths);
	}

	/**
	 * Get auth by ID
	 */
	public function getById(int $id): ?McpUserAuthDto
	{
		foreach ($this->items as $auth)
		{
			if ($auth->id === $id)
			{
				return $auth;
			}
		}

		return null;
	}

	/**
	 * Get auth by user and server ID
	 */
	public function getByUserAndServer(int $userId, int $mcpServerId): ?McpUserAuthDto
	{
		foreach ($this->items as $auth)
		{
			if ($auth->userId === $userId && $auth->mcpServerId === $mcpServerId)
			{
				return $auth;
			}
		}

		return null;
	}

	/**
	 * Filter auths by user ID
	 */
	public function filterByUser(int $userId): self
	{
		$filteredAuths = array_filter(
			$this->items,
			fn(McpUserAuthDto $auth) => $auth->userId === $userId
		);

		return new self(...$filteredAuths);
	}

	/**
	 * Filter auths by MCP server ID
	 */
	public function filterByServer(int $mcpServerId): self
	{
		$filteredAuths = array_filter(
			$this->items,
			fn(McpUserAuthDto $auth) => $auth->mcpServerId === $mcpServerId
		);

		return new self(...$filteredAuths);
	}

	/**
	 * Filter auths by authentication type
	 */
	public function filterByAuthType(McpAuthType $authType): self
	{
		$filteredAuths = array_filter(
			$this->items,
			fn(McpUserAuthDto $auth) => $auth->authType === $authType
		);

		return new self(...$filteredAuths);
	}

	/**
	 * Filter active auths
	 */
	public function filterActive(): self
	{
		$filteredAuths = array_filter(
			$this->items,
			fn(McpUserAuthDto $auth) => $auth->isActive === true
		);

		return new self(...$filteredAuths);
	}

	/**
	 * Filter inactive auths
	 */
	public function filterInactive(): self
	{
		$filteredAuths = array_filter(
			$this->items,
			fn(McpUserAuthDto $auth) => $auth->isActive === false
		);

		return new self(...$filteredAuths);
	}

	/**
	 * Filter valid auths (active and not expired)
	 */
	public function filterValid(): self
	{
		$filteredAuths = array_filter(
			$this->items,
			fn(McpUserAuthDto $auth) => $auth->isValid()
		);

		return new self(...$filteredAuths);
	}

	/**
	 * Filter expired auths
	 */
	public function filterExpired(): self
	{
		$filteredAuths = array_filter(
			$this->items,
			fn(McpUserAuthDto $auth) => $auth->isExpired()
		);

		return new self(...$filteredAuths);
	}

	/**
	 * Filter auths expiring soon
	 */
	public function filterExpiringSoon(int $daysAhead = 7): self
	{
		$expiresAt = new \DateTime();
		$expiresAt->modify("+{$daysAhead} days");

		$filteredAuths = array_filter(
			$this->items,
			function (McpUserAuthDto $auth) use ($expiresAt)
			{
				if (!$auth->expiresAt || !$auth->isActive)
				{
					return false;
				}
				
				return $auth->expiresAt->getTimestamp() <= $expiresAt->getTimestamp();
			}
		);

		return new self(...$filteredAuths);
	}

	/**
	 * Get all auths as array
	 */
	public function toArray(): array
	{
		return array_map(
			fn(McpUserAuthDto $auth) => $auth->toArray(),
			$this->items
		);
	}

	/**
	 * Get auth IDs
	 */
	public function getIds(): array
	{
		return array_map(fn(McpUserAuthDto $auth) => $auth->id, $this->items);
	}

	/**
	 * Get user IDs
	 */
	public function getUserIds(): array
	{
		$userIds = array_map(fn(McpUserAuthDto $auth) => $auth->userId, $this->items);
		return array_unique($userIds);
	}

	/**
	 * Get MCP server IDs
	 */
	public function getServerIds(): array
	{
		$serverIds = array_map(fn(McpUserAuthDto $auth) => $auth->mcpServerId, $this->items);
		return array_unique($serverIds);
	}

	/**
	 * Get unique authentication types
	 */
	public function getAuthTypes(): array
	{
		$authTypes = [];
		foreach ($this->items as $auth)
		{
			$authTypes[$auth->authType->value] = $auth->authType;
		}

		return array_values($authTypes);
	}

	/**
	 * Get count of active auths
	 */
	public function getActiveCount(): int
	{
		return count($this->filterActive());
	}

	/**
	 * Get count of inactive auths
	 */
	public function getInactiveCount(): int
	{
		return count($this->filterInactive());
	}

	/**
	 * Get count of valid auths
	 */
	public function getValidCount(): int
	{
		return count($this->filterValid());
	}

	/**
	 * Get count of expired auths
	 */
	public function getExpiredCount(): int
	{
		return count($this->filterExpired());
	}

	/**
	 * Check if auth exists by ID
	 */
	public function hasAuth(int $id): bool
	{
		return $this->getById($id) !== null;
	}

	/**
	 * Check if user has auth for server
	 */
	public function hasUserServerAuth(int $userId, int $mcpServerId): bool
	{
		return $this->getByUserAndServer($userId, $mcpServerId) !== null;
	}

	/**
	 * Check if user has valid auth for server
	 */
	public function hasValidUserServerAuth(int $userId, int $mcpServerId): bool
	{
		$auth = $this->getByUserAndServer($userId, $mcpServerId);
		return $auth !== null && $auth->isValid();
	}

	/**
	 * Get auths grouped by user ID
	 */
	public function groupByUser(): array
	{
		$grouped = [];
		foreach ($this->items as $auth)
		{
			$grouped[$auth->userId][] = $auth;
		}
		return $grouped;
	}

	/**
	 * Get auths grouped by MCP server ID
	 */
	public function groupByServer(): array
	{
		$grouped = [];
		foreach ($this->items as $auth)
		{
			$grouped[$auth->mcpServerId][] = $auth;
		}
		return $grouped;
	}

	/**
	 * Create new instance with auths
	 */
	protected function createNew(mixed ...$auths): static
	{
		return new self(...$auths);
	}
}
