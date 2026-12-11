<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Item\Binding;

use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\InvalidOperationException;
use Bitrix\Main\Localization\Loc;
use CCrmContact;
use CCrmEvent;
use CCrmOwnerType;

final class PrimaryContactHistory
{
	public static function register(
		ItemIdentifier $owner,
		?int $oldContactId,
		int $newContactId,
		int $authorId,
	): void
	{
		$ownerType = new EntityType($owner->getEntityTypeId());
		if (!PrimaryContactSupport::isSupported($ownerType))
		{
			throw new InvalidOperationException('Primary contact is not supported for this entity type');
		}

		Loc::loadMessages(__FILE__);
		$eventId = (new CCrmEvent())->Add(
			[
				'ENTITY_TYPE' => CCrmOwnerType::ResolveName($owner->getEntityTypeId()),
				'ENTITY_ID' => $owner->getEntityId(),
				'ENTITY_FIELD' => 'CONTACT_ID',
				'EVENT_TYPE' => CCrmEvent::TYPE_CHANGE,
				'EVENT_NAME' => Loc::getMessage('CRM_PRIMARY_CONTACT_HISTORY_CHANGED'),
				'EVENT_TEXT_1' => self::contactName($oldContactId),
				'EVENT_TEXT_2' => self::contactName($newContactId),
				'USER_ID' => $authorId,
			],
			false,
		);

		if ((int)$eventId <= 0)
		{
			throw new InvalidOperationException('Could not register the primary contact change');
		}
	}

	private static function contactName(?int $contactId): string
	{
		if (!($contactId > 0))
		{
			return '';
		}

		$contact = CCrmContact::GetListEx(
			[],
			[
				'=ID' => $contactId,
				'CHECK_PERMISSIONS' => 'N',
			],
			false,
			false,
			['HONORIFIC', 'NAME', 'SECOND_NAME', 'LAST_NAME'],
		)->Fetch();

		return is_array($contact) ? CCrmContact::PrepareFormattedName($contact, '', false) : '';
	}
}
