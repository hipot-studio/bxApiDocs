<?php

declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Infrastructure\Component\Tax\VatGrid;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\UI\Buttons\AirButtonStyle;
use Bitrix\UI\Buttons\Button;
use Bitrix\UI\Buttons\Icon;
use Bitrix\UI\Buttons\JsCode;
use Bitrix\UI\Buttons\SettingsButton;
use Bitrix\UI\Toolbar\ButtonLocation;
use Bitrix\UI\Toolbar\Facade\Toolbar;

final class CrmSettingsTaxGridComponent extends CBitrixComponent
{
	public function executeComponent(): void
	{
		Loc::loadMessages(__FILE__);

		if (
			!Loader::includeModule('crm')
			|| !Loader::includeModule('catalog')
			|| !Loader::includeModule('sale')
			|| !Loader::includeModule('currency')
		)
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

		$this->prepareResult();
		$this->prepareToolbar();
		$this->includeComponentTemplate();
	}

	private function prepareToolbar(): void
	{
		$addUrl = Container::getInstance()->getRouter()->getTaxEditUrl();
		if ($addUrl === null)
		{
			return;
		}

		Toolbar::addButton(
			new Button([
				'text' => Loc::getMessage('CRM_TAX_GRID_ADD'),
				'link' => $addUrl->getUri(),
				'icon' => Icon::ADD,
				'style' => AirButtonStyle::FILLED_SUCCESS,
				'air' => true,
			]),
			ButtonLocation::AFTER_TITLE,
		);

		$settingsButton = new SettingsButton([
			'menu' => [
				'id' => 'crm-tax-grid-toolbar-settings-menu',
				'items' => [
					[
						'text' => Loc::getMessage('CRM_TAX_GRID_TAX_TYPE'),
						'items' => [
							[
								'text' => Loc::getMessage('CRM_TAX_GRID_VAT'),
								'attrs' => ['aria-current' => CCrmTax::isVatMode() ? 'true' : 'false'],
								'className' => CCrmTax::isVatMode()
									? 'menu-popup-item-accept'
									: 'menu-popup-item-none',
								'onclick' => new JsCode('BX.Crm.TaxGridScreen.setMode("vat")'),
							],
							[
								'text' => Loc::getMessage('CRM_TAX_GRID_DOCUMENT'),
								'attrs' => ['aria-current' => CCrmTax::isVatMode() ? 'false' : 'true'],
								'className' => CCrmTax::isVatMode()
									? 'menu-popup-item-none'
									: 'menu-popup-item-accept',
								'onclick' => new JsCode('BX.Crm.TaxGridScreen.setMode("document")'),
							],
						],
					],
				],
				'subMenuOptions' => [
					'className' => 'crm-tax-grid-type-submenu',
				],
				'offsetLeft' => 12,
				'closeByEsc' => true,
				'angle' => true,
			],
		]);
		$settingsButton->addAttribute('title', Loc::getMessage('CRM_TAX_GRID_TAX_TYPE'));
		Toolbar::addButton($settingsButton, ButtonLocation::RIGHT);
	}

	private function prepareResult(): void
	{
		$this->arResult['IS_VAT_MODE'] = CCrmTax::isVatMode();
		$this->arResult['GRID_ID'] = VatGrid::GRID_ID;
		$this->arResult['PRODUCT_ROW_TAX_UNIFORM'] = COption::GetOptionString('crm', 'product_row_tax_uniform', 'Y');
	}
}
