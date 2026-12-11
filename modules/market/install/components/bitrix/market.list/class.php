<?php

use Bitrix\Main\Context;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Engine\Response\AjaxJson;
use Bitrix\Main\Loader;
use Bitrix\Main\ObjectException;
use Bitrix\Main\Type\Date;
use Bitrix\Market\AppFavoritesTable;
use Bitrix\Market\Application\ApplicationLimit;
use Bitrix\Market\History;
use Bitrix\Market\Internal\Enum\InstalledApplicationGroup;
use Bitrix\Market\ListTemplates\BaseTemplate;
use Bitrix\Market\ListTemplates\Category;
use Bitrix\Market\ListTemplates\Collection;
use Bitrix\Market\ListTemplates\Favorites;
use Bitrix\Market\ListTemplates\Installed;
use Bitrix\Market\ListTemplates\Search;
use Bitrix\Market\Loadable;
use Bitrix\Market\Toolbar;

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true) {
	die();
}

Loader::includeModule('market');

class MarketList extends CBitrixComponent implements Controllerable, Loadable
{
	public function executeComponent()
	{
		$this->arParams['HISTORY'] = History::getFirstPageInfo('list');

		$this->prepareResult();

		$marketAction = $this->arResult['ADDITIONAL_MARKET_ACTION'] ?? '';
		$searchAction = $this->arResult['ADDITIONAL_SEARCH_ACTION'] ?? '';
		$this->arResult = array_merge($this->arResult, Toolbar::getInfo($marketAction, $searchAction));

		$this->includeComponentTemplate();
	}

	private function prepareResult()
	{
		$this->arParams['COMPONENT_NAME'] = 'bitrix:market.list';

		$this->arResult['APPS'] = [];
		$applicationLimit = (new ApplicationLimit())->getProjection();

		$template = $this->getTemplateClass($this->arParams);
		if ($template instanceof Installed) {
			$template->enableToolbarInfo();
		}

		if ($template instanceof BaseTemplate) {
			$template->setResult();
			$this->arResult = $template->getInfo();
			$this->prepareApps($this->arParams);
		}

		$this->arResult['VIBE_PLUS_APPLICATION_LIMIT'] = $applicationLimit;
		$this->appendApplicationLimitStatus($applicationLimit);
	}

	private function appendApplicationLimitStatus(array $applicationLimit): void
	{
		if (($this->arParams['IS_INSTALLED'] ?? null) !== 'Y')
		{
			return;
		}

		$status = ApplicationLimit::getUiStatus($applicationLimit);
		if ($status !== null)
		{
			$this->arResult['APPLICATION_LIMIT_STATUS'] = $status;
		}
	}

	public function getAjaxData($params): array
	{
		$this->arParams = array_merge($this->arParams, $params);

		$this->prepareResult();

		return [
			'params' => $this->arParams,
			'result' => $this->arResult,
		];
	}

	private function getTemplateClass($params): ?BaseTemplate
	{
		$template = null;

		$isCollectionId = isset($params['COLLECTION']) && (int)$params['COLLECTION'] > 0;
		$isCollectionCode = !empty($params['COLLECTION_CODE']);
		if (is_string($params['COLLECTION']) && preg_match("/^[a-z][a-z_0-9]+$/", $params['COLLECTION'])) {
			$isCollectionCode = true;
			$params['COLLECTION_CODE'] = $params['COLLECTION'];
		}

		$rp = $params['REQUEST'] ?? [];
		if (isset($params['IS_FAVORITES']) && $params['IS_FAVORITES'] == 'Y') {
			$template = new Favorites($rp);
		}
		elseif (isset($params['IS_INSTALLED']) && $params['IS_INSTALLED'] == 'Y') {
			$template = new Installed($rp);
		}
		elseif (isset($params['IS_SEARCH']) && $params['IS_SEARCH'] == 'Y') {
			$template = new Search($rp);
		}
		elseif ($isCollectionId || $isCollectionCode) {
			$template = new Collection($rp);
			if ($isCollectionId) {
				$template->setCollectionId((int)$params['COLLECTION']);
			}
			else {
				$template->setCollectionCode($params['COLLECTION_CODE']);
			}
		}
		elseif (isset($params['CATEGORY']) && !empty($params['CATEGORY'])) {
			$template = new Category($rp);
			$template->setCategoryCode($params['CATEGORY']);
		}

		return $template;
	}

	private function prepareApps($params)
	{
		if (!is_array($this->arResult['APPS'] ?? null))
		{
			return;
		}

		$priceProvider = new \Bitrix\Market\Public\Provider\ApplicationPricePolicyProvider();
		$favoriteApps = AppFavoritesTable::getUserFavorites();
		$culture = Context::getCurrent()->getCulture();
		$groups = isset($this->arResult['groups']) ? array_keys($this->arResult['groups']) : [null];
		foreach ($groups as $group)
		{
			$apps = $group === null ? $this->arResult['APPS'] : $this->arResult['groups'][$group]['apps'];
			foreach ($apps as $key => $app)
			{
				$apps[$key] = $this->prepareApp($app, $group, $priceProvider, $favoriteApps, $culture);
			}
			if ($group === null)
			{
				$this->arResult['APPS'] = $apps;
			}
			else
			{
				$this->arResult['groups'][$group]['apps'] = $apps;
			}
		}
	}

	private function prepareApp(
		array $app, ?string $group,
		\Bitrix\Market\Public\Provider\ApplicationPricePolicyProvider $priceProvider,
		array $favoriteApps, $culture,
	): array
	{
		$app['IS_FAVORITE'] = in_array($app['CODE'], $favoriteApps) ? 'Y' : 'N';
		$app = $priceProvider->projectApplication($app, $group);
		if (is_array($app['LABELS'] ?? null))
		{
			foreach ($app['LABELS'] as $key => $label)
			{
				if (isset($label['PREMIUM_UNTIL']))
				{
					try
					{
						$date = new Date($label['PREMIUM_UNTIL'], 'd.m.Y');
						$app['LABELS'][$key]['PREMIUM_UNTIL_FORMAT'] = $date->format($culture->getShortDateFormat());
					}
					catch (ObjectException $e) {}
				}
			}
		}

		return $app;
	}
	public function configureActions(): array
	{
		return [];
	}

	public function filterAppsAction($params, $filter, $order, $page, $group = null): AjaxJson
	{
		$template = $this->getTemplateClass($params);
		if ($group !== null)
		{
			if (
				!$template instanceof Installed
				|| !in_array($group, InstalledApplicationGroup::values(), true)
				|| filter_var($page, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
			)
			{
				return AjaxJson::createError();
			}
			$template->setGroup($group);
		}
		if ($template instanceof BaseTemplate) {
			$template->setFilter($filter);
			$template->setOrder($order);
			$template->setPage((int)$page);
			$template->setResult(true);
			$this->arResult = $template->getInfo();
			$this->prepareApps($params);

			if (isset($this->arResult['groups']))
			{
				return AjaxJson::createSuccess([
					'groups' => $this->arResult['groups'],
					'apps_count' => (int)$this->arResult['CURRENT_APPS_CNT'],
				]);
			}

			return AjaxJson::createSuccess([
				'apps' => $this->arResult['APPS'],
				'pages' => $this->arResult['PAGES'],
				'cur_page' => $this->arResult['CUR_PAGE'],
				'apps_count' => (int)$this->arResult['CURRENT_APPS_CNT'],
			]);
		}

		return AjaxJson::createError();
	}
}
