<?php

namespace Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt;

use Bitrix\Crm\Integration\AI\Enum\GlobalSetting;

final class AssessCall extends Base
{
	public function code(): string
	{
		return 'ASSESS_CALL';
	}

	public function sortOrder(): ?int
	{
		return 400;
	}

	protected function getGlobalSetting(): ?GlobalSetting
	{
		return GlobalSetting::CallAssessment;
	}
}
