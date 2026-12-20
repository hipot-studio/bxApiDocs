<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die;
}

use Bitrix\Intranet\License\Notification;
use Bitrix\Intranet\Public\Provider\AnnualSummary\CardsProvider;
use Bitrix\Intranet\Public\Service\AnnualSummary\Visibility;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Loader;

class IntranetNotifyPanelComponent extends \CBitrixComponent implements Controllerable
{
	public function executeComponent()
	{
		if (ModuleManager::isModuleInstalled('bitrix24'))
		{
			return;
		}

		$this->arResult['ANNUAL_SUMMARY'] = false;
		try
		{
			$this->arResult['ANNUAL_SUMMARY'] = (new Visibility((int)CurrentUser::get()->getId()))->canForceShow();
			if ($this->arResult['ANNUAL_SUMMARY'])
			{
				$this->arResult['ANNUAL_SUMMARY_CARDS'] = CardsProvider::getSignedCards((int)CurrentUser::get()->getId());
			}
		}
		catch (\Throwable)
		{
			$this->arResult['ANNUAL_SUMMARY'] = false;
		}

		$this->includeComponentTemplate();
	}

	public function onPrepareComponentParams($arParams): array
	{
		$this->arResult['collaboration_balloon_menu_id'] = false;
		$this->arResult['config'] = [
			'isAdmin' => CurrentUser::get()->isAdmin(),
			'notify' => $this->getNotifyConfiguration(),
		];

		$request = Application::getInstance()->getContext()->getRequest();
		$this->arResult['AI_LIMITS_PERSONAL_URL'] = '';
		if (
			(
				$request->getQuery('AI_LIMITS_POPUP') === 'Y'
				|| $request->getQuery('AI_LIMITS_WIDGET') === 'Y'
			)
			&& !ModuleManager::isModuleInstalled('bitrix24')
			&& Loader::includeModule('vibecodeconnector')
		)
		{
			$personalLimitsUrl = (new \Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsUrlProvider())->getPersonalUrl();
			if (
				$personalLimitsUrl !== ''
				&& ServiceLocator::getInstance()
					->get(\Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsWidgetProvider::class)
					->isPersonalEligible()
			)
			{
				$this->arResult['AI_LIMITS_PERSONAL_URL'] = $personalLimitsUrl;
			}
		}
		$this->arResult['COWORK_ADMIN_LINK'] = $request->getQuery('COWORK_ADMIN') === 'Y'
			&& !ModuleManager::isModuleInstalled('bitrix24')
			&& Loader::includeModule('vibecodeconnector')
			&& class_exists(\Bitrix\Vibecodeconnector\Public\Service\EmbedScreenAvailability::class)
			&& (new \Bitrix\Vibecodeconnector\Public\Service\EmbedScreenAvailability())
				->isCoworkAdminAvailable((int)CurrentUser::get()->getId())
		;
		$this->arResult['FEATURE'] = [
			'PROMOTER' => $request->get('feature_promoter') ?? '',
			'ID' => $request->get('feature_promoter_by_id') ?? '',
		];

		return parent::onPrepareComponentParams($arParams);
	}

	public function configureActions(): array
	{
		return [];
	}

	private function getNotifyConfiguration(): array
	{
		$providersClasses = $this->getNotificationProviders();

		foreach ($providersClasses as $providerClass)
		{
			$provider = new $providerClass();

			if ($provider->isAvailable() && $provider->checkNeedToShow())
			{
				return $provider->getConfiguration();
			}
		}

		return [];
	}

	/**
	 * @return Notification\NotificationProvider[]
	 */
	private function getNotificationProviders(): array
	{
		return [
			Notification\Popup::class,
			Notification\Panel::class,
		];
	}

	public function setLicenseNotifyConfigAction(string $type): void
	{
		(new Notification\Popup())->saveShowConfiguration($type);
	}
}
