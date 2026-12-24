<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

use Bitrix\AiAssistant\RemoteMcp\Enum\SharingEntityType;
use Bitrix\Main\Type\DateTime;

/**
 * DTO for transferring MCP authorization sharing data
 */
final class McpAuthSharingDto
{
	public function __construct(
		public readonly ?int $id,
		public readonly int $ownerUserAuthId,
		public readonly SharingEntityType $entityType,
		public readonly ?int $entityId,
		public readonly ?DateTime $createdAt = null,
		public readonly ?DateTime $updatedAt = null,
		public readonly ?string $name = null,
		public readonly ?int $avatarId = null,
	)
	{
	}

	/**
	 * Create DTO from array data
	 */
	public static function createFromArray(array $params): self
	{
		$now = new DateTime();
		
		$createdAt = $now;
		if (!empty($params['createdAt']))
		{
			if ($params['createdAt'] instanceof DateTime)
			{
				$createdAt = $params['createdAt'];
			}
			else
			{
				$createdAt = new DateTime($params['createdAt']);
			}
		}
		
		$updatedAt = $now;
		if (!empty($params['updatedAt']))
		{
			if ($params['updatedAt'] instanceof DateTime)
			{
				$updatedAt = $params['updatedAt'];
			}
			else
			{
				$updatedAt = new DateTime($params['updatedAt']);
			}
		}
		
		return new self(
			id: $params['id'] ?? null,
			ownerUserAuthId: (int)$params['ownerUserAuthId'],
			entityType: SharingEntityType::from($params['entityType']),
			entityId: isset($params['entityId']) ? (int)$params['entityId'] : null,
			createdAt: $createdAt,
			updatedAt: $updatedAt,
		);
	}

	/**
	 * Convert to array
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->entityId,
			'entityType' => $this->entityType->value,
		];
	}

	/**
	 * Create a copy with changed fields
	 */
	public function copyWith(array $changes): self
	{
		return new self(
			id: $changes['id'] ?? $this->id,
			ownerUserAuthId: $changes['ownerUserAuthId'] ?? $this->ownerUserAuthId,
			entityType: isset($changes['entityType']) 
				? SharingEntityType::from($changes['entityType']) 
				: $this->entityType,
			entityId: array_key_exists('entityId', $changes) ? $changes['entityId'] : $this->entityId,
			createdAt: $changes['createdAt'] ?? $this->createdAt,
			updatedAt: $changes['updatedAt'] ?? $this->updatedAt,
			name: $changes['name'] ?? $this->name,
			avatarId: $changes['avatarId'] ?? $this->avatarId,
		);
	}

	/**
	 * Check if sharing is for all users
	 */
	public function isForAllUsers(): bool
	{
		return $this->entityType === SharingEntityType::AllUsers;
	}

	/**
	 * Check if sharing is for a department
	 */
	public function isForDepartment(): bool
	{
		return $this->entityType === SharingEntityType::Department;
	}

	/**
	 * Check if sharing is for a specific user
	 */
	public function isForUser(): bool
	{
		return $this->entityType === SharingEntityType::User;
	}
}


