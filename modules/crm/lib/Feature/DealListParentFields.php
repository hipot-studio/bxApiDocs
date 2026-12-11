<?php

namespace Bitrix\Crm\Feature;

use Bitrix\Main\Localization\Loc;

final class DealListParentFields extends AbstractCrmFlag
{
	public function getName(): string
	{
		return (string)Loc::getMessage('CRM_FEATURE_DEAL_LIST_PARENT_FIELDS_NAME');
	}

	public function enabledByDefault(): bool
	{
		return false;
	}
}
