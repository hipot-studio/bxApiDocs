<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Infrastructure\Component\ProductProperty\Grid\ProductPropertyGrid;
use Bitrix\Main\Grid\Settings;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\UI\Buttons\CreateButton;
use Bitrix\UI\Buttons\Tag;

Loc::loadMessages(__FILE__);

final class CrmProductPropsGridComponent extends CBitrixComponent
{
	public function executeComponent(): void
	{
		if (
			!Loader::includeModule('crm')
			|| !Loader::includeModule('currency')
			|| !Loader::includeModule('catalog')
			|| !Loader::includeModule('sale')
			|| !Loader::includeModule('iblock')
		)
		{
			ShowError(Loc::getMessage('CRM_PRODUCT_PROPERTY_GRID_MODULE_NOT_INSTALLED'));

			return;
		}
		$userId = Container::getInstance()->getContext()->getUserId();
		$isCrmAdmin = $userId > 0
			&& Container::getInstance()->getUserPermissions($userId)->isCrmAdmin()
		;
		if (
			$userId <= 0
			|| !$isCrmAdmin
			|| !AccessController::getInstance($userId)->check(ActionDictionary::ACTION_CATALOG_READ)
		)
		{
			ShowError(Loc::getMessage('CRM_PRODUCT_PROPERTY_GRID_PERMISSION_DENIED'));

			return;
		}
		$iblockId = (int)\CCrmCatalog::GetDefaultID();
		if ($iblockId <= 0)
		{
			ShowError(Loc::getMessage('CRM_PRODUCT_PROPERTY_GRID_PERMISSION_DENIED'));

			return;
		}

		Container::getInstance()->getLocalization()->loadMessages();

		$editUrl = Container::getInstance()->getRouter()->getProductPropertyEditUrl()
			?? throw new \LogicException('Product property edit URL is unavailable.')
		;
		$addUrl = $editUrl->getUri();
		$editUrlTemplate = $addUrl . (str_contains($addUrl, '?') ? '&' : '?') . 'prop_id=#prop_id#';

		$columnNames = [];
		foreach (['ID', 'NAME', 'PROPERTY_TYPE', 'SORT', 'ACTIVE', 'IS_REQUIRED', 'MULTIPLE', 'FILTRABLE', 'XML_ID'] as $id)
		{
			$columnNames[$id] = (string)Loc::getMessage('CRM_PRODUCT_PROPERTY_GRID_COLUMN_' . $id);
		}
		$typeNames = [];
		foreach (['S', 'N', 'L', 'F', 'G', 'E'] as $type)
		{
			$typeNames[$type] = (string)Loc::getMessage('CRM_PRODUCT_PROPERTY_GRID_TYPE_' . $type);
		}
		foreach (\CCrmProductPropsHelper::GetPropsTypesByOperations(false, 'edit') as $userType)
		{
			$typeNames[$userType['PROPERTY_TYPE'] . ':' . $userType['USER_TYPE']] = $userType['DESCRIPTION'];
		}

		$grid = new ProductPropertyGrid(
			new Settings(['ID' => ProductPropertyGrid::GRID_ID]),
			$iblockId,
			$editUrlTemplate,
			$columnNames,
			$typeNames,
			(string)Loc::getMessage('CRM_COMMON_ACTION_EDIT'),
			(string)Loc::getMessage('CRM_COMMON_ACTION_DELETE'),
		);
		$grid->processRequest();
		$grid->getPagination()->setPageSize(ProductPropertyGrid::PAGE_SIZE);
		$this->arResult = $grid->getComponentParams([
			'FILTER_ID' => ProductPropertyGrid::GRID_ID,
		]);
		$this->arResult['FILTER_PARAMS'] = $grid->getFilterParams();
		$this->arResult['GRID_ID'] = ProductPropertyGrid::GRID_ID;
		$this->arResult['SCOPE_COUNT'] = $grid->getScopeCount();
		$this->arResult['ADD_URL'] = $addUrl;
		$this->arResult['CLIENT_FILTER'] = $grid->getClientFilter();
		$this->arResult['TOOLBAR_BUTTONS'] = [new CreateButton([
			'tag' => Tag::LINK,
			'link' => $addUrl,
			'text' => (string)Loc::getMessage('CRM_PRODUCT_PROPERTY_GRID_ADD'),
			'dataset' => ['role' => 'crm-product-property-grid-add'],
		])];

		$this->includeComponentTemplate();
	}
}
