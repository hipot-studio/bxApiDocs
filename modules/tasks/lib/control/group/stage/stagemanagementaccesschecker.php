<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Stage;

use Bitrix\Main\Loader;
use Bitrix\Tasks\Control\Group\StageBoardContext;
use Bitrix\Tasks\Integration\Bitrix24\User as Bitrix24User;
use Bitrix\Tasks\Util\User;

class StageManagementAccessChecker
{
	public function canManage(int $userId, StageBoardContext $context): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if ($context->isPersonal())
		{
			return $context->ownerId === $userId;
		}

		if ($this->isPortalAdmin($userId))
		{
			return true;
		}

		if ($context->groupId <= 0 || !Loader::includeModule('socialnetwork'))
		{
			return false;
		}

		return in_array(
			$this->getGroupRole($userId, $context->groupId),
			[SONET_ROLES_OWNER, SONET_ROLES_MODERATOR],
			true,
		);
	}

	protected function isPortalAdmin(int $userId): bool
	{
		return User::isAdmin($userId) || Bitrix24User::isAdmin($userId);
	}

	protected function getGroupRole(int $userId, int $groupId): string|false
	{
		return \CSocNetUserToGroup::GetUserRole($userId, $groupId);
	}
}
