<?php
declare(strict_types=1);

namespace Bitrix\Crm\Feature;

use Bitrix\Main\Localization\Loc;

final class BitrixGptPermissions extends AbstractCrmFlag
{
	public function allowSwitchBySecretLink(): bool
	{
		return false;
	}

	public function getName(): string
	{
		return Loc::getMessage('CRM_FEATURE_BITRIX_GPT_PERMISSIONS_NAME');
	}
}
