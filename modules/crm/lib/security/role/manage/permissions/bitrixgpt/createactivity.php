<?php

namespace Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt;

use Bitrix\Crm\Integration\AI\Enum\GlobalSetting;

final class CreateActivity extends Base
{
	public function code(): string
	{
		return 'CREATE_ACTIVITY';
	}

	public function sortOrder(): ?int
	{
		return 500;
	}

	protected function getGlobalSetting(): ?GlobalSetting
	{
		return GlobalSetting::AnalyzeCommunication;
	}
}
