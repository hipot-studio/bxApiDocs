<?php

namespace Bitrix\Rest\Engine;

use Bitrix\Bitrix24\Feature;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Config\Option;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Web\Json;
use Bitrix\Rest\AppTable;
use Bitrix\Rest\Internal\Exception\Admission\RestAccessDenialExceptionInterface;
use Bitrix\Rest\Internal\Exception\Payment\FeatureNotAvailableOnCurrentPlanException;
use Bitrix\Rest\Internal\Integration\Market\Subscription;
use Bitrix\Rest\Internal\Service\Admission\AdmissionOutcomeDto;
use Bitrix\Rest\Internal\Service\Admission\APAuthAdmissionGate;
use Bitrix\Rest\Internal\Service\Admission\MarketApplicationLimitAccessService;
use Bitrix\Rest\Internal\Service\Admission\OAuthAdmissionGate;
use Bitrix\Rest\Internal\Service\Admission\PortalAdmissionGate;
use Bitrix\Rest\Internal\Service\Admission\Strategy\AlwaysAvailableMethodStrategy;
use Bitrix\Rest\Internal\Service\Admission\Strategy\OAuth\MarketSubscriptionStrategy as OAuthMarketSubscriptionStrategy;
use Bitrix\Rest\Internal\Service\Admission\Strategy\Portal\MarketSubscriptionStrategy as PortalMarketSubscriptionStrategy;
use Bitrix\Rest\Marketplace\Client;
use Bitrix\Rest\Marketplace\Immune;
use Bitrix\Rest\Public\Dto\Auth\AdmissionDto;
use Bitrix\Rest\Public\Dto\Auth\AdmissionLiftedDenialDto;
use Bitrix\Rest\Service\ServiceContainer;
use Throwable;

/**
 * Class Access
 * @package Bitrix\Rest\Engine
 */
class Access
{
	public const ENTITY_TYPE_APP = 'app';
	public const ENTITY_TYPE_APP_STATUS = 'status';
	public const ENTITY_TYPE_INTEGRATION = 'integration';
	public const ENTITY_TYPE_AP_CONNECT = 'ap_connect';
	public const ENTITY_TYPE_WEBHOOK = 'webhook';
	public const ENTITY_COUNT = 'count';

	public const ACTION_INSTALL = 'install';
	public const ACTION_OPEN = 'open';
	public const ACTION_BUY = 'buy';

	public const MODULE_ID = 'rest';
	public const OPTION_ACCESS_ACTIVE = 'access_active';
	public const OPTION_AVAILABLE_COUNT = 'app_available_count';
	public const OPTION_SUBSCRIPTION_AVAILABLE = 'subscription_available';
	private const OPTION_APP_USAGE_LIST = 'app_usage_list';
	private const OPTION_REST_UNLIMITED_FINISH = 'rest_unlimited_finish';
	private const OPTION_HOLD_CHECK_COUNT_APP = '~hold_check_count_app';
	private const DEFAULT_AVAILABLE_COUNT = -1;
	private const DEFAULT_AVAILABLE_COUNT_DEMO = 10;
	private const MARKETPLACE_APP_STATUSES = [
		AppTable::STATUS_FREE,
		AppTable::STATUS_PAID,
		AppTable::STATUS_DEMO,
		AppTable::STATUS_TRIAL,
		AppTable::STATUS_SUBSCRIPTION,
	];

	private static $availableAppCount = [];

	/**
	 * @return bool
	 */
	public static function isFeatureEnabled(): bool
	{
		return !ModuleManager::isModuleInstalled('bitrix24')
			|| (Loader::includeModule('bitrix24') && Feature::isFeatureEnabled('rest_access'));
	}

	/**
	 * Check available rest api.
	 *
	 * @param string $app
	 *
	 * @return bool
	 */
	public static function isAvailable($app = ''): bool
	{
		try
		{
			static::ensureIsAvailable($app);
			return true;
		}
		catch (Throwable)
		{
			return false;
		}
	}

	public static function ensureIsAvailable($app = ''): void
	{
		static::admit($app);
	}

	/**
	 * Admits a REST request of the portal (empty application) or of the OAuth application.
	 *
	 * @param string $app
	 *
	 * @return AdmissionDto
	 * @throws RestAccessDenialExceptionInterface
	 */
	public static function admit($app = ''): AdmissionDto
	{
		$app = (string)$app;
		$gate = $app === '' ? new PortalAdmissionGate() : new OAuthAdmissionGate($app);
		$outcome = $gate->ensureAdmitted();

		if (
			$app !== ''
			&& (new AlwaysAvailableMethodStrategy(\CRestServer::instance()?->getMethod()))->resolve()?->isGrant() !== true
			&& static::isMarketApplicationLimitDenied($app)
		)
		{
			throw new FeatureNotAvailableOnCurrentPlanException();
		}

		return self::toPublicAdmission($outcome);
	}

	public static function isMarketApplicationLimitDenied(string|int $application): bool
	{
		return (new MarketApplicationLimitAccessService())->isDeniedFor($application);
	}

	public static function canInstallApp(array $installAppData): bool
	{
		$appCode = $installAppData['CODE'] ?? null;
		if (!$appCode)
		{
			return false;
		}

		return static::canInstallMarketApplication(
			$appCode,
			static::isAllowFreeApp($installAppData),
		);
	}

	public static function canInstallAppById(int $appId, bool $force = false): bool
	{
		$appInfo = AppTable::getByClientId($appId);
		$appCode = $appInfo['CODE'] ?? null;
		if (!is_string($appCode) || $appCode === '')
		{
			return false;
		}

		return static::canInstallMarketApplication(
			$appCode,
			static::isAllowFreeApp([
				'FREE' => ($appInfo['STATUS'] ?? null) === AppTable::STATUS_FREE ? 'Y' : 'N',
			]),
			$force,
		);
	}

	private static function canInstallMarketApplication(
		string $appCode,
		bool $isFreeApplicationAllowed,
		bool $force = false,
	): bool
	{
		$marketApplicationLimit = ServiceContainer::getInstance()
			->getVibePlusTariffAccessService()
			->getMarketApplicationLimit()
		;
		if ($marketApplicationLimit !== null)
		{
			return static::isAvailableCount(static::ENTITY_TYPE_APP, $appCode, $force);
		}

		return (static::isAvailable($appCode) && static::isAvailableCount(static::ENTITY_TYPE_APP, $appCode, $force))
			|| $isFreeApplicationAllowed;
	}

	public static function isAllowFreeApp(array $freeAppData): bool
	{
		$isFreeApp = ($freeAppData['FREE'] ?? 'N') === 'Y';

		return $isFreeApp
			&& self::isFeatureEnabled();
	}

	public static function isAvailableAPAuthByPasswordId(int $passwordId): bool
	{
		try
		{
			static::ensureIsAvailableAPAuthByPasswordId($passwordId);
			return true;
		}
		catch (Throwable)
		{
			return false;
		}
	}

	public static function ensureIsAvailableAPAuthByPasswordId(int $passwordId): void
	{
		static::admitAPAuthByPasswordId($passwordId);
	}

	/**
	 * Admits a REST request of the incoming webhook.
	 *
	 * @param int $passwordId
	 *
	 * @return AdmissionDto
	 * @throws RestAccessDenialExceptionInterface
	 */
	public static function admitAPAuthByPasswordId(int $passwordId): AdmissionDto
	{
		return self::toPublicAdmission((new APAuthAdmissionGate($passwordId))->ensureAdmitted());
	}

	private static function toPublicAdmission(AdmissionOutcomeDto $outcome): AdmissionDto
	{
		$liftedDenials = [];
		foreach ($outcome->liftedDenials as $denial)
		{
			$liftedDenials[] = new AdmissionLiftedDenialDto(
				$denial->deniedBy->value,
				$denial->reason,
				$denial->module,
			);
		}

		return new AdmissionDto($outcome->verdict?->value, $liftedDenials);
	}

	/**
	 * @param $entityType string static::ENTITY_TYPE_APP | static::ENTITY_TYPE_INTEGRATION
	 * @param $entity mixed app code or integration id
	 *
	 * @return bool
	 * @throws \Bitrix\Main\LoaderException
	 */
	public static function isAvailableCount(string $entityType, $entity = 0, bool $force = false) : bool
	{
		if (!static::isActiveRules())
		{
			return true;
		}

		$key = $entityType . $entity;
		if ($force)
		{
			unset(static::$availableAppCount[$key]);
		}
		if (!array_key_exists($key, static::$availableAppCount))
		{
			static::$availableAppCount[$key] = true;
			if ($entityType === static::ENTITY_TYPE_APP)
			{
				$marketApplicationLimit = ServiceContainer::getInstance()
					->getVibePlusTariffAccessService()
					->getMarketApplicationLimit()
				;
				$maxCount = static::getAvailableCount();
				if ($maxCount >= 0)
				{
					$appInfo = AppTable::getByClientId($entity);
					if (!isset($appInfo['STATUS']) || $appInfo['STATUS'] !== AppTable::STATUS_LOCAL)
					{
						if (isset($appInfo['CODE']) && $appInfo['CODE'])
						{
							$entity = $appInfo['CODE'];
						}

						$entityList = static::getActiveEntity(true);
						$isInstalledApplication = in_array($entity, $entityList[$entityType], true);
						if (
							$marketApplicationLimit !== null
							&& !$isInstalledApplication
							&& $entityList[static::ENTITY_COUNT] >= $maxCount
						)
						{
							static::$availableAppCount[$key] = false;
						}
						elseif (
							$marketApplicationLimit === null
							&& (
								$entityList[static::ENTITY_COUNT] > $maxCount
								|| (
									$entityList[static::ENTITY_COUNT] === $maxCount
									&& !$isInstalledApplication
								)
							)
						)
						{
							static::$availableAppCount[$key] = false;
						}

						if (
							static::$availableAppCount[$key] === false
							&& (
								in_array($entity, Immune::getList(), true)
								|| (
									$marketApplicationLimit === null
									&& !static::needCheckCount()
									&& $isInstalledApplication
								)
							)
						)
						{
							static::$availableAppCount[$key] = true;
						}
					}
				}
			}
		}

		return static::$availableAppCount[$key];
	}

	/**
	 * @return int
	 * @throws \Bitrix\Main\LoaderException
	 */
	public static function getAvailableCount() : int
	{
		$tariffLimit = ServiceContainer::getInstance()
			->getVibePlusTariffAccessService()
			->getMarketApplicationLimit()
		;
		if ($tariffLimit !== null)
		{
			return $tariffLimit;
		}

		$result = -1;
		$subscriptionActive = Client::isSubscriptionAvailable();
		if (!$subscriptionActive)
		{
			$restUnlimitedFinish = false;
			$count = static::DEFAULT_AVAILABLE_COUNT;
			if (Loader::includeModule('bitrix24'))
			{
				if (Client::isSubscriptionAccess())
				{
					$restUnlimitedFinish = Option::get(static::MODULE_ID, static::OPTION_REST_UNLIMITED_FINISH, null);
					$count = (int) \Bitrix\Bitrix24\Feature::getVariable('rest_no_subscribe_access_limit');
					if (\CBitrix24::getLicensePrefix() === 'ua')
					{
						$count = -1;
					}
				}
			}
			else
			{
				$count = (int) Option::get(
					static::MODULE_ID,
					static::OPTION_AVAILABLE_COUNT,
					static::DEFAULT_AVAILABLE_COUNT
				);
			}
			if (
				(!$restUnlimitedFinish || $restUnlimitedFinish < time())
				&& $count >= 0
			)
			{
				$result = $count;
			}
		}

		return $result;
	}

	public static function getActiveEntity($force = false)
	{
		$option = Option::get(static::MODULE_ID, static::OPTION_APP_USAGE_LIST, null);
		if ($force || is_null($option))
		{
			$result = static::calcUsageEntity();
			Option::set(static::MODULE_ID, static::OPTION_APP_USAGE_LIST, Json::encode($result));
		}
		else
		{
			try
			{
				$result = Json::decode($option);
			}
			catch (\Exception $exception)
			{
				$result = [];
			}
			if (!is_array($result))
			{
				$result = [];
			}
		}

		return $result;
	}

	private static function shouldCountMarketApplication(
		?int $marketApplicationLimit,
		bool $isLocalApplication,
		bool $isFreeApplication,
	): bool
	{
		return $isFreeApplication || ($marketApplicationLimit !== null && !$isLocalApplication);
	}

	private static function calcUsageEntity()
	{
		$tariffAccessService = ServiceContainer::getInstance()->getVibePlusTariffAccessService();
		$marketApplicationLimit = $tariffAccessService->getMarketApplicationLimit();
		$result = [
			static::ENTITY_TYPE_APP => [],
			static::ENTITY_TYPE_APP_STATUS => [
				AppTable::STATUS_SUBSCRIPTION => 0,
				AppTable::STATUS_FREE => 0,
				AppTable::STATUS_LOCAL => 0,
				AppTable::STATUS_PAID => 0,
				AppTable::STATUS_DEMO => 0,
				AppTable::STATUS_TRIAL => 0,
			],
			static::ENTITY_COUNT => 0
		];
		$immuneList = Immune::getList();

		$query = AppTable::query()
			->setSelect([
				'CODE',
				'STATUS',
			])
		;
		if ($marketApplicationLimit !== null)
		{
			$query
				->where('INSTALLED', AppTable::INSTALLED)
				->whereIn('STATUS', static::MARKETPLACE_APP_STATUSES)
			;
		}
		else
		{
			$query->where('ACTIVE', AppTable::ACTIVE);
		}

		$res = $query->exec();
		while ($item = $res->fetch())
		{
			if (!in_array($item['CODE'], $immuneList, true))
			{
				if (!isset($result[static::ENTITY_TYPE_APP_STATUS][$item['STATUS']]))
				{
					$result[static::ENTITY_TYPE_APP_STATUS][$item['STATUS']] = 0;
				}
				$result[static::ENTITY_TYPE_APP_STATUS][$item['STATUS']]++;

				if ($item['STATUS'] === AppTable::STATUS_LOCAL)
				{
					$result[static::ENTITY_TYPE_APP][] = $item['CODE'];
				}

				if (static::shouldCountMarketApplication(
					$marketApplicationLimit,
					$item['STATUS'] === AppTable::STATUS_LOCAL,
					$item['STATUS'] === AppTable::STATUS_FREE,
				))
				{
					$result[static::ENTITY_TYPE_APP][] = $item['CODE'];
					$result[static::ENTITY_COUNT]++;
				}
			}
		}

		return $result;
	}

	/**
	 * @param $action string
	 * @param $entityType string
	 * @param $entityData mixed
	 * @return string
	 * @throws \Bitrix\Main\LoaderException
	 */
	public static function getHelperCode($action = '', $entityType = '', $entityData = []) : string
	{
		$isB24 = ModuleManager::isModuleInstalled('bitrix24') && Loader::includeModule('bitrix24');
		$dateFinish = Client::getSubscriptionFinalDate();
		$isSubscriptionDemoAvailable = $isB24
			? Client::isSubscriptionDemoAvailable()
			: (new Subscription())->isTrialStateAvailable();
		$region = Application::getInstance()->getLicense()->getRegion();

		if ($action === static::ACTION_BUY)
		{
			if (
				$isB24
				&& $isSubscriptionDemoAvailable
				&& \CBitrix24::isLicenseNeverPayed()
				&& $region === 'ru'
			)
			{
				return 'limit_market_trial_demo';
			}

			if ($isB24 && Client::isSubscriptionDemo() && !Client::canBuySubscription())
			{
				return 'limit_subscription_market_bundle';
			}

			if ($isB24)
			{
				return 'limit_benefit_market';
			}

			return $isSubscriptionDemoAvailable
				? 'limit_subscription_market_trial_access'
				: 'plus_need_trial';
		}

		if ($entityType === static::ENTITY_TYPE_APP && !is_array($entityData))
		{
			$entityData = AppTable::getByClientId($entityData);
		}

		$code = '';
		$entity = static::getActiveEntity();
		$maxCount = static::getAvailableCount();
		$isSubscriptionFinished = $dateFinish && $dateFinish < (new Date());
		$isSubscriptionAccess = Client::isSubscriptionAccess();
		$isSubscriptionAvailable = Client::isSubscriptionAvailable();
		$canBuySubscription = Client::canBuySubscription();
		$isDemoSubscription = Client::isSubscriptionDemo();
		$isCanInstallInDemo = true;
		if (
			!empty($entityData['HOLD_INSTALL_BY_TRIAL'])
			&& $entityData['HOLD_INSTALL_BY_TRIAL'] === 'Y'
		)
		{
			$isCanInstallInDemo = false;
		}

		$license = $isB24 ? \CBitrix24::getLicenseFamily() : '';
		$isDemo = $license === 'demo';
		$isMinLicense = $isB24 && mb_strpos($license, 'project') === 0;
		$isMaxLicense = $isB24 && ($license === 'ent' || $license === 'pro' || mb_strpos($license, 'company') === 0);

		$isMaxApplication = false;
		if ($maxCount >= 0 && $entity[static::ENTITY_COUNT] >= $maxCount)
		{
			$isMaxApplication = true;
		}

		$isMaxApplicationDemo = false;
		if ($entity[static::ENTITY_COUNT] >= static::DEFAULT_AVAILABLE_COUNT_DEMO)
		{
			$isMaxApplicationDemo = true;
		}

		$hasPaidApplication = false;
		if (
			(
				isset($entity[static::ENTITY_TYPE_APP_STATUS][AppTable::STATUS_PAID])
				&& $entity[static::ENTITY_TYPE_APP_STATUS][AppTable::STATUS_PAID] > 0
			)
			|| (
				isset($entity[static::ENTITY_TYPE_APP_STATUS][AppTable::STATUS_SUBSCRIPTION])
				&& $entity[static::ENTITY_TYPE_APP_STATUS][AppTable::STATUS_SUBSCRIPTION] > 0
			)
		)
		{
			$hasPaidApplication = true;
		}

		$isFreeEntity = false;

		if ($region !== 'ru' && ($entityType === static::ENTITY_TYPE_INTEGRATION || $entityType === static::ENTITY_TYPE_AP_CONNECT))
		{
			$isFreeEntity = true;
		}
		elseif (!empty($entityData))
		{
			if (
				$entityData['ID'] > 0
				&& (isset($entityData['ACTIVE']) && $entityData['ACTIVE'])
				&& (
					$entityData['STATUS'] === AppTable::STATUS_FREE
					|| ($entityData['STATUS'] === AppTable::STATUS_LOCAL && $region !== 'ru')
				)
			)
			{
				$isFreeEntity = true;
			}
			elseif (
				(
				!isset($entityData['ACTIVE'])
				|| !$entityData['ACTIVE']
				)
				&& !(
					$entityData['BY_SUBSCRIPTION'] === 'Y'
					|| ($entityData['FREE'] === 'N' && !empty($entityData['PRICE']))
				)
			)
			{
				$isFreeEntity = true;
			}
		}

		$isUsedDemoLicense = false;
		if ($isB24 && (int) Option::get('bitrix24', 'DEMO_START', 0) > 0)
		{
			$isUsedDemoLicense = true;
		}

		if (!static::isActiveRules())
		{
			if (
				!empty($entityData)
				&& (
					($entityData['BY_SUBSCRIPTION'] ?? 'N') === 'Y'
					|| ($entityData['ID'] > 0 && $entityData['STATUS'] === AppTable::STATUS_SUBSCRIPTION)
				)
			)
			{
				if ($isSubscriptionDemoAvailable && !$isSubscriptionFinished)
				{
					$code = 'limit_subscription_market_access_buy_marketplus';
				}
				elseif ($isSubscriptionDemoAvailable)
				{
					// activate demo subscription
					$code = 'limit_subscription_market_access';
				}
				elseif ($isB24 && $isDemo)
				{
					// choose license with subscription
					$code = 'limit_subscription_market_tarifwithmarket';
				}
				elseif (!$isB24 && !$isSubscriptionAvailable)
				{
					$code = 'plus_need_trial';
				}
				else
				{
					// choose subscription
					$code = 'limit_subscription_market_access_buy_marketplus';
				}
			}
		}
		elseif (!$isSubscriptionAccess)
		{
			if ($isMinLicense)
			{
				if ($isUsedDemoLicense)
				{
					$code = 'limit_free_rest_hold_no_demo';
				}
				elseif ($entityType === static::ENTITY_TYPE_AP_CONNECT)
				{
					$code = 'limit_market_bus';
				}
				else
				{
					$code = 'limit_free_rest_hold';
				}
			}
		}
		elseif (!static::isAvailable())
		{
			if ($hasPaidApplication || !$isFreeEntity)
			{
				if ($isSubscriptionDemoAvailable)
				{
					// activate demo subscription
					$code = 'limit_subscription_market_access_buy_marketplus';
				}
				elseif (!$isB24)
				{
					// choose subscription
					$code = 'plus_need_trial';
				}
				elseif ($isMinLicense)
				{
					$code = 'limit_subscription_market_bundle';
				}
				else
				{
					$code = 'limit_subscription_market_marketpaid_trialend';
				}
			}
			elseif ($isB24 && !$isUsedDemoLicense)
			{
				// activate demo license
				if ($entityType === static::ENTITY_TYPE_AP_CONNECT)
				{
					$code = 'limit_market_bus';
				}
				else
				{
					$code = 'limit_free_rest_hold';
				}
			}
			elseif ($isB24 && !$isMaxApplicationDemo)
			{
				$code = 'limit_free_rest_hold_no_demo';
			}
			elseif ($isSubscriptionDemoAvailable)
			{
				// activate demo subscription
				$code = 'limit_subscription_market_marketpaid';
			}
			elseif ($isB24 && $isSubscriptionAccess)
			{
				// choose license with subscription
				$code = 'limit_subscription_market_tarifwithmarket';
				if ($action === static::ACTION_OPEN)
				{
					$code = 'limit_free_apps_buy_license_with_plus';
				}
			}
			elseif (!$isB24 && $isSubscriptionAccess)
			{
				// choose subscription
				$code = 'plus_need_trial';
			}
		}
		elseif ($isB24 && !$isDemo && $isMaxApplication && $isFreeEntity && !$isMaxLicense)
		{
			if (!$isUsedDemoLicense)
			{
				// activate demo license
				if ($entityType === static::ENTITY_TYPE_AP_CONNECT)
				{
					$code = 'limit_market_bus';
				}
				else
				{
					$code = 'limit_free_apps_need_demo';
				}
			}
			elseif ($region === 'ru')
			{
				$code = 'limit_subscription_market_access_buy_marketplus';
			}
			else
			{
				$code = 'limit_free_apps_buy_license';
			}
		}
		elseif (
			$isSubscriptionDemoAvailable
			&& $isCanInstallInDemo
			&& ($hasPaidApplication || $isMaxApplication || !$isFreeEntity)
		)
		{
			if (!$isFreeEntity)
			{
				// activate demo subscription
				if ($region === 'ru')
				{
					if (!$isMinLicense)
					{
						$code = 'limit_subscription_market_access_buy_marketplus';
					}
					else
					{
						$code = 'limit_market_trial_demo';
					}
				}
				else
				{
					$code = 'limit_subscription_market_access_buy_marketplus';
				}
			}
			elseif ($isB24 && $isDemo)
			{
				// activate demo subscription
				$code = 'limit_subscription_market_marketpaid';
			}
			else
			{
				// activate demo subscription
				$code = 'limit_subscription_market_access';
			}
		}
		elseif ($isDemoSubscription && !$isCanInstallInDemo)
		{
			// only paid subscription app
			$code = 'subscription_market_paid_access';
		}
		elseif ($canBuySubscription)
		{
			$code = !$isB24 && !$isSubscriptionAvailable && !$isSubscriptionDemoAvailable
				? 'plus_need_trial'
				: 'limit_subscription_market_marketpaid_trialend';
		}
		elseif ($isB24 && $isDemo)
		{
			if (!$isSubscriptionDemoAvailable)
			{
				// choose license with subscription
				$code = 'limit_subscription_market_tarifwithmarket';
			}
			else
			{
				// activate demo subscription
				$code = 'limit_subscription_market_access';
			}
		}
		elseif (!$isSubscriptionAvailable)
		{
			$code = 'limit_free_rest_hold_no_demo';
		}

		return $code;
	}

	/**
	 * @return bool
	 */
	public static function resetToFree()
	{
		static::reset();
		Option::delete(static::MODULE_ID, ['name' => static::OPTION_HOLD_CHECK_COUNT_APP]);
		\Bitrix\Rest\Marketplace\Notification::setLastCheckTimestamp(time());

		return true;
	}

	/**
	 * @param $licenseType string
	 */
	public static function onBitrix24LicenseChange($licenseType)
	{
		static::reset();
		if (
			!Client::isSubscriptionAccess()
			&& Loader::includeModule('bitrix24')
			&& in_array($licenseType, \CBitrix24::PAID_EDITIONS, true)
		)
		{
			Option::set(static::MODULE_ID, static::OPTION_HOLD_CHECK_COUNT_APP, 'Y');
		}
	}

	/**
	 * @return bool
	 */
	public static function needCheckCount()
	{
		if (!static::isActiveRules())
		{
			return false;
		}

		return Option::get(static::MODULE_ID, static::OPTION_HOLD_CHECK_COUNT_APP, 'N') === 'N';
	}

	/**
	 * @return string
	 */
	public static function isActiveRules()
	{
		return
			ModuleManager::isModuleInstalled('bitrix24')
			|| Option::get(static::MODULE_ID, static::OPTION_ACCESS_ACTIVE, 'N') === 'Y'
		;
	}

	/**
	 * Agent calculates usage entities
	 *
	 * @param bool $period
	 *
	 * @return string
	 */
	public static function calcUsageEntityAgent($period = false)
	{
		static::getActiveEntity(true);
		return $period === true ? '\Bitrix\Rest\Engine\Access::calcUsageEntityAgent(true);' : '';
	}

	/**
	 * Reset saved data
	 * @return bool
	 */
	public static function reset() : bool
	{
		OAuthMarketSubscriptionStrategy::resetCache();
		PortalMarketSubscriptionStrategy::resetCache();
		static::$availableAppCount = [];

		return true;
	}
}
