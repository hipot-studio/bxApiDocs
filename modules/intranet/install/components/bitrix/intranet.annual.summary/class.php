<?php

use Bitrix\Intranet\Portal;
use Bitrix\Intranet\Public\Service\AnnualSummary\CardSharing;
use Bitrix\Main\AccessDeniedException;

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
{
	die();
}

class AnnualSummaryComponent extends \CBitrixComponent
{
	public function onPrepareComponentParams($arParams)
	{
		$sharing = new CardSharing();
		try
		{
			$code = $arParams['SHORT_CODE'] ?? null;
			if ($code !== null)
			{
				return is_string($code) ? ['WEB_SHARED' => $sharing->getPublishedByShortCode($code)->toArray()] : [];
			}

			$signedUserId = $arParams['SIGNED_USER_ID'] ?? null;
			$signedType = $arParams['SIGNED_TYPE'] ?? null;
			if (!is_string($signedUserId) || !is_string($signedType))
			{
				return [];
			}

			return ['WEB_SHARED' => $sharing->getPublished($signedUserId, $signedType)->toArray()];
		}
		catch (AccessDeniedException)
		{
			return [];
		}
	}

	public function executeComponent(): void
	{
		if (!isset($this->arParams['WEB_SHARED']))
		{
			return;
		}

		$shared = $this->arParams['WEB_SHARED'];
		$this->arResult = [
			'WEB_SHARED' => $shared,
			'SITE_NAME' => Portal::getInstance()->getSettings()->getTitle(),
			'FEATURE_TITLE' => $shared['title'] ?? '',
			'FEATURE_DESCRIPTION' => $shared['description'] ?? '',
		];
		$this->includeComponentTemplate();
	}
}
