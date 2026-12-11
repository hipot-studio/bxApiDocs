<?php

namespace Bitrix\Crm\Feature;

use Bitrix\Main\Localization\Loc;

final class AvitoTrackingSource extends AbstractCrmFlag
{
	public function getName(): string
	{
		return Loc::getMessage('CRM_FEATURE_AVITO_TRACKING_SOURCE_NAME');
	}

	public function isManagedByFeatureRepository(): bool
	{
		return false;
	}

	public function allowSwitchBySecretLink(): bool
	{
		return false;
	}
}
