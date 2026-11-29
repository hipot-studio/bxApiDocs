<?php

namespace Bitrix\BIConnector\Access\Superset;

use Bitrix\BIConnector\Access\Model\UserAccessItem;

final class CompanyStructureFullAccessPolicy
{
	public static function forUser(int $userId): bool
	{
		return $userId > 0 && UserAccessItem::createFromId($userId)->isAdmin();
	}
}
