<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Config;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\ModuleManager;

/**
 * Answers whether the Marta bot is supposed to be registered on this portal.
 *
 * Two layers on purpose: the decision is a pure function of zone, cloud flag, the value actually
 * stored in the database and the BitrixGPT flag of the portal, so the whole matrix of portals is
 * provable without a stand, while reading the environment stays a thin wrapper around it.
 *
 * The class only answers the question. Registration itself and the write of the option belong
 * to the watchdog agent.
 *
 * @see \Bitrix\AiAssistant\Agents\MartaRegistrationWatchdog
 */
final class MartaRegistrationDefault
{
	public const OPTION_NAME = 'marta_registration_enabled';
	public const ENABLED_VALUE = 'Y';

	private const MODULE_ID = 'aiassistant';
	private const DEFAULT_ZONE = 'ru';
	private const CLOUD_MODULE_ID = 'bitrix24';

	public static function shouldRegister(): bool
	{
		if (!Restriction::getInstance()->isAvailable())
		{
			return false;
		}

		return self::isRegistrationExpected(
			self::getPortalZone(),
			self::isCloudPortal(),
			self::getSavedOptionValue(),
			Feature::getInstance()->isBitrixGptV2EnabledForPortal(),
		);
	}

	/**
	 * The value as it is stored: `null` means there is no row at all, and that is the only state
	 * the default may act upon. An explicit 'N' of an administrator is never overridden.
	 *
	 * The scope is global on purpose: the option is written globally, and the default site scope
	 * would report an existing row as `null` on any hit that carries a site context.
	 */
	public static function getSavedOptionValue(): ?string
	{
		return Option::getRealValue(self::MODULE_ID, self::OPTION_NAME, siteId: '');
	}

	/**
	 * A portal switched to BitrixGPT answers through the copilot bot, so it never expects Marta -
	 * not even under an explicit 'Y' stored before the switch.
	 */
	public static function isRegistrationExpected(
		?string $portalZone,
		bool $isCloudPortal,
		?string $savedValue,
		bool $isBitrixGptPortal = false,
	): bool
	{
		if ($isBitrixGptPortal)
		{
			return false;
		}

		return $savedValue === self::ENABLED_VALUE
			|| self::isDefaultApplicable($portalZone, $isCloudPortal, $savedValue);
	}

	public static function isDefaultApplicable(?string $portalZone, bool $isCloudPortal, ?string $savedValue): bool
	{
		return $savedValue === null && $isCloudPortal && self::isDefaultZone($portalZone);
	}

	/**
	 * An undefined zone is deliberately not read as the default one: the rule needs a positive
	 * answer, otherwise a portal of an unknown zone would get Marta by default.
	 */
	private static function isDefaultZone(?string $portalZone): bool
	{
		return strtolower(trim((string)$portalZone)) === self::DEFAULT_ZONE;
	}

	private static function getPortalZone(): ?string
	{
		return Application::getInstance()->getLicense()->getRegion();
	}

	private static function isCloudPortal(): bool
	{
		return ModuleManager::isModuleInstalled(self::CLOUD_MODULE_ID);
	}
}
