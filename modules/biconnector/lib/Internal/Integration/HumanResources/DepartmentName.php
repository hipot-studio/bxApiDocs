<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Integration\HumanResources;

use Bitrix\HumanResources\Public\Service\Container;
use Bitrix\Main\Loader;

final class DepartmentName
{
	public static function get(int $id): ?string
	{
		if (!Loader::includeModule('humanresources'))
		{
			return null;
		}

		return Container::getNodeService()->getById($id)?->name;
	}
}
