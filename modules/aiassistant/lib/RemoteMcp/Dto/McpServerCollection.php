<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

use Bitrix\AiAssistant\RemoteMcp\Enum\McpAuthType;
use Bitrix\AiAssistant\RemoteMcp\Enum\McpSourceType;

/**
 * Collection for holding McpServerDto objects
 */
final class McpServerCollection extends BaseCollection
{
	/**
	 * @var McpServerDto[]
	 */
	protected array $items = [];

	public function __construct(McpServerDto ...$servers)
	{
		$this->items = $servers;
	}

	/**
	 * Create collection from array of server data
	 */
	public static function createFromArray(array $serversData): self
	{
		$servers = array_map(
			fn(array $serverData) => McpServerDto::createFromArray($serverData),
			$serversData
		);

		return new self(...$servers);
	}

	/**
	 * Create collection from array of McpServerDto objects
	 */
	public static function createFromDtos(array $servers): self
	{
		return new self(...$servers);
	}

	/**
	 * Get server by ID
	 */
	public function getById(int $id): ?McpServerDto
	{
		foreach ($this->items as $server)
		{
			if ($server->id === $id)
			{
				return $server;
			}
		}

		return null;
	}

	/**
	 * Get server by name
	 */
	public function getByName(string $name): ?McpServerDto
	{
		foreach ($this->items as $server)
		{
			if ($server->name === $name)
			{
				return $server;
			}
		}

		return null;
	}

	/**
	 * Get server by URL
	 */
	public function getByUrl(string $url): ?McpServerDto
	{
		foreach ($this->items as $server)
		{
			if ($server->serverUrl === $url)
			{
				return $server;
			}
		}

		return null;
	}

	/**
	 * Filter servers by authentication type
	 */
	public function filterByAuthType(McpAuthType $authType): self
	{
		$filteredServers = array_filter(
			$this->items,
			fn(McpServerDto $server) => $server->authType === $authType
		);

		return new self(...$filteredServers);
	}

	/**
	 * Filter servers by source type
	 */
	public function filterBySourceType(McpSourceType $sourceType): self
	{
		$filteredServers = array_filter(
			$this->items,
			fn(McpServerDto $server) => $server->sourceType === $sourceType
		);

		return new self(...$filteredServers);
	}

	/**
	 * Filter active servers
	 */
	public function filterActive(): self
	{
		$filteredServers = array_filter(
			$this->items,
			fn(McpServerDto $server) => $server->isActive === true
		);

		return new self(...$filteredServers);
	}

	/**
	 * Filter inactive servers
	 */
	public function filterInactive(): self
	{
		$filteredServers = array_filter(
			$this->items,
			fn(McpServerDto $server) => $server->isActive === false
		);

		return new self(...$filteredServers);
	}

	/**
	 * Get all servers as array
	 */
	public function toArray(): array
	{
		return array_map(
			fn(McpServerDto $server) => $server->toArray(),
			$this->items
		);
	}

	/**
	 * Get server IDs
	 */
	public function getIds(): array
	{
		return array_map(fn(McpServerDto $server) => $server->id, $this->items);
	}

	/**
	 * Get server names
	 */
	public function getNames(): array
	{
		return array_map(fn(McpServerDto $server) => $server->name, $this->items);
	}

	/**
	 * Get server URLs
	 */
	public function getUrls(): array
	{
		return array_map(fn(McpServerDto $server) => $server->serverUrl, $this->items);
	}

	/**
	 * Get unique authentication types
	 */
	public function getAuthTypes(): array
	{
		$authTypes = [];
		foreach ($this->items as $server)
		{
			$authTypes[$server->authType->value] = $server->authType;
		}

		return array_values($authTypes);
	}

	/**
	 * Get unique source types
	 */
	public function getSourceTypes(): array
	{
		$sourceTypes = [];
		foreach ($this->items as $server)
		{
			$sourceTypes[$server->sourceType->value] = $server->sourceType;
		}

		return array_values($sourceTypes);
	}

	/**
	 * Get count of active servers
	 */
	public function getActiveCount(): int
	{
		return count($this->filterActive());
	}

	/**
	 * Get count of inactive servers
	 */
	public function getInactiveCount(): int
	{
		return count($this->filterInactive());
	}

	/**
	 * Check if server exists by ID
	 */
	public function hasServer(int $id): bool
	{
		return $this->getById($id) !== null;
	}

	/**
	 * Check if server exists by name
	 */
	public function hasServerByName(string $name): bool
	{
		return $this->getByName($name) !== null;
	}

	/**
	 * Check if server exists by URL
	 */
	public function hasServerByUrl(string $url): bool
	{
		return $this->getByUrl($url) !== null;
	}

	/**
	 * Create new instance with servers
	 */
	protected function createNew(mixed ...$servers): static
	{
		return new self(...$servers);
	}
}
