<?php

namespace Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt;

use Bitrix\Crm\Integration\AI\Enum\GlobalSetting;

final class FillFields extends Base
{
	public function code(): string
	{
		return 'FILL_FIELDS';
	}

	public function sortOrder(): ?int
	{
		return 300;
	}

	protected function getGlobalSetting(): ?GlobalSetting
	{
		return GlobalSetting::FillItemFromCall;
	}
}
