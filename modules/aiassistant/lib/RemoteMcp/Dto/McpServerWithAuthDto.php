<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

use JsonSerializable;

/**
 * DTO for transferring MCP server data with authorization information
 * Used in getAvailableServersAction to provide type-safe server data with auth status
 * Composes McpServerDto and McpUserAuthDto for better encapsulation
 */
final class McpServerWithAuthDto implements JsonSerializable
{
	public function __construct(
		public readonly McpServerDto $server,
		public readonly bool $isAuthorized,
		public readonly ?McpUserAuthDto $authorization = null,
		public readonly array $availableActions = [],
	)
	{
	}

	/**
	 * Create DTO from array data (for backward compatibility)
	 */
	public static function createFromArray(array $data): self
	{
		$serverData = [
			'id' => $data['id'],
			'name' => $data['name'],
			'description' => $data['description'] ?? '',
			'serverUrl' => $data['serverUrl'],
			'transportType' => $data['transportType'],
			'authType' => $data['authType'],
			'isActive' => $data['isActive'] ?? true,
			'sourceType' => $data['sourceType'],
			'provider' => $data['provider'] ?? null,
			'iconUrl' => $data['iconUrl'] ?? null,
		];
		
		return new self(
			server: McpServerDto::createFromArray($serverData),
			isAuthorized: $data['isAuthorized'] ?? false,
			authorization: isset($data['authorization'])
				? McpUserAuthDto::createFromArray($data['authorization'])
				: null,
		);
	}

	/**
	 * Convert to array
	 */
	public function toArray(): array
	{
		return [
			...$this->server->toArray(),
			'createdAt' => $this->authorization?->createdAt?->format('Y-m-d H:i:s'),
			'updatedAt' => $this->authorization?->updatedAt?->format('Y-m-d H:i:s'),
			'isAuthorized' => $this->isAuthorized,
			'authorization' => $this->authorization?->toArray(),
			'availableActions' => $this->availableActions,
		];
	}

	/**
	 * Create a copy with changed fields
	 */
	public function copyWith(array $changes): self
	{
		$server = $this->server;
		if (isset($changes['server']))
		{
			$server = $changes['server'];
		}
		elseif (array_intersect_key($changes, array_flip([
			'id',
			'name',
			'description',
			'serverUrl',
			'transportType',
			'authType',
			'isActive',
			'sourceType',
			'provider',
			'iconUrl',
		]))) {
			$server = $this->server->copyWith($changes);
		}

		$authorization = $this->authorization;
		if (isset($changes['authorization'])) {
			$authorization = $changes['authorization'] instanceof McpUserAuthDto
				? $changes['authorization']
				: McpUserAuthDto::createFromArray($changes['authorization'])
			;
		}
		
		return new self(
			server: $server,
			isAuthorized: $changes['isAuthorized'] ?? $this->isAuthorized,
			authorization: $authorization,
			availableActions: $changes['availableActions'] ?? $this->availableActions,
		);
	}

	public function jsonSerialize(): mixed
	{
		return $this->toArray();
	}
}
