<?php

use Bitrix\Intranet\License\Widget\Content\VibeBalance;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Vibecodeconnector\Public\Service\AiLimits\AiLimitsAccessService;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class IntranetLicenseWidgetComponent extends \CBitrixComponent
{
	public function executeComponent(): void
	{
		if (Loader::includeModule('extranet') && \CExtranet::IsExtranetSite())
		{
			return;
		}

		$this->arResult['skeleton'] = $this->getSkeleton();

		global $APPLICATION;
		$APPLICATION->SetPageProperty('HeaderClass', 'intranet-header--with-controls');
		$this->includeComponentTemplate();
	}

	private function getSkeleton(): array
	{
		$items = [];

		if (Application::getInstance()->getLicense()->isTimeBound() || Application::getInstance()->getLicense()->isDemo())
		{
			$items[] = ['type' => 'item', 'height' => 55, 'lines' => 2, 'action' => 'button'];
		}

		$subscription = [];
		$access = Loader::includeModule('vibecodeconnector') ? new AiLimitsAccessService() : null;
		$limitsAvailable = $access?->isCompanyEnabled();
		if (Loader::includeModule('rest') && \Bitrix\Rest\Marketplace\Client::isSubscriptionAccess())
		{
			$market = ['type' => 'item', 'height' => 34, 'lines' => 2, 'action' => 'button'];
			if ($limitsAvailable)
			{
				$subscription[] = $market;
			}
			else
			{
				$items[] = $market;
			}
		}
		if ($limitsAvailable)
		{
			$subscription[] = ['type' => 'item', 'height' => 28];
		}
		$vibeBalance = (new VibeBalance())->getConfiguration(true);
		$this->arResult['vibeBalance'] = $vibeBalance;
		if (
			($vibeBalance['isAvailable'] ?? false) === true
			&& (
				(($vibeBalance['balanceState'] ?? null) === 'available' && ($vibeBalance['balance'] ?? null) !== null)
				|| (($vibeBalance['balanceState'] ?? null) === 'unavailable' && !empty($vibeBalance['dashboardUrl']))
			)
		)
		{
			$subscription[] = ['type' => 'item', 'height' => 31, 'lines' => 2, 'action' => 'button'];
		}
		if ($access?->isPersonalEnabled())
		{
			$subscription[] = ['type' => 'item', 'height' => 28];
		}
		if ($subscription !== [])
		{
			$items[] = ['type' => 'group', 'items' => $subscription];
		}

		if (ModuleManager::isModuleInstalled('baas'))
		{
			$items[] = ['type' => 'item', 'height' => 34, 'lines' => 2, 'action' => 'button'];
		}
		$items[] = ['type' => 'item', 'height' => 34, 'lines' => 2, 'action' => 'button'];
		$items[] = ['type' => 'item', 'height' => 26];
		$tools = [['type' => 'item', 'height' => 19]];
		if (Loader::includeModule('voximplant'))
		{
			$tools[] = ['type' => 'item', 'height' => 19];
		}
		$items[] = ['type' => 'columns', 'items' => $tools];

		return [
			'header' => false,
			'footer' => Application::getInstance()->getLicense()->getPartnerId() > 0 ? false : ['count' => 1],
			'items' => $items,
		];
	}
}
