<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Access\ProductRow;

use Bitrix\Crm\Service\Container;

final class ProductRowListAccess
{
	public function canRead(int $userId): bool
	{
		return $userId > 0 && Container::getInstance()->getUserPermissions($userId)->isAdmin();
	}
}
