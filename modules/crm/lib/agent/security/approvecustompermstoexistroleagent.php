<?php

namespace Bitrix\Crm\Agent\Security;

use Bitrix\Crm\Agent\AgentBase;
use Bitrix\Crm\Security\EntityPermission\ApproveCustomPermsToExistRole;
use Bitrix\Crm\Security\Role\PermissionsManager;

class ApproveCustomPermsToExistRoleAgent extends AgentBase
{
	public const AGENT_DONE_STOP_IT = false;

	public const AGENT_CONTINUE = true;

	public static function doRun(): bool
	{
		$continue = (new ApproveCustomPermsToExistRole())->execute();

		if ($continue)
		{
			return self::AGENT_CONTINUE;
		}
		\CCrmRole::ClearCache();
		PermissionsManager::clearCache();

		return self::AGENT_DONE_STOP_IT;
	}
}
