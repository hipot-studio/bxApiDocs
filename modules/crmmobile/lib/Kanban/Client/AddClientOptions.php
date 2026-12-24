<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\Kanban\Client;

use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\UserPermissions;

/**
 * What the CRM list needs to add a client to an item: the client fields of the entity and the client permissions
 * of the user. The list picks the available fields by the permissions itself.
 */
final class AddClientOptions
{
	private const CLIENT_ENTITY_TYPES = [
		\CCrmOwnerType::ContactName => \CCrmOwnerType::Contact,
		\CCrmOwnerType::CompanyName => \CCrmOwnerType::Company,
	];

	/**
	 * The fields of the compound client field of the editor, under the same condition.
	 * The client contact and company settings are not asked: a lead and a quote report them as disabled
	 * while having a client.
	 *
	 * @see \Bitrix\Crm\Service\EditorAdapter::getClientField()
	 *
	 * @return array<int, array{name: string, type: string, entityTypeName: string, multiple: bool}>
	 */
	public static function fields(Factory $factory): array
	{
		if (!$factory->isClientEnabled())
		{
			return [];
		}

		return [
			[
				'name' => 'CONTACT_IDS',
				'type' => 'multiple_contact',
				'entityTypeName' => \CCrmOwnerType::ContactName,
				'multiple' => true,
			],
			[
				'name' => 'COMPANY_ID',
				'type' => 'company',
				'entityTypeName' => \CCrmOwnerType::CompanyName,
				'multiple' => false,
			],
		];
	}

	/**
	 * @return array<string, array{read: bool, update: bool, add: bool}>
	 */
	public static function permissions(UserPermissions $userPermissions): array
	{
		$entityTypePermissions = $userPermissions->entityType();

		$result = [];
		foreach (self::CLIENT_ENTITY_TYPES as $entityTypeName => $entityTypeId)
		{
			$result[$entityTypeName] = [
				'read' => $entityTypePermissions->canReadItems($entityTypeId),
				'update' => $entityTypePermissions->canUpdateItems($entityTypeId),
				'add' => $entityTypePermissions->canAddItems($entityTypeId),
			];
		}

		return $result;
	}
}
