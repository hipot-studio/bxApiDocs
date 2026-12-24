<?php

namespace Bitrix\Location\Controller\ActionFilter;

use Bitrix\Main\Engine\ActionFilter\Authentication;
use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;

final class WritePreFilters
{
	/**
	 * Returns new instances of the pre-filters shared by the write actions of the module controllers.
	 *
	 * @return Base[]
	 */
	public static function create(): array
	{
		return [
			new Authentication(),
			new HttpMethod([HttpMethod::METHOD_POST]),
			new Csrf(),
			new CheckWritePermission(),
		];
	}
}
