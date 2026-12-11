<?php

namespace Bitrix\Crm\Service\UserPermissions;

use Bitrix\Crm\Feature\BitrixGptPermissions;
use Bitrix\Crm\Security\EntityPermission\ApproveCustomPermsToExistRole;
use Bitrix\Crm\Security\Role\Manage\Entity\BitrixGpt as BitrixGptEntity;
use Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt\AssessCall;
use Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt\Base as BitrixGptPermission;
use Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt\CreateActivity;
use Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt\FillFields;
use Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt\Summarize;
use Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt\Transcribe;
use Bitrix\Crm\Security\Role\PermissionsManager;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Main\Config\Feature;

/**
 * @internal
 * Do not use directly, only through \Bitrix\Crm\Service\Container::getInstance()->getUserPermissions()->bitrixGpt()
 */
class BitrixGpt
{
	public function __construct(
		private readonly PermissionsManager $permissionsManager,
		private readonly Admin $admin,
	)
	{
	}

	/**
	 * Checks the user's permission to run a BitrixGPT scenario.
	 *
	 * @param string $permissionCode
	 * @return bool
	 */
	public function canRun(string $permissionCode): bool
	{
		if (!Feature::isEnabled(BitrixGptPermissions::class) || $this->admin->isCrmAdmin())
		{
			return true;
		}

		$permission = $this->getPermission($permissionCode);
		if ($permission && (new ApproveCustomPermsToExistRole())->hasWaitingPermission($permission))
		{
			return true;
		}

		return $this->permissionsManager->hasPermissionLevel(
			BitrixGptEntity::ENTITY_CODE,
			$permissionCode,
			UserPermissions::PERMISSION_ALL,
		);
	}

	private function getPermission(string $permissionCode): ?BitrixGptPermission
	{
		$permissionClasses = [
			Transcribe::class,
			Summarize::class,
			FillFields::class,
			AssessCall::class,
			CreateActivity::class,
		];
		foreach ($permissionClasses as $permissionClass)
		{
			$permission = new $permissionClass();
			if ($permission->code() === $permissionCode)
			{
				return $permission;
			}
		}

		return null;
	}
}
