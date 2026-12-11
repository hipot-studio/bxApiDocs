<?php

namespace Bitrix\Crm\Feature;

use Bitrix\Main\Localization\Loc;

final class DuplicateSearch extends AbstractCrmFlag
{
	public function getName(): string
	{
		return (string)Loc::getMessage('CRM_FEATURE_DUPLICATE_SEARCH_NAME');
	}
}
