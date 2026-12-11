<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Access\Duplicate;

use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\UserPermissions;

/**
 * Two questions the executor asks before every pass, not only at enqueue time: does the tariff
 * allow the tool at all, and can this particular initiator read this particular type's records.
 * Permissions change between enqueueing and the last pass, so this is re-checked, not cached.
 */
final class SearchAccess
{
	public function isToolAvailable(): bool
	{
		// The tool has no tariff rule of its own: it lives under the existing duplicate control
		// restriction (crm/lib/restriction/restrictionmanager.php:389).
		return RestrictionManager::isDuplicateControlPermitted();
	}

	public function canRead(int $userId, int $entityTypeId): bool
	{
		if ($userId <= 0)
		{
			// Never answer about "whoever is current" when asked about an unknown user.
			return false;
		}

		if (!$this->isToolAvailable() || !$this->typeExists($entityTypeId))
		{
			return false;
		}

		return Container::getInstance()
			->getUserPermissions($userId)
			->entityType()
			->canReadItems($entityTypeId)
		;
	}

	public function canWrite(int $userId, int $entityTypeId, int $entityId): bool
	{
		if ($userId <= 0 || $entityId <= 0 || !$this->isToolAvailable() || !$this->typeExists($entityTypeId))
		{
			return false;
		}

		return Container::getInstance()
			->getUserPermissions($userId)
			->item()
			->canUpdate($entityTypeId, $entityId)
		;
	}

	/**
	 * Split out of {@see canRead()} so the controller can tell "the type has no factory"
	 * (`DUPLICATE_SEARCH_TYPE_UNKNOWN`) apart from "the user cannot read it"
	 * (`DUPLICATE_SEARCH_ACCESS_DENIED`) — `canRead()` alone collapses both into one boolean.
	 */
	public function typeExists(int $entityTypeId): bool
	{
		return Container::getInstance()->getFactory($entityTypeId) !== null;
	}

	/**
	 * Reading the result runs under the same operation as walking the selection: a user who may
	 * only view records must still see the list of their duplicates. Merging is a different
	 * operation and stays with the existing merge mechanism.
	 */
	public function operation(): string
	{
		return UserPermissions::OPERATION_READ;
	}
}

