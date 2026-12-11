<?php

namespace Bitrix\Crm\Service\Router\PageValidator;

use Bitrix\Crm\Service\Router\Contract\PageValidator;
use Bitrix\Crm\V2\Internal\Integration\Sale\Location\LocationDetailsGateway;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

final class LocationProValidator implements PageValidator
{
	public function isAvailable(): bool
	{
		return !Loader::includeModule('sale') || (new LocationDetailsGateway())->isAvailable();
	}

	public function showError(): void
	{
		Loc::loadMessages(__FILE__);
		ShowError(Loc::getMessage('CRM_LOCATION_LIST_UNAVAILABLE'));
	}
}
