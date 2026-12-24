<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

use Bitrix\AiAssistant\DataProviders\UserProvider;
use Bitrix\AiAssistant\RemoteMcp\Enum\SharingEntityType;

/**
 * Collection for holding McpAuthSharingDto objects
 */
final class McpAuthSharingCollection extends BaseCollection
{
	/**
	 * @var McpAuthSharingDto[]
	 */
	protected array $items = [];

	public function __construct(McpAuthSharingDto ...$sharings)
	{
		$this->items = $sharings;
	}

	/**
	 * Create collection from array of sharing data
	 */
	public static function createFromArray(array $sharingsData): self
	{
		$sharings = array_map(
			fn(array $sharingData) => McpAuthSharingDto::createFromArray($sharingData),
			$sharingsData
		);

		return new self(...$sharings);
	}

	/**
	 * Create collection from array of McpAuthSharingDto objects
	 */
	public static function createFromDtos(array $sharings): self
	{
		return new self(...$sharings);
	}

	/**
	 * Get sharing by ID
	 */
	public function getById(int $id): ?McpAuthSharingDto
	{
		foreach ($this->items as $sharing)
		{
			if ($sharing->id === $id)
			{
				return $sharing;
			}
		}

		return null;
	}

	/**
	 * Filter sharings by entity type
	 */
	public function getByEntityType(string $entityType): self
	{
		$filteredSharings = array_filter(
			$this->items,
			fn(McpAuthSharingDto $sharing) => $sharing->entityType->value === $entityType
		);

		return new self(...$filteredSharings);
	}

	/**
	 * Filter sharings by entity ID
	 */
	public function getByEntityId(int $entityId): self
	{
		$filteredSharings = array_filter(
			$this->items,
			fn(McpAuthSharingDto $sharing) => $sharing->entityId === $entityId
		);

		return new self(...$filteredSharings);
	}

	/**
	 * Filter sharings by owner auth ID
	 */
	public function getByOwnerAuthId(int $ownerAuthId): self
	{
		$filteredSharings = array_filter(
			$this->items,
			fn(McpAuthSharingDto $sharing) => $sharing->ownerUserAuthId === $ownerAuthId
		);

		return new self(...$filteredSharings);
	}

	/**
	 * Get sharings for all users
	 */
	public function getAllUsersSharings(): self
	{
		$filteredSharings = array_filter(
			$this->items,
			fn(McpAuthSharingDto $sharing) => $sharing->isForAllUsers()
		);

		return new self(...$filteredSharings);
	}

	/**
	 * Get sharings for departments
	 */
	public function getDepartmentSharings(): self
	{
		$filteredSharings = array_filter(
			$this->items,
			fn(McpAuthSharingDto $sharing) => $sharing->isForDepartment()
		);

		return new self(...$filteredSharings);
	}

	/**
	 * Get sharings for specific users
	 */
	public function getUserSharings(): self
	{
		$filteredSharings = array_filter(
			$this->items,
			fn(McpAuthSharingDto $sharing) => $sharing->isForUser()
		);

		return new self(...$filteredSharings);
	}

	/**
	 * Get all sharings as array
	 */
	public function toArray(): array
	{
		return array_map(
			fn(McpAuthSharingDto $sharing) => $sharing->toArray(),
			$this->items
		);
	}

	/**
	 * Get sharing IDs
	 */
	public function getIds(): array
	{
		return array_map(fn(McpAuthSharingDto $sharing) => $sharing->id, $this->items);
	}

	/**
	 * Get owner auth IDs
	 */
	public function getOwnerAuthIds(): array
	{
		return array_map(fn(McpAuthSharingDto $sharing) => $sharing->ownerUserAuthId, $this->items);
	}

	/**
	 * Get unique owner auth IDs
	 */
	public function getUniqueOwnerAuthIds(): array
	{
		return array_unique($this->getOwnerAuthIds());
	}

	/**
	 * Get entity IDs
	 */
	public function getEntityIds(): array
	{
		return array_filter(
			array_map(fn(McpAuthSharingDto $sharing) => $sharing->entityId, $this->items),
			fn($id) => $id !== null
		);
	}

	/**
	 * Get unique entity types
	 */
	public function getEntityTypes(): array
	{
		$entityTypes = array_map(
			fn(McpAuthSharingDto $sharing) => $sharing->entityType->value,
			$this->items
		);
		return array_unique($entityTypes);
	}

	/**
	 * Check if collection has sharing for entity
	 */
	public function hasForEntity(string $entityType, ?int $entityId): bool
	{
		foreach ($this->items as $sharing)
		{
			if ($sharing->entityType->value === $entityType && $sharing->entityId === $entityId)
			{
				return true;
			}
		}

		return false;
	}

	public function enrichWithNames(UserProvider $userProvider, ?array $formatedUserNames = null): self
	{
		$items = [];
		$userIds = [];
		foreach ($this->items as $sharing)
		{
			if ($sharing->entityType === SharingEntityType::User)
			{
				$userIds[] = $sharing->entityId;
			}
		}

		$formatedUserNames ??= $userIds === []
			? []
			: $userProvider->getUserFormatedNames(array_values(array_unique($userIds)));

		foreach ($this->items as $sharing)
		{
			if ($sharing->entityType === SharingEntityType::User && isset($formatedUserNames[$sharing->entityId]))
			{
				$items[] = $sharing->copyWith([
					'name' => $formatedUserNames[$sharing->entityId]['name'],
					'avatarId' => $formatedUserNames[$sharing->entityId]['avatar'],
				]);
			}
			else
			{
				$items[] = $sharing;
			}
		}

		return new self(...$items);
	}

	/**
	 * Create new instance with sharings
	 */
	protected function createNew(mixed ...$sharings): static
	{
		return new self(...$sharings);
	}
}
