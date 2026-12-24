<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Handler;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Config\MartaRegistrationDefault;
use Bitrix\AiAssistant\Config\Restriction;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Trigger\Action\FileLaunchBannerAction;
use Bitrix\AiAssistant\Trigger\Action\FirstDealAction;
use Bitrix\AiAssistant\Trigger\Action\FirstMsgAction;
use Bitrix\AiAssistant\Trigger\Action\FirstMsgAfterCRMAction;
use Bitrix\AiAssistant\Trigger\Action\FirstMsgCRMAction;
use Bitrix\AiAssistant\Trigger\Action\FirstMsgMobileAction;
use Bitrix\AiAssistant\Trigger\Action\FirstMsgWithWidgetAction;
use Bitrix\AiAssistant\Trigger\Action\ImageLaunchBannerAction;
use Bitrix\AiAssistant\Trigger\Action\LaunchBannerCrmAction;
use Bitrix\AiAssistant\Trigger\Action\LaunchBannerTasksAction;
use Bitrix\AiAssistant\Trigger\Dto\ModuleTriggerDto;
use Bitrix\AiAssistant\Trigger\Dto\TriggerRegistration;
use Bitrix\AiAssistant\Trigger\Enum\ModulesEnum;
use Bitrix\AiAssistant\Trigger\Enum\RestartRuleEnum;
use Bitrix\AiAssistant\Trigger\TriggerRegistry;
use Bitrix\Bitrix24\Preset\PresetAbstract;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ModuleManager;

class RegisterMartaHandler
{
	private const MODULE_ID = 'aiassistant';
	private const OPTION_FOR_NEW_CRM_PORTAL_START = 'marta_registration_for_new_crm_portal';

	public static function onCrmPresetApplyMartaActivation($params): void
	{
		if (!ModuleManager::isModuleInstalled('bitrix24') || !is_subclass_of($params, PresetAbstract::class))
		{
			return;
		}


		if ($params->getLeftMenuPreset() === 'crm' && Option::get(static::MODULE_ID, static::OPTION_FOR_NEW_CRM_PORTAL_START, 'N') === 'Y')
		{
			Option::set(static::MODULE_ID, MartaRegistrationDefault::OPTION_NAME, 'Y');
			if (!Feature::getInstance()->isBitrixGptV2Available())
			{
				self::activateMartaAgent();
			}
		}
	}

	public static function registerMartaAgent(): string
	{
		if (Feature::getInstance()->isBitrixGptV2EnabledForPortal())
		{
			// The onboarding triggers belong to the welcome flow, not to the bot, and the welcome of
			// BitrixGPT waits for them: they are registered even though no bot ever will be.
			static::registerMartaTriggersAgent();

			return '';
		}

		if (
			Option::get(static::MODULE_ID, MartaRegistrationDefault::OPTION_NAME, 'N') === 'N'
			|| !Restriction::getInstance()->isAvailable()
		)
		{
			return __CLASS__ . '::' . __FUNCTION__ . '();';
		}

		self::activateMartaAgent();

		$aiBot = ServiceLocator::getInstance()->get(AiBot::class);
		if (!$aiBot->isRegistered())
		{
			return __CLASS__ . '::' . __FUNCTION__ . '();';
		}

		return '';
	}

	/**
	 * Runs the existing activation path, including the onboarding trigger registry, and reports
	 * the confirmed registration state. The option is neither read nor written here.
	 *
	 * The availability guard is asked here too, not only by the caller: the method is public and
	 * registers a bot, so a portal the module is unavailable on must stay without one whatever the
	 * caller believes about it.
	 */
	public static function activateMarta(): bool
	{
		if (!Restriction::getInstance()->isAvailable())
		{
			return false;
		}

		self::activateMartaAgent();

		return ServiceLocator::getInstance()->get(AiBot::class)->isRegistered();
	}

	protected static function activateMartaAgent(): void
	{
		// register() is idempotent and heals partial registrations (command, events),
		// so it is called unconditionally; a pre-check would hide lost registrations.
		$aiBot = ServiceLocator::getInstance()->get(AiBot::class);
		if ($aiBot->register())
		{
			static::registerMartaTriggersAgent();
		}
	}

	protected static function registerMartaTriggersAgent(): void
	{
		foreach (self::getTriggersToRegister() as $registration)
		{
			TriggerRegistry::register($registration);
		}
	}

	public static function registerLaunchBannerTriggersAgent(): string
	{
		if (!\Bitrix\Main\Loader::includeModule('aiassistant'))
		{
			return __METHOD__ . '();';
		}

		foreach (self::getLaunchBannerTriggers() as $registration)
		{
			TriggerRegistry::register($registration);
		}

		return '';
	}

	/**
	 * @return TriggerRegistration[]
	 */
	private static function getTriggersToRegister(): array
	{
		return [
			new TriggerRegistration(
				className: FirstMsgCRMAction::class,
				moduleName: 'aiassistant',
				modulesForStart: [new ModuleTriggerDto(ModulesEnum::Crm)],
				priority: 1100,
				userLockTime: 120,
				restartRule: RestartRuleEnum::NextDay,
				restartTimeValue: 3,
			),
			new TriggerRegistration(
				className: FirstMsgAfterCRMAction::class,
				moduleName: 'aiassistant',
				modulesForStart: [new ModuleTriggerDto(ModulesEnum::ALL)],
				priority: 1050,
				userLockTime: 60,
			),
			new TriggerRegistration(
				className: FirstMsgWithWidgetAction::class,
				moduleName: 'aiassistant',
				modulesForStart: [new ModuleTriggerDto(ModulesEnum::ALL)],
				priority: 1000,
				userLockTime: 60,
			),
			new TriggerRegistration(
				className: FirstMsgAction::class,
				moduleName: 'aiassistant',
				modulesForStart: [new ModuleTriggerDto(ModulesEnum::ALL)],
				priority: 1000,
				userLockTime: 60,
			),
			new TriggerRegistration(
				className: FirstDealAction::class,
				moduleName: 'aiassistant',
				modulesForStart: [new ModuleTriggerDto(ModulesEnum::Crm, '/crm/deal/list/')],
				accessCodes: [],
				priority: 1200,
				userLockTime: 60,
			),
			new TriggerRegistration(
				className: FirstMsgMobileAction::class,
				moduleName: 'aiassistant',
				modulesForStart: [new ModuleTriggerDto(ModulesEnum::ALL)],
				priority: 950,
				userLockTime: 60,
			),
			...self::getLaunchBannerTriggers(),
		];
	}

	/**
	 * @return TriggerRegistration[]
	 */
	private static function getLaunchBannerTriggers(): array
	{
		return [
			new TriggerRegistration(
				className: FileLaunchBannerAction::class,
				moduleName: 'aiassistant',
				modulesForStart: [],
				accessCodes: [],
			),
			new TriggerRegistration(
				className: ImageLaunchBannerAction::class,
				moduleName: 'aiassistant',
				modulesForStart: [],
				accessCodes: [],
			),
			new TriggerRegistration(
				className: LaunchBannerTasksAction::class,
				moduleName: 'aiassistant',
				modulesForStart: [],
			),
			new TriggerRegistration(
				className: LaunchBannerCrmAction::class,
				moduleName: 'aiassistant',
				modulesForStart: [],
			),
		];
	}
}
