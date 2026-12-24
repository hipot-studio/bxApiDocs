<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\Entity;

use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Main\Result;

/**
 * A client is bound to an item only by a user who can read the client.
 *
 * Only the clients the save adds are checked: the ones the item already has stay bound whoever saves it,
 * otherwise the card of an item with a client closed to the user could not be saved at all.
 *
 * A value that is neither empty nor a number is denied: the save still reads an id out of it (`{"value": 42}`,
 * "42abc", true). The update operation of crm checks the read of every client of a changed client field of
 * the item as well, CONTACT_BINDINGS included, but only after the save is prepared and with its own error.
 */
final class ClientBindingAccess
{
	private const CLIENT_FIELDS = [
		'CONTACT_ID' => \CCrmOwnerType::Contact,
		'CONTACT_IDS' => \CCrmOwnerType::Contact,
		'COMPANY_ID' => \CCrmOwnerType::Company,
		'COMPANY_IDS' => \CCrmOwnerType::Company,
	];

	/**
	 * @param array $data fields of the save as they go to the item
	 */
	public static function check(Item $entity, array $data, UserPermissions $userPermissions): Result
	{
		$result = new Result();
		$itemPermissions = $userPermissions->item();

		foreach (self::CLIENT_FIELDS as $fieldName => $entityTypeId)
		{
			if (!array_key_exists($fieldName, $data))
			{
				continue;
			}

			$sentIds = self::normalizeIds((array)$data[$fieldName]);
			if ($sentIds === null)
			{
				// what the check cannot read as an id, the save may still read as one
				return $result->addError(ErrorCode::getAccessDeniedError());
			}

			$currentIds = self::normalizeIds(self::getCurrentValue($entity, $fieldName)) ?? [];
			$newIds = array_diff($sentIds, $currentIds);
			foreach ($newIds as $id)
			{
				if (!$itemPermissions->canRead($entityTypeId, $id))
				{
					return $result->addError(ErrorCode::getAccessDeniedError());
				}
			}
		}

		return $result;
	}

	/**
	 * A field may come by the entity name of a common field: a company card sends its contacts as CONTACT_ID,
	 * the item keeps them in CONTACT_IDS.
	 *
	 * Item::get() throws on a field disabled for the item: such a field has no bound clients to keep.
	 */
	private static function getCurrentValue(Item $entity, string $fieldName): array
	{
		$fieldName = array_flip($entity->getFieldsMap())[$fieldName] ?? $fieldName;
		if (!$entity->hasField($fieldName) || $entity->isFieldDisabled($fieldName))
		{
			return [];
		}

		return (array)$entity->get($fieldName);
	}

	/**
	 * @return int[]|null positive ids of the values, empty and non-positive ones skipped; `null` when a value is
	 * neither empty nor a number
	 */
	private static function normalizeIds(array $values): ?array
	{
		$ids = [];
		foreach ($values as $value)
		{
			if ($value === null || $value === '')
			{
				continue;
			}

			if (is_bool($value) || !is_numeric($value))
			{
				return null;
			}

			$id = (int)$value;
			if ($id > 0)
			{
				$ids[] = $id;
			}
		}

		return array_values(array_unique($ids));
	}
}
