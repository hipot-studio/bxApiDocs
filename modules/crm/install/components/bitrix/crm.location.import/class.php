<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Location\Import\ImportBootstrapProvider;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sale\Location\Admin\LocationHelper;

Loc::loadMessages(__FILE__);

class CBitrixCrmLocationImportComponent extends CBitrixComponent
{
	public function executeComponent(): void
	{
		$error = null;
		if (!Loader::includeModule('crm'))
		{
			$error = Loc::getMessage('CRM_LOCATION_IMPORT_CRM_MODULE_MISSING');
		}
		elseif (!Loader::includeModule('sale'))
		{
			$error = Loc::getMessage('CRM_LOCATION_IMPORT_SALE_MODULE_MISSING');
		}
		elseif (!Container::getInstance()->getUserPermissions()->isCrmAdmin())
		{
			$error = Loc::getMessage('CRM_LOCATION_IMPORT_PERMISSION_DENIED');
		}
		elseif (!LocationHelper::checkLocationEnabled())
		{
			$error = Loc::getMessage('CRM_LOCATION_IMPORT_LOCATION_PRO_UNAVAILABLE');
		}

		if ($error !== null)
		{
			$this->arResult['ERROR'] = $error;
		}
		else
		{
			$this->arResult['BOOTSTRAP'] = (new ImportBootstrapProvider())->get();
		}

		$this->includeComponentTemplate();
	}
}
