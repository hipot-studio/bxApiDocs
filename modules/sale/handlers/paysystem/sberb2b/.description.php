<?php

use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sale\PaySystem;
use Bitrix\Sale\PaySystem\SberB2b\FeatureFlag;

$isAvailable = PaySystem\Manager::HANDLER_AVAILABLE_TRUE;

if (!Feature::isEnabled(FeatureFlag::class))
{
	$isAvailable = PaySystem\Manager::HANDLER_AVAILABLE_FALSE;
}

$licensePrefix = Loader::includeModule('bitrix24') ? \CBitrix24::getLicensePrefix() : '';
$portalZone = Application::getInstance()->getLicense()->getRegion();

if (Loader::includeModule('bitrix24'))
{
	if ($licensePrefix !== 'ru')
	{
		$isAvailable = PaySystem\Manager::HANDLER_AVAILABLE_FALSE;
	}
}
elseif (!Loader::includeModule('crm') || $portalZone !== 'ru')
{
	$isAvailable = PaySystem\Manager::HANDLER_AVAILABLE_FALSE;
}

$data = [
	'NAME' => Loc::getMessage('SALE_HPS_SBERB2B_NAME'),
	'DESCRIPTION' => Loc::getMessage('SALE_HPS_SBERB2B_DESCRIPTION_MAIN'),
	'PUBLIC_DESCRIPTION' => Loc::getMessage('SALE_HPS_SBERB2B_DESCRIPTION_PUBLIC'),
	'SORT' => 1600,
	'IS_AVAILABLE' => $isAvailable,
	'CODES' => [],
];
