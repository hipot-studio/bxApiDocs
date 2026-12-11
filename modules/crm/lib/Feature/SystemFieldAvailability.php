<?php

namespace Bitrix\Crm\Feature;

use Bitrix\Main\Localization\Loc;

/**
 * Feature switch of the system field availability setting.
 */
final class SystemFieldAvailability extends AbstractCrmFlag
{
	public function getName(): string
	{
		return Loc::getMessage('CRM_FEATURE_SYSTEM_FIELD_AVAILABILITY_NAME') ?? $this->getId();
	}

	public function getCategory(): Category\SystemField
	{
		return Category\SystemField::getInstance();
	}

	/**
	 * The setting works on a portal nobody switched it off on: the feature ships enabled.
	 */
	public function enabledByDefault(): bool
	{
		return true;
	}
}
