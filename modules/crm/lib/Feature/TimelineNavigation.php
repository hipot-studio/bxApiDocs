<?php
declare(strict_types=1);

namespace Bitrix\Crm\Feature;

use Bitrix\Main\Localization\Loc;

final class TimelineNavigation extends AbstractCrmFlag
{
	public function getName(): string
	{
		return Loc::getMessage('CRM_FEATURE_TIMELINE_NAVIGATION_NAME');
	}
}
