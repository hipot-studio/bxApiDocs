<?php

declare(strict_types = 1);

namespace Bitrix\SalesCenter\Controller\Engine\ActionFilter;

use Bitrix\SalesCenter\Integration\SaleManager;

class CheckPageWritePermission extends CheckWritePermission
{
	protected function hasPermission(): bool
	{
		return SaleManager::getInstance()->isManagerAccess();
	}
}
