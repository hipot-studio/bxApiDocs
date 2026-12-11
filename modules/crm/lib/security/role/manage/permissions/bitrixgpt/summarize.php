<?php

namespace Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt;

use Bitrix\Crm\Integration\AI\Enum\GlobalSetting;

final class Summarize extends Base
{
	public function code(): string
	{
		return 'SUMMARIZE';
	}

	public function sortOrder(): ?int
	{
		return 200;
	}

	protected function getGlobalSetting(): ?GlobalSetting
	{
		return GlobalSetting::Summarize;
	}
}
