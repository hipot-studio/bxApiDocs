<?php

declare(strict_types=1);

namespace Bitrix\Disk\Integration\Socialnetwork;

use Bitrix\Socialnetwork\V2\Public\ProjectRoleAccessCode;

final class ProjectAccessCode
{
	public static function isCustomRole(string $code): bool
	{
		return self::customRoleId($code) !== null;
	}

	public static function customRoleId(string $code): ?int
	{
		if (!class_exists(ProjectRoleAccessCode::class))
		{
			return null;
		}

		return ProjectRoleAccessCode::tryFromString($code)?->roleId();
	}
}
