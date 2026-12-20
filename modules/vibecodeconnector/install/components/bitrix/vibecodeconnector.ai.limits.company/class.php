<?php

declare(strict_types=1);

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\UI\Buttons\AirButtonStyle;
use Bitrix\UI\Buttons\Button;
use Bitrix\UI\Buttons\JsCode;
use Bitrix\UI\Toolbar\Facade\Toolbar;
use Bitrix\Vibecodeconnector\Public\Service\EmbedScreenAvailability;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

final class VibecodeconnectorAiLimitsCompanyComponent extends CBitrixComponent
{
	public function executeComponent(): void
	{
		global $APPLICATION;

		$view = $this->arParams['~VIEW'] ?? null;
		if (!is_array($view) || ($view['scope'] ?? null) !== 'company')
		{
			return;
		}

		$APPLICATION->SetPageProperty('BodyClass', trim(
			$APPLICATION->GetPageProperty('BodyClass') . ' vibecodeconnector-ai-limits-company-page',
		));
		$this->arResult['VIEW'] = $view;
		$APPLICATION->SetTitle(Loc::getMessage('VIBECODECONNECTOR_AI_LIMITS_COMPANY_PAGE_TITLE'));
		$this->prepareToolbar($view);
		$this->includeComponentTemplate();
	}

	private function prepareToolbar(array $view): void
	{
		Toolbar::deleteFavoriteStar();

		if (
			($view['ui']['eligible'] ?? false) !== true
			|| ($view['ui']['isAdmin'] ?? false) !== true
			|| !(new EmbedScreenAvailability())->isCoworkAdminAvailable((int)CurrentUser::get()->getId())
		)
		{
			return;
		}

		Toolbar::addButton(new Button([
			'text' => Loc::getMessage('VIBECODECONNECTOR_AI_LIMITS_COMPANY_EMPLOYEE_SUBSCRIPTIONS'),
			'style' => AirButtonStyle::OUTLINE,
			'click' => new JsCode(
				'BX.PageObject.getRootWindow().BX.Runtime.loadExtension("vibecodeconnector.cowork-admin")'
				. '.then(({ openCoworkAdmin }) => openCoworkAdmin());'
			),
		]));
	}
}
