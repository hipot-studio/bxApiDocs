<?php

namespace Bitrix\Crm\Component\EntityDetails\ClientContacts;

use Bitrix\Crm\Binding\ContactCompanyTable;
use Bitrix\Crm\Binding\DealContactTable;
use Bitrix\Crm\Binding\EntityContactTable;
use Bitrix\Crm\Binding\LeadContactTable;
use Bitrix\Crm\Binding\OwnerBindingFilter;
use Bitrix\Crm\Binding\QuoteContactTable;
use Bitrix\Crm\ContactTable;
use Bitrix\Crm\ItemIdentifier;
use CCrmOwnerType;

/**
 * The contact bindings a save of the block "Client" in the mode of the window writes: the explicit changes of the
 * block applied to the bindings read at the moment of the save.
 * One query reads the current bindings, one more checks the existence of the candidates for the primary contact
 * when the primary is unbound: the number of queries does not depend on the number of the contacts of the card.
 */
final class ContactChangesResolver
{
	/**
	 * The explicit changes are accepted for a saved card of a type with the "Contacts" tab.
	 * The feature flag is not asked: the save follows the mode the page was loaded in.
	 */
	public static function isAccepted(int $ownerTypeId, int $ownerId): bool
	{
		return $ownerId > 0 && OwnerBindingFilter::isSupported(CCrmOwnerType::Contact, $ownerTypeId);
	}

	/**
	 * @return array<int, array{CONTACT_ID: int, SORT: int, IS_PRIMARY: string}> bindings in the EntityBinding format
	 */
	public function resolve(ItemIdentifier $owner, ContactChangeSet $changes): array
	{
		return (new ContactChangeApplier())->apply(
			$this->readCurrentBindings($owner),
			$changes,
			$owner->getEntityTypeId() !== CCrmOwnerType::Company,
			$this->filterExistingContactIds(...),
		);
	}

	private function readCurrentBindings(ItemIdentifier $owner): array
	{
		$ownerTypeId = $owner->getEntityTypeId();
		$ownerId = $owner->getEntityId();

		return match ($ownerTypeId)
		{
			CCrmOwnerType::Deal => DealContactTable::getDealBindings($ownerId),
			CCrmOwnerType::Lead => LeadContactTable::getLeadBindings($ownerId),
			CCrmOwnerType::Quote => QuoteContactTable::getQuoteBindings($ownerId),
			CCrmOwnerType::Company => ContactCompanyTable::getCompanyBindings($ownerId),
			default => EntityContactTable::getList([
				'select' => ['CONTACT_ID', 'SORT', 'ROLE_ID', 'IS_PRIMARY'],
				'filter' => [
					'=ENTITY_TYPE_ID' => $ownerTypeId,
					'=ENTITY_ID' => $ownerId,
				],
				'order' => ['SORT' => 'ASC', 'CONTACT_ID' => 'ASC'],
			])->fetchAll(),
		};
	}

	/**
	 * @param int[] $contactIds
	 * @return int[]
	 */
	private function filterExistingContactIds(array $contactIds): array
	{
		if (empty($contactIds))
		{
			return [];
		}

		return array_map(
			'intval',
			array_column(
				ContactTable::getList([
					'select' => ['ID'],
					'filter' => ['@ID' => $contactIds],
				])->fetchAll(),
				'ID',
			),
		);
	}
}
