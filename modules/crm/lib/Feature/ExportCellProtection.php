<?php

namespace Bitrix\Crm\Feature;

use Bitrix\Main\Localization\Loc;

final class ExportCellProtection extends AbstractCrmFlag
{
	public function getName(): string
	{
		return (string)Loc::getMessage('CRM_FEATURE_EXPORT_CELL_PROTECTION_NAME');
	}

	public function enabledByDefault(): bool
	{
		return false;
	}
}
