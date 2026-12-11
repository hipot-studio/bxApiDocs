<?php

namespace Bitrix\Crm\Component\EntityDetails\ClientContacts;

use Bitrix\Crm\Binding\ContactCompanyTable;
use Bitrix\Crm\Binding\DealContactTable;
use Bitrix\Crm\Binding\EntityContactTable;
use Bitrix\Crm\Binding\LeadContactTable;
use Bitrix\Crm\Binding\OwnerBindingFilter;
use Bitrix\Crm\Binding\QuoteContactTable;
use Bitrix\Crm\Component\EntityList\ClientTab\ClientTabContext;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use CCrmOwnerType;

/**
 * The mark "already bound" of the loaders of the block "Client" in the mode of the window: the block shows only the
 * window of contacts (its size is {@see ContactsWindow::getSize()}), so a chosen contact or a contact of a chosen
 * company may be bound to the card already, out of the window. The bindings are checked by one query to the binding
 * table of the type of the card.
 * Nothing is answered without the right to read the card, for a type without the "Contacts" tab, or when the
 * contacts of the card are closed to the reader ({@see ClientTabContext::isClosedToReader()}).
 */
final class AlreadyBoundContacts
{
	/**
	 * @param int[] $contactIds
	 * @return int[]|null the bound contacts of the list in its order; null - no answer
	 */
	public function filter(ItemIdentifier $owner, array $contactIds): ?array
	{
		$ownerTypeId = $owner->getEntityTypeId();
		$ownerId = $owner->getEntityId();
		if ($ownerId <= 0 || !OwnerBindingFilter::isSupported(CCrmOwnerType::Contact, $ownerTypeId))
		{
			return null;
		}

		if (!Container::getInstance()->getUserPermissions()->item()->canReadItemIdentifier($owner))
		{
			return null;
		}

		// The contacts of the card closed to the reader: whether one is bound would tell the value of the field.
		if (ClientTabContext::isClosedToReader($ownerTypeId, $ownerId, CCrmOwnerType::Contact))
		{
			return null;
		}

		$contactIds = array_values(array_unique(array_filter(
			array_map('intval', $contactIds),
			static fn(int $id): bool => $id > 0,
		)));
		if (empty($contactIds))
		{
			return [];
		}

		$boundIds = array_flip($this->readBoundIds($ownerTypeId, $ownerId, $contactIds));

		return array_values(array_filter($contactIds, static fn(int $id): bool => isset($boundIds[$id])));
	}

	/**
	 * GET_CLIENT_INFO of the block: the flag is asked by PARAMS.CHECK_OWNER_BINDING = 'Y' with the card in
	 * PARAMS.ownerEntityTypeId and PARAMS.ownerEntityId.
	 *
	 * @return bool|null null - no answer, the key is not put into the response
	 */
	public function forClientInfo(array $params, int $contactId): ?bool
	{
		if (($params['CHECK_OWNER_BINDING'] ?? null) !== 'Y' || $contactId <= 0)
		{
			return null;
		}

		$ownerTypeId = $this->readInt($params['ownerEntityTypeId'] ?? null);
		$ownerId = $this->readInt($params['ownerEntityId'] ?? null);
		if ($ownerTypeId <= 0 || $ownerId <= 0)
		{
			return null;
		}

		$boundIds = $this->filter(new ItemIdentifier($ownerTypeId, $ownerId), [$contactId]);

		return $boundIds === null ? null : in_array($contactId, $boundIds, true);
	}

	/**
	 * GET_SECONDARY_ENTITY_INFOS of the block (the contacts of a chosen company): the bound ones are asked by
	 * PARAMS.OWNER_ID - the id of the card of the type the loader serves.
	 *
	 * @param int[] $contactIds the ids of ENTITY_INFOS of the response
	 * @return int[]|null null - no answer, the key is not put into the response
	 */
	public function forSecondaryInfos(int $ownerTypeId, array $params, array $contactIds): ?array
	{
		$ownerId = $this->readInt($params['OWNER_ID'] ?? null);
		if ($ownerId <= 0)
		{
			return null;
		}

		return $this->filter(new ItemIdentifier($ownerTypeId, $ownerId), $contactIds);
	}

	private function readInt(mixed $value): int
	{
		return is_scalar($value) ? (int)$value : 0;
	}

	/**
	 * @param int[] $contactIds
	 * @return int[]
	 */
	private function readBoundIds(int $ownerTypeId, int $ownerId, array $contactIds): array
	{
		$query = match ($ownerTypeId)
		{
			CCrmOwnerType::Deal => [DealContactTable::class, ['=DEAL_ID' => $ownerId]],
			CCrmOwnerType::Lead => [LeadContactTable::class, ['=LEAD_ID' => $ownerId]],
			CCrmOwnerType::Quote => [QuoteContactTable::class, ['=QUOTE_ID' => $ownerId]],
			CCrmOwnerType::Company => [ContactCompanyTable::class, ['=COMPANY_ID' => $ownerId]],
			default => [EntityContactTable::class, ['=ENTITY_TYPE_ID' => $ownerTypeId, '=ENTITY_ID' => $ownerId]],
		};
		[$dataClass, $filter] = $query;

		$rows = $dataClass::getList([
			'select' => ['CONTACT_ID'],
			'filter' => $filter + ['@CONTACT_ID' => $contactIds],
		]);

		$ids = [];
		while ($row = $rows->fetch())
		{
			$ids[] = (int)$row['CONTACT_ID'];
		}

		return $ids;
	}
}
