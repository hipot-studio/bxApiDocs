<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Crm;

use Bitrix\Booking\Entity\Client\ClientCollection;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\UserPermissions\EntityPermissions\Item;
use Bitrix\Main\Loader;

class ClientAccessProvider
{
	/**
	 * Access map to determine permissions for current user.
	 * Contain array like [<type>_<id> => ['read' => bool]], ex. ['COMPANY_24' => ['read' => true], 'CONTACT_12' => ['read' => false], ...]
	 */
	public function getReadAccessMap(ClientCollection $clientCollection): array
	{
		if (
			!Loader::includeModule('crm')
			|| $clientCollection->isEmpty()
		)
		{
			return [];
		}

		$clientIdsByType = [];

		foreach ($clientCollection as $client)
		{
			$type = $client->getType()?->getCode();
			$id = $client->getId();

			if ($id !== null && $this->getCrmOwnerType($type) !== null)
			{
				$clientIdsByType[$type][] = $id;
			}
		}

		if (empty($clientIdsByType))
		{
			return [];
		}

		$permissionItem = Container::getInstance()->getUserPermissions()->item();
		$accessMap = [];

		foreach ($clientIdsByType as $type => $ids)
		{
			$readMap = $this->getItemReadMap($permissionItem, $this->getCrmOwnerType($type), $ids);

			foreach ($readMap as $id => $canRead)
			{
				$accessKey = sprintf('%s_%s', $type, $id);
				$accessMap[$accessKey] = [
					'read' => $canRead,
				];
			}
		}

		return $accessMap;
	}

	/**
	 * Returns whether the user can read crm contacts, companies or deals by crm rights.
	 * Non-positive user or item ids and other entity types are never readable.
	 *
	 * @param int[] $ids
	 * @return array<int, bool> [<id> => bool]
	 */
	public function getItemReadAccessMap(int $entityTypeId, array $ids, int $userId): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		$readMap = array_fill_keys($ids, false);

		if (
			empty($ids)
			|| $userId <= 0
			|| !Loader::includeModule('crm')
			|| !in_array($entityTypeId, [\CCrmOwnerType::Contact, \CCrmOwnerType::Company, \CCrmOwnerType::Deal], true)
		)
		{
			return $readMap;
		}

		$positiveIds = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));

		if (empty($positiveIds))
		{
			return $readMap;
		}

		$permissionItem = Container::getInstance()->getUserPermissions($userId)->item();

		return array_replace($readMap, $this->getItemReadMap($permissionItem, $entityTypeId, $positiveIds));
	}

	/**
	 * @param int[] $ids
	 * @return array<int, bool>
	 */
	private function getItemReadMap(Item $permissionItem, int $entityTypeId, array $ids): array
	{
		$ids = array_values(array_unique($ids));
		$permissionItem->preloadPermissionAttributes($entityTypeId, $ids);

		$readMap = [];

		foreach ($ids as $id)
		{
			$readMap[$id] = $permissionItem->canRead($entityTypeId, $id);
		}

		return $readMap;
	}

	private function getCrmOwnerType(?string $clientType): ?int
	{
		return match ($clientType)
		{
			\CCrmOwnerType::CompanyName => \CCrmOwnerType::Company,
			\CCrmOwnerType::ContactName => \CCrmOwnerType::Contact,
			default => null,
		};
	}
}
