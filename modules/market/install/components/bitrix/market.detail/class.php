<?php

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Web\Uri;
use Bitrix\Market\AppFavoritesTable;
use Bitrix\Market\Application\Action;
use Bitrix\Market\Application\Installed;
use Bitrix\Market\Application\License;
use Bitrix\Market\Application\MarketDetail;
use Bitrix\Market\Application\Rights;
use Bitrix\Market\Application\ApplicationLimit;
use Bitrix\Market\Application\Versions;
use Bitrix\Market\Detail\DetailType;
use Bitrix\Market\Menu;
use Bitrix\Market\PricePolicy;
use Bitrix\Market\Subscription\Status;
use Bitrix\Rest\AppTable;
use Bitrix\Rest\Engine\Access;
use Bitrix\Rest\Marketplace\Client;
use Bitrix\Rest\Marketplace\Url;
use Bitrix\Market\Internal;
use Bitrix\Market\Loadable;

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
{
	die();
}

Loader::includeModule('market');

class RestMarketDetail extends CBitrixComponent implements Loadable
{
	private const MARKET_APPLICATION_LIMIT_HELPER_CODE = 'limit_free_rest_hold';
	private const VIBE_PLUS_APPLICATION_LIMIT_HELPER_CODE = 'limit_why_pay_tariff_vibe';

	private array $appItem;
	private int $version = 0;
	private Internal\Integration\Rest\Client $restClient;
	private bool $appInstalled = false;

	public function __construct($component = null)
	{
		parent::__construct($component);
		$this->restClient = new Internal\Integration\Rest\Client();
	}

	private function isAppInstalled(): bool
	{
		return $this->appInstalled;
	}

	public static function getProjectSubscriptionActions(
		array $accessAction,
		array $pricePolicyAction,
		string $delivery = '',
	): array
	{
		$result = [
			'ACCESS_ACTION' => $accessAction,
			'ACCESS_HELPER_CODE' => $accessAction['code'] ?? '',
			'PRICE_POLICY_ACTION' => $pricePolicyAction,
			'PRICE_POLICY_SLIDER' => $pricePolicyAction['code'] ?? '',
		];
		if (in_array($delivery, ['cloud', 'box'], true))
		{
			$result['SUBSCRIPTION_DELIVERY'] = $delivery;
		}

		return $result;
	}

	public function executeComponent()
	{
		try
		{
			$this->loadDetailResult();

			$this->includeComponentTemplate();
		}
		catch (Internal\Exception\MarketException $exception)
		{
			$this->arResult['EXCEPTION'] = $exception;

			$this->includeComponentTemplate('error_template');
		}
	}

	public function getAjaxData($params): array
	{
		$this->arParams = array_merge($this->arParams, (array)$params);

		try
		{
			$this->loadDetailResult();
		}
		catch (Internal\Exception\MarketException $exception)
		{
			$this->arResult['EXCEPTION'] = $exception;
			$this->arResult['APP'] = [];
		}

		return [
			'params' => $this->arParams,
			'result' => $this->arResult,
		];
	}

	private function loadDetailResult(): void
	{
		$this->arResult['SEARCH_CONTEXT'] = Internal\Services\AiSearch\Context::fromToken(
			$this->getRequestValue('search_context'),
		)?->toToken() ?? '';
		$this->prepareInfo();
		$this->arResult['VIBE_PLUS_APPLICATION_LIMIT'] = (new ApplicationLimit())->getProjection();

		$marketDetail = new MarketDetail($this->arParams['APP_CODE'], DetailType::App);
		$marketDetail->setVersion($this->version);
		$marketDetail->setCheckHash($this->arResult['CHECK_HASH']);
		$marketDetail->setInstallHash($this->arResult['INSTALL_HASH']);

		$this->arResult['APP'] = $marketDetail->getInfo();
		$this->arResult['FREE_PRICE_POLICY_LABEL'] = PricePolicy::getWesternFreeName();
		$this->preparePriceDisplay();
		$this->arResult['ADDITIONAL_CONTENT'] = $marketDetail->getAdditionalContent();
		$this->arResult['ADDITIONAL_MARKET_ACTION'] = $marketDetail->getAdditionalMarketAction();

		$this->prepareResult();
	}

	private function preparePriceDisplay(): void
	{
		unset($this->arResult['APP']['PRICE_POLICY_DISPLAY']);
		$displayPolicy = (new \Bitrix\Market\Public\Provider\ApplicationPricePolicyProvider())->getDisplayPolicy(
			(string)($this->arResult['APP']['CODE'] ?? $this->arParams['APP_CODE']),
		);
		if ($displayPolicy !== null)
		{
			$this->arResult['APP']['PRICE_POLICY_DISPLAY'] = $displayPolicy;
		}
	}

	private function prepareInfo(): void
	{
		$this->restClient->connectToMarket();

		$this->arParams['COMPONENT_NAME'] = 'bitrix:market.detail';
		$this->appItem = Installed::getByCode($this->arParams['APP_CODE']);
		$appClientId = (string)($this->appItem['CLIENT_ID'] ?? '');
		$appAccessIdentifier = $appClientId !== '' ? $appClientId : $this->arParams['APP_CODE'];

		$this->arResult['REST_ACCESS'] =
			Access::isAvailable($appAccessIdentifier)
			&& Access::isAvailableCount(Access::ENTITY_TYPE_APP, $this->arParams['APP_CODE'])
		;

		$this->arResult['CHECK_HASH'] = false;
		$this->arResult['INSTALL_HASH'] = false;
		$this->arResult['START_INSTALL'] = false;

		$version = (int)$this->getRequestValue('ver');
		$checkHash = $this->getRequestValue('check_hash');
		$installHash = $this->getRequestValue('install_hash');

		if ($version && $checkHash !== null && $installHash !== null)
		{
			$check = md5(
				rtrim((string)(new Uri('/'))->toAbsolute(), '/')
				. '|'
				. $version
				. '|'
				. $this->arParams['APP_CODE']
			);

			if ($checkHash === $check)
			{
				$this->version = $version;
				$this->arResult['CHECK_HASH'] = $check;
				$this->arResult['INSTALL_HASH'] = $installHash;
			}
		}

		if ($this->appItem['ACTIVE'] === AppTable::ACTIVE)
		{
			$this->appInstalled = true;
		}

		if ($this->version > 0 && !$this->isAppInstalled() && $this->appItem['STATUS'] === AppTable::STATUS_PAID)
		{
			$this->version = (int)$this->appItem['VERSION'];
		}
	}

	private function prepareResult()
	{
		if (empty($this->arResult['APP']))
		{
			return;
		}

		global $APPLICATION;

		if (isset($this->arResult['APP']['NAME']))
		{
			$APPLICATION->SetTitle(htmlspecialcharsbx($this->arResult['APP']['NAME']));
			$this->arResult['TITLE'] = $this->arResult['APP']['NAME'];
		}

		$this->arResult['APP']['IS_FAVORITE'] =
			in_array($this->arParams['APP_CODE'], AppFavoritesTable::getUserFavorites())
				? 'Y'
				: 'N'
		;

		if (!empty($this->appItem))
		{
			$this->arResult['APP']['ID'] = $this->appItem['ID'];
			$this->arResult['APP']['INSTALLED'] = $this->appItem['INSTALLED'];
			$this->arResult['APP']['ACTIVE'] = $this->appItem['ACTIVE'];
			$this->arResult['APP']['VERSION'] = $this->appItem['VERSION'];
			$this->arResult['APP']['STATUS'] = $this->appItem['STATUS'];
			$this->arResult['APP']['DATE_FINISH'] = $this->appItem['DATE_FINISH'];
			$this->arResult['APP']['IS_TRIALED'] = $this->appItem['IS_TRIALED'];
			$this->arResult['APP']['WAS_INSTALLED'] = 'Y';
			$this->arResult['APP']['HAS_APP_FORM'] = !empty($this->appItem['URL_SETTINGS'])
				&& \CRestUtil::checkAppAccess($this->appItem['CLIENT_ID'], $this->appItem);
		}

		if (
			$this->isAppInstalled()
			&& isset($this->arResult['APP']['TYPE'])
			&& $this->arResult['APP']['TYPE'] !== AppTable::TYPE_CONFIGURATION
		)
		{
			$this->arResult['APP']['UPDATES'] = Client::getAvailableUpdate($this->arResult['APP']['CODE']);
		}

		if (isset($this->arResult['APP']['DATE_PUBLIC']) && $this->arResult['APP']['DATE_PUBLIC'])
		{
			$timestamp = MakeTimeStamp($this->arResult['APP']['DATE_PUBLIC'], 'DD.MM.YYYY');
			$this->arResult['APP']['DATE_PUBLIC'] = ConvertTimeStamp($timestamp);
		}

		if (isset($this->arResult['APP']['DATE_UPDATE']) && $this->arResult['APP']['DATE_UPDATE'])
		{
			$timestamp = MakeTimeStamp($this->arResult['APP']['DATE_UPDATE'], 'DD.MM.YYYY');
			$this->arResult['APP']['DATE_UPDATE'] = ConvertTimeStamp($timestamp);
		}

		$this->arResult['ACCESS_HELPER_CODE'] = '';
		$this->arResult['ACCESS_ACTION'] = [
			'type' => 'none',
			'code' => '',
			'url' => null,
			'openMode' => 'none',
			'params' => [],
			'analytics' => [],
		];

		$appBySubscription =
			isset($this->arResult['APP']['BY_SUBSCRIPTION'])
			&& $this->arResult['APP']['BY_SUBSCRIPTION'] === 'Y'
		;
		$isTariffApplicationLimit = in_array(
			$this->arResult['VIBE_PLUS_APPLICATION_LIMIT']['limit']['state'] ?? null,
			['finite', 'unlimited'],
			true,
		);
		$canInstallApp = $this->isAppInstalled() || Access::canInstallApp($this->arResult['APP']);

		if (
			!$isTariffApplicationLimit
			&& (
				(
					!$this->arResult['REST_ACCESS']
					&& !Access::isAllowFreeApp($this->arResult['APP'])
				)
				|| ($appBySubscription && !Client::isSubscriptionAvailable())
			)
		)
		{
			$this->arResult['ACCESS_HELPER_CODE'] = Access::getHelperCode(
				Access::ACTION_INSTALL,
				Access::ENTITY_TYPE_APP,
				$this->arResult['APP']
			);
			if ($this->arResult['ACCESS_HELPER_CODE'] !== '')
			{
				$this->arResult['ACCESS_ACTION']['type'] = 'infoHelper';
				$this->arResult['ACCESS_ACTION']['code'] = $this->arResult['ACCESS_HELPER_CODE'];
				$this->arResult['ACCESS_ACTION']['openMode'] = 'infoHelper';
			}
		}

		if (
			$this->arResult['ACCESS_HELPER_CODE'] === ''
			&& !$this->isAppInstalled()
			&& !$canInstallApp
		)
		{
			$applicationLimit = $this->arResult['VIBE_PLUS_APPLICATION_LIMIT'] ?? [];
			$hasVibePlusOffer = ($applicationLimit['limit']['installationBlocked'] ?? false) === true
				&& in_array('buy', array_column($applicationLimit['actions'] ?? [], 'type'), true)
			;
			$this->arResult['ACCESS_HELPER_CODE'] = $hasVibePlusOffer
				? self::VIBE_PLUS_APPLICATION_LIMIT_HELPER_CODE
				: self::MARKET_APPLICATION_LIMIT_HELPER_CODE
			;
			$this->arResult['ACCESS_ACTION']['type'] = 'infoHelper';
			$this->arResult['ACCESS_ACTION']['code'] = $this->arResult['ACCESS_HELPER_CODE'];
			$this->arResult['ACCESS_ACTION']['openMode'] = 'infoHelper';
		}

		$this->arResult['PRICE_POLICY_ACTION'] = $appBySubscription ? Status::getAction() : [
			'type' => 'none',
			'code' => '',
			'url' => null,
			'openMode' => 'none',
			'params' => [],
			'analytics' => [],
		];
		$this->arResult = array_merge(
			$this->arResult,
			self::getProjectSubscriptionActions(
				$this->arResult['ACCESS_ACTION'],
				$this->arResult['PRICE_POLICY_ACTION'],
				ModuleManager::isModuleInstalled('bitrix24') ? 'cloud' : 'box',
			),
		);

		$this->arResult['APP']['SLIDER_IMAGES'] = [];
		if (isset($this->arResult['APP']['SCREENSHOTS']) && (is_array($this->arResult['APP']['SCREENSHOTS'])))
		{
			foreach ($this->arResult['APP']['SCREENSHOTS'] as $image)
			{
				$this->arResult['APP']['SLIDER_IMAGES'][] = [
					'IMG' => $image['FULL'],
					'PREVIEW' => $image['PREVIEW'],
					'LINK' => "#",
				];
			}
		}

		$this->arResult['APP']['VER_TO_INSTALL'] = $this->arResult['APP']['VER'] ?? '';
		$sanitizedVersions = array_map(
			static fn($text): string => Versions::sanitizeText((string)$text),
			(array)($this->arResult['APP']['VERSIONS'] ?? [])
		);
		$this->arResult['APP']['VERSIONS_FORMAT'] = Versions::getHistory(
			Versions::getTextChanges($sanitizedVersions),
			(array)($this->arResult['APP']['VERSION_DATES'] ?? [])
		);

		if (isset($this->arResult['APP']['TERMS']))
		{
			$this->arResult['APP']['TERMS'] = self::sanitizePartnerHtml((string)$this->arResult['APP']['TERMS']);
		}

		$this->arResult['APP']['SLIDER_ARROWS'] = (count($this->arResult['APP']['SLIDER_IMAGES']) > 2);

		$rights = new Rights($this->arResult['APP']['RIGHTS'] ?? []);
		$this->arResult['APP']['SCOPES'] = $rights->getInfo();
		$this->arResult['APP']['SCOPES_TO_SHOW'] = $rights->getQuantityToShow();
		$this->arResult['APP']['SCOPES_MORE_BUTTON'] = $rights->isShowMoreButton() ? 'Y' : 'N';

		$this->arResult['START_INSTALL'] = $this->shouldStartInstall();

		$this->arResult['APP']['BUTTONS'] = Action::getButtons(
			$this->arResult['APP'],
			$this->arResult['START_INSTALL']
		);

		$this->arResult['APP']['HAS_ACTIVE_INSTALL_REQUEST'] = 'N';
		if (
			isset($this->arResult['APP']['BUTTONS'][Action::NO_ACCESS_INSTALL])
			&& !empty($this->arResult['APP']['CODE'])
		)
		{
			$appVersion = (string)($this->arResult['APP']['VER'] ?? '');

			$restInstallRequest = new Internal\Integration\Rest\RestAppInstallRequest();
			if ($restInstallRequest->hasActiveInstallRequest((string)$this->arResult['APP']['CODE'], $appVersion))
			{
				$this->arResult['APP']['HAS_ACTIVE_INSTALL_REQUEST'] = 'Y';
			}
		}

		if (!empty($this->appItem))
		{
			$installedApps = Menu::getInstalledApps((int)$this->appItem['ID']);
			$this->arResult['APP']['BUTTON_OPEN_APP'] = '';
			if (count($installedApps) === 1)
			{
				$uri = new Uri($installedApps[0]['PATH']);
				$uri->addParams(['from' => 'market_detail']);
				$this->arResult['APP']['BUTTON_OPEN_APP'] = $uri->getUri();
			}
		}

		$this->arResult['APP']['MENU_ITEMS'] = $this->getMenuItems();

		$this->arResult['APP']['INSTALL_INFO'] = Action::getInstallJsInfo(
			$this->arResult['APP'],
			$this->arResult['CHECK_HASH'],
			$this->arResult['INSTALL_HASH']
		);

		$installType = $this->getRequestValue('install_type');
		if ($installType === '1c_store_management' && !$this->isAppInstalled())
		{
			$this->arResult['APP']['INSTALL_INFO']['INSTALLED_TITLE_CODE'] = 'MARKET_POPUP_INSTALL_JS_APPLICATION_SHORT';
			$this->arResult['APP']['INSTALL_INFO']['INSTALLED_MESSAGE_CODE'] = 'MARKET_POPUP_INSTALL_JS_1C_STORE_MANAGEMENT';
			$this->arResult['APP']['INSTALL_INFO']['INSTALLED_IMAGE_SHOW'] = 'N';
			$this->arResult['APP']['INSTALL_INFO']['CLOSE_DETAIL_AFTER_INSTALL'] = 'Y';
			$this->arResult['APP']['INSTALL_INFO']['OPEN_APP_AFTER_INSTALL'] = 10;
			$this->arResult['APP']['INSTALL_INFO']['PLACEMENT_OPTIONS'] = [
				'source' => 'inventory-management'
			];
		}

		$this->arResult['LICENSE'] = License::getInfo($this->arResult['APP']);

		$appType = $this->arResult['APP']['TYPE'] ?? '';
		if (
			$appType === AppTable::TYPE_CONFIGURATION
			|| $appType === AppTable::TYPE_BIC_DASHBOARD
		)
		{
			$this->arResult['IMPORT_PAGE'] = Url::getConfigurationImportAppUrl($this->arResult['APP']['CODE']);
			$this->arResult['OPEN_IMPORT'] = $this->needOpenImport() ? 'Y' : 'N';

			if ($this->arResult['CHECK_HASH'])
			{
				$uri = new Uri($this->arResult['IMPORT_PAGE']);
				$uri->addParams([
					'check_hash' => $this->arResult['CHECK_HASH'],
					'install_hash' => $this->arResult['INSTALL_HASH']
				]);
				$this->arResult['IMPORT_PAGE'] = $uri->getUri();
			}
		}
	}

	private function needOpenImport(): bool
	{
		$appType = $this->arResult['APP']['TYPE'] ?? '';
		if (
			$this->isAppInstalled()
			&& isset ($this->arResult['APP']['INSTALLED'])
			&& $this->arResult['APP']['INSTALLED'] === AppTable::NOT_INSTALLED
			&& ($appType === AppTable::TYPE_BIC_DASHBOARD || $appType === AppTable::TYPE_CONFIGURATION)
		)
		{
			return true;
		}

		return false;
	}

	private function getMenuItems(): array
	{
		$menu = [];

		if (!empty($this->arResult['APP']['CONTACT_DEVELOPER']))
		{
			$menu[] = [
				'text' => Loc::getMessage('MARKET_DETAIL_ITEM_CONTACT_DEVELOPERS'),
				'href' => $this->arResult['APP']['CONTACT_DEVELOPER'],
				'target' => '_blank',
			];
		}

		if (!empty($this->arResult['APP']['REQUEST_DEMO']))
		{
			$menu[] = [
				'text' => Loc::getMessage('MARKET_DETAIL_ITEM_REQUEST_A_DEMO'),
				'href' => $this->arResult['APP']['REQUEST_DEMO'],
				'target' => '_blank',
			];
		}

		return $menu;
	}

	private static function sanitizePartnerHtml(string $html): string
	{
		$sanitizer = new \CBXSanitizer();
		$sanitizer->SetLevel(\CBXSanitizer::SECURE_LEVEL_LOW);
		$sanitizer->AddTags([
			'em' => [],
			'dl' => [],
			'strike' => [],
			'center' => [],
			'figure' => [],
			'figcaption' => [],
			'nobr' => [],
		]);
		$sanitizer->ApplyDoubleEncode(false);

		return (string)$sanitizer->SanitizeHtml($html);
	}

	private function shouldStartInstall(): bool
	{
		$isAppInstalled = $this->isAppInstalled();

		$shouldStartInstall =
			($this->arResult['CHECK_HASH'] || !$isAppInstalled)
			&& $this->getRequestValue('install') === 'Y'
		;

		if (
			$shouldStartInstall
			&& $isAppInstalled
			&& $this->appItem['ID'] > 0
			&& $this->appItem['INSTALLED'] === AppTable::INSTALLED
			&& (int)$this->appItem['VERSION'] === $this->version
		)
		{
			return false;
		}

		return $shouldStartInstall;
	}

	private function getRequestValue(string $name, string $fallback = ''): string
	{
		$request = $this->arParams['REQUEST'] ?? null;
		if (is_array($request) && array_key_exists($name, $request))
		{
			return is_scalar($request[$name]) ? (string)$request[$name] : $fallback;
		}

		$value = $this->request->getQuery($name);

		return is_scalar($value) ? (string)$value : $fallback;
	}
}
