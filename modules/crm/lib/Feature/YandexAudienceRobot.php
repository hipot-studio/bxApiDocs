<?php

namespace Bitrix\Crm\Feature;

use Bitrix\Crm\Feature\Category\BaseCategory;
use Bitrix\Crm\Feature\Category\Integration;
use Bitrix\Main\Localization\Loc;

/**
 * Kill switch of the automation robot "Yandex ads" (crmcreateadsactivityya).
 */
final class YandexAudienceRobot extends AbstractCrmFlag
{
	public function getName(): string
	{
		return Loc::getMessage('CRM_FEATURE_YANDEX_AUDIENCE_ROBOT_NAME_1');
	}

	public function getCategory(): BaseCategory
	{
		return Integration::getInstance();
	}

	public function enabledByDefault(): bool
	{
		return true;
	}
}
