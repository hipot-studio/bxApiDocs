<?php

namespace Bitrix\Crm\Feature;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Localization\Loc;

final class SmartProcessPerson extends AbstractCrmFlag
{
	public function getName(): string
	{
		return (string)Loc::getMessage('CRM_FEATURE_SMART_PROCESS_PERSON_NAME');
	}

	public function enabledByDefault(): bool
	{
		return false;
	}

	public static function isEnabled(): bool
	{
		return Feature::isEnabled(self::class, new Context());
	}
}
