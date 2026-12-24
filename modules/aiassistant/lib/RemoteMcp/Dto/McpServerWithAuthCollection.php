<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

use Bitrix\AiAssistant\DataProviders\UserProvider;

/**
 * Collection of MCP servers with authorization information
 */
final class McpServerWithAuthCollection extends BaseCollection
{
	/**
	 * Constructor
	 */
	public function __construct(array $items = [])
	{
		$this->items = $items;
	}

	/**
	 * Create new instance with items
	 */
	protected function createNew(mixed ...$items): static
	{
		return new self($items);
	}
	/**
	 * Create collection from array of McpServerWithAuthDto data
	 */
	public static function createFromArray(array $data): self
	{
		$items = array_map(
			fn(array $item) => McpServerWithAuthDto::createFromArray($item),
			$data
		);

		return new self($items);
	}

	/**
	 * Create collection from array of McpServerDto and authorization data
	 */
	public static function createFromServersAndAuths(
		McpServerCollection $servers,
		McpUserAuthCollection $userAuths
	): self
	{
		$items = [];
		$authorizedServerIds = [];
		foreach ($userAuths as $auth)
		{
			if ($auth->isActive)
			{
				$authorizedServerIds[$auth->mcpServerId] = $auth;
			}
		}

		foreach ($servers as $server)
		{
			$isAuthorized = isset($authorizedServerIds[$server->id]);
			$auth = $authorizedServerIds[$server->id] ?? null;

			$items[] = new McpServerWithAuthDto(
				server: $server,
				isAuthorized: $isAuthorized,
				authorization: $auth,
			);
		}

		return new self($items);
	}

	/**
	 * Convert collection to array
	 */
	public function toArray(): array
	{
		return array_map(
			fn(McpServerWithAuthDto $server) => $server->toArray(),
			$this->items
		);
	}

	/**
	 * Get servers that are authorized
	 */
	public function getAuthorizedServers(): self
	{
		$authorized = array_filter(
			$this->items,
			fn(McpServerWithAuthDto $server) => $server->isAuthorized
		);

		return new self($authorized);
	}

	/**
	 * Get servers that are not authorized
	 */
	public function getUnauthorizedServers(): self
	{
		$unauthorized = array_filter(
			$this->items,
			fn(McpServerWithAuthDto $server) => !$server->isAuthorized
		);

		return new self($unauthorized);
	}

	/**
	 * Get servers by auth type
	 */
	public function getServersByAuthType(string $authType): self
	{
		$filtered = array_filter(
			$this->items,
			fn(McpServerWithAuthDto $server) => $server->server->authType->value === $authType
		);

		return new self($filtered);
	}

	public function enrichWithConnectedBy(UserProvider $userProvider): self
	{
		$items = [];
		$userIds = [];
		foreach ($this->items as $server)
		{
			if ($server->authorization?->userId)
			{
				$userIds[] = $server->authorization->userId;
			}
		}

		$formatedUserNames = $userIds === []
			? []
			: $userProvider->getUserFormatedNames(array_values(array_unique($userIds)));

		foreach ($this->items as $server)
		{
			$auth = $server->authorization;
			if ($auth && isset($formatedUserNames[$auth->userId]))
			{
				$items[] = $server->copyWith([
					'authorization' => $auth->copyWith([
						'connectedBy' => $formatedUserNames[$auth->userId]['name'],
						'avatarId' => $formatedUserNames[$auth->userId]['avatar'],
					]),
				]);
			}
			else
			{
				$items[] = $server;
			}
		}

		return new self($items);
	}
}
