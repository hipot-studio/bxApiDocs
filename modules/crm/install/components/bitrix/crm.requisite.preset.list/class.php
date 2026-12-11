<?php

declare(strict_types=1);

use Bitrix\Crm\Component\Base;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Infrastructure\Component\RequisitePreset\Grid\PresetGrid;
use Bitrix\Crm\V2\Public\Provider\RequisitePreset\PresetProvider;
use Bitrix\Main\Grid\Component\ComponentParams;
use Bitrix\Main\Grid\Settings;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;
use Bitrix\UI\Buttons\CreateButton;
use Bitrix\UI\Buttons\JsCode;
use Bitrix\UI\Buttons\SettingsButton;
use Bitrix\UI\Toolbar\ButtonLocation;
use Bitrix\UI\Toolbar\Facade\Toolbar;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

if (!Loader::includeModule('crm'))
{
	return;
}

Loc::loadMessages(__FILE__);

class CrmRequisitePresetListComponent extends Base
{
	public function executeComponent(): void
	{
		global $APPLICATION;

		$this->init();
		if (!Container::getInstance()->getUserPermissions()->isCrmAdmin())
		{
			\ShowError((string)Loc::getMessage('CRM_REQUISITE_PRESET_LIST_ACCESS_DENIED'));

			return;
		}

		Toolbar::deleteFavoriteStar();
		$APPLICATION->SetTitle((string)Loc::getMessage('CRM_REQUISITE_PRESET_LIST_TITLE'));

		$provider = $this->getPresetProvider((int)Container::getInstance()->getContext()->getUserId());
		$count = $provider->getCount();
		$context = $provider->getListContext();
		if (!$count->isSuccess() || !$context->isSuccess())
		{
			\ShowError((string)Loc::getMessage('CRM_REQUISITE_PRESET_LIST_LOAD_ERROR'));

			return;
		}

		$grid = new PresetGrid(new Settings(['ID' => PresetGrid::ID]));
		$grid->initPagination((int)$count->getData()['count']);
		$grid->processRequest();
		$pagination = $grid->getPagination();
		if (!in_array($pagination->getPageSize(), [5, 10, 20, 50, 100], true))
		{
			$pagination->setPageSize(20);
		}
		$pagination->setCurrentPage(min(
			max(1, $pagination->getCurrentPage()),
			max(1, $pagination->getPageCount()),
		));
		$page = $provider->getPage(
			$grid->getOrmOrder(),
			$pagination->getOffset(),
			$pagination->getLimit(),
		);
		if (!$page->isSuccess())
		{
			\ShowError((string)Loc::getMessage('CRM_REQUISITE_PRESET_LIST_LOAD_ERROR'));

			return;
		}
		$grid->setRawRows($page->getData()['rows']);
		$this->arResult['grid'] = ComponentParams::get($grid, [
			'AJAX_MODE' => 'Y',
			'SORT' => array_map('strtolower', $grid->getOrmOrder()),
			'USE_CHECKBOX_LIST_FOR_SETTINGS_POPUP' => \Bitrix\Main\ModuleManager::isModuleInstalled('ui'),
		]);
		$this->arResult['BOOTSTRAP'] = [
			'gridId' => PresetGrid::ID,
			'countryNotice' => $context->getData()['countryNotice'],
		];
		$this->arResult['TOOLBAR_BUTTONS'] = $this->getToolbarButtons(PresetGrid::ID);
		$this->includeComponentTemplate();
	}

	protected function getPresetProvider(int $userId): PresetProvider
	{
		return new PresetProvider($userId);
	}

	private function getToolbarButtons(string $gridId): array
	{
		$instance = 'BX.Crm.RequisitePresetList.get(' . Json::encode($gridId) . ')';
		$unusedFieldsUrl = Container::getInstance()->getRouter()->getRequisitePresetUnusedFieldsUrl();

		return [
			[
				'button' => new CreateButton([
					'text' => (string)Loc::getMessage('CRM_REQUISITE_PRESET_LIST_ADD'),
					'onclick' => new JsCode($instance . '.add()'),
					'dataset' => ['testid' => 'crm-config-preset-list-add-btn'],
				]),
				'location' => ButtonLocation::AFTER_TITLE,
			],
			[
				'button' => new SettingsButton([
					'menu' => [
						'items' => [[
							'text' => (string)Loc::getMessage('CRM_REQUISITE_PRESET_LIST_UNUSED_FIELDS'),
							'href' => $unusedFieldsUrl?->getUri() ?? '',
							'dataset' => ['testid' => 'crm-config-preset-list-ufields-btn'],
						]],
					],
				]),
				'location' => ButtonLocation::RIGHT,
			],
		];
	}

}
