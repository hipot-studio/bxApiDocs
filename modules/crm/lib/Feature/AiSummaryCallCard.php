<?php

namespace Bitrix\Crm\Feature;

use Bitrix\Crm\Feature\Category\BaseCategory;
use Bitrix\Crm\Feature\Category\Experimental;
use Bitrix\Main\Localization\Loc;

final class AiSummaryCallCard extends AbstractCrmFlag
{
	public function getName(): string
	{
		return Loc::getMessage('CRM_FEATURE_AI_SUMMARY_CALL_CARD_NAME');
	}

	public function getCategory(): BaseCategory
	{
		return Experimental::getInstance();
	}
}
