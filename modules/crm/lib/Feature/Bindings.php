<?php

namespace Bitrix\Crm\Feature;

use Bitrix\Main\Localization\Loc;

final class Bindings extends AbstractCrmFlag
{
	public function getName(): string
	{
		return (string)Loc::getMessage('CRM_FEATURE_BINDINGS_NAME');
	}
}
