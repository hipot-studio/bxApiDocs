<?php

declare(strict_types=1);

use Bitrix\Main\Localization\Loc;
use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\CompanyUsage;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

final class VibecodeconnectorAiLimitsUsageComponent extends CBitrixComponent
{
	public function executeComponent(): void
	{
		global $APPLICATION;

		$windowId = $this->arParams['~WINDOW_ID'] ?? $this->arParams['WINDOW_ID'] ?? null;
		if (!is_string($windowId) || !in_array($windowId, ['day', 'week', 'month'], true))
		{
			return;
		}
		$title = match ($windowId)
		{
			'day' => Loc::getMessage('VIBECODECONNECTOR_AI_LIMITS_USAGE_TITLE_DAY'),
			'week' => Loc::getMessage('VIBECODECONNECTOR_AI_LIMITS_USAGE_TITLE_WEEK'),
			'month' => Loc::getMessage('VIBECODECONNECTOR_AI_LIMITS_USAGE_TITLE_MONTH'),
		};
		$APPLICATION->SetTitle($title);
		$APPLICATION->SetPageProperty('BodyClass', trim(
			$APPLICATION->GetPageProperty('BodyClass') . ' vibecodeconnector-ai-limits-usage-page no-page-header',
		));
		$this->arResult['WINDOW_ID'] = $windowId;
		$initialUsage = $this->arParams['~INITIAL_USAGE'] ?? $this->arParams['INITIAL_USAGE'] ?? null;
		$this->arResult['INITIAL_USAGE'] = is_array($initialUsage) && ($initialUsage['windowId'] ?? null) === $windowId
			? $initialUsage : CompanyUsage::unavailable($windowId)->toArray();
		$this->includeComponentTemplate();
	}
}
