<?php

namespace Bitrix\Crm\Feature;

use Bitrix\Main\Localization\Loc;

/**
 * Fields of the contact, the company, the parent items and "More contacts" on the deal kanban card.
 * Smart process kanbans and the mobile kanban do not depend on the flag.
 */
final class KanbanRelatedFields extends AbstractCrmFlag
{
	public function getName(): string
	{
		return (string)Loc::getMessage('CRM_FEATURE_KANBAN_RELATED_FIELDS_NAME');
	}

	public function enabledByDefault(): bool
	{
		return false;
	}
}
