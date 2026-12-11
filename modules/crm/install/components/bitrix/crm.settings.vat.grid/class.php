<?php

declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Router\Page\Tax\TaxUrlProvider;
use Bitrix\Crm\V2\Infrastructure\Component\Tax\VatGrid;
use Bitrix\Main\Grid\Settings;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;

final class CrmSettingsVatGridComponent extends CBitrixComponent
{
	public function executeComponent(): void
	{
		Loc::loadMessages(__FILE__);

		if (!Loader::includeModule('crm') || !Loader::includeModule('catalog'))
		{
			ShowError(Loc::getMessage('CRM_MODULE_NOT_INSTALLED'));

			return;
		}

		if (
			!Container::getInstance()->getUserPermissions()->isCrmAdmin()
			|| !AccessController::getCurrent()->check(ActionDictionary::ACTION_VAT_EDIT)
		)
		{
			ShowError(Loc::getMessage('CRM_PERMISSION_DENIED'));

			return;
		}

		$this->arParams = TaxUrlProvider::withDefaults($this->arParams, 'VAT');
		$listUrl = $this->arParams['PATH_TO_VAT_LIST'];
		if ($listUrl === '')
		{
			ShowError(Loc::getMessage('CRM_PERMISSION_DENIED'));

			return;
		}

		$grid = new VatGrid(
			new Settings(['ID' => VatGrid::GRID_ID]),
			$listUrl,
			(string)Loc::getMessage('CRM_VAT_EMPTY'),
			[
				'ID' => (string)Loc::getMessage('CRM_COLUMN_ID'),
				'NAME' => (string)Loc::getMessage('CRM_COLUMN_NAME'),
				'RATE' => (string)Loc::getMessage('CRM_COLUMN_RATE'),
				'ACTIVE' => (string)Loc::getMessage('CRM_COLUMN_ACTIVE'),
				'C_SORT' => (string)Loc::getMessage('CRM_COLUMN_C_SORT'),
			],
		);
		$grid->processRequest();
		$this->arResult = $grid->getComponentParams([
			'gridId' => VatGrid::GRID_ID,
			'editUrlTemplate' => $this->arParams['PATH_TO_VAT_EDIT'],
			'USE_CHECKBOX_LIST_FOR_SETTINGS_POPUP' => ModuleManager::isModuleInstalled('ui'),
		]);

		$this->includeComponentTemplate();
	}
}
