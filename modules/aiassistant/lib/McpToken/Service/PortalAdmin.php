<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpToken\Service;

use Bitrix\Main\Loader;

/**
 * "Is this user an administrator of the portal" for an arbitrary user id - the token surfaces
 * need it for users other than the current one (revoking someone else's token, the admin list).
 */
class PortalAdmin
{
	public static function isAdmin(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if (Loader::includeModule('bitrix24'))
		{
			return \CBitrix24::isPortalAdmin($userId);
		}

		return in_array(1, \CUser::GetUserGroup($userId), false);
	}
}
