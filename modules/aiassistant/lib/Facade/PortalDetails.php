<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Facade;

use Bitrix\Bitrix24\License;
use Bitrix\Bitrix24\Public\Provider\License\VibePlusPolicyProvider;
use Bitrix\Main\Application;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use CBitrix24;
use Psr\Log\NullLogger;

class PortalDetails
{
	private const VIBE_PLUS_LICENSE_TYPE_SUFFIX = '_vibe';
	private const DEMO_LICENSE_TYPE = 'demo';
	private const VIBE_PLUS_LOGGER_ID = 'aiassistant.vibe_plus.runtime_state';

	private static bool $missingVibePlusPolicyProviderWarningLogged = false;

	/**
	 * Returns code of portal's zone.
	 *
	 * @return string
	 */
	public static function getPortalZone(): string
	{
		return Application::getInstance()->getLicense()->getRegion() ?? 'ru';
	}

	public static function getLicenseType(): ?string
	{
		if (Loader::includeModule('bitrix24'))
		{
			return CBitrix24::getLicenseType() ?: null;
		}

		return null;
	}

	public static function isBox(): bool
	{
		return !ModuleManager::isModuleInstalled('bitrix24')
			|| !Loader::includeModule('bitrix24');
	}

	public static function getDbName(): ?string
	{
		return \defined('BX24_DB_NAME') && \is_string(BX24_DB_NAME) ? BX24_DB_NAME : null;
	}

	public static function isVibePlusTariffLineAvailable(): bool
	{
		return self::getVibePlusPolicyProvider()?->isActive() ?? false;
	}

	public static function isCurrentEditionActive(): bool
	{
		$licenseType = self::getLicenseType();

		return $licenseType !== null
			&& ($licenseType !== self::DEMO_LICENSE_TYPE || License::getCurrent()->getDemo()->isActive());
	}

	public static function isOnVibePlus(): bool
	{
		$licenseType = self::getLicenseType();

		return $licenseType !== null && self::isVibePlusLicenseType($licenseType);
	}

	/**
	 * Vibe+ edition is either a paid `*_vibe` one or the classic demo, which plays
	 * the role of the trial edition in the Vibe+ line-up.
	 *
	 * Line-up membership only, meant for choosing the wording: this is NOT the "unlimited AI"
	 * feature. The two sets differ both ways - `basic_vibe` belongs to the line-up without
	 * unlimited AI, `nfr` has unlimited AI outside the line-up - so quota decisions must read
	 * the `ai_unlimited_by_version` feature instead.
	 */
	public static function isVibePlusLicenseType(string $licenseType): bool
	{
		return str_ends_with($licenseType, self::VIBE_PLUS_LICENSE_TYPE_SUFFIX)
			|| $licenseType === self::DEMO_LICENSE_TYPE;
	}

	public static function isDemoAvailable(): bool
	{
		if (!Loader::includeModule('bitrix24'))
		{
			return false;
		}

		return License::getCurrent()->getDemo()->isAvailable();
	}

	private static function getVibePlusPolicyProvider(): ?VibePlusPolicyProvider
	{
		if (!Loader::includeModule('bitrix24'))
		{
			return null;
		}

		// bitrix24 is updated independently, so an older one may not carry the Vibe+ line-up yet
		if (!class_exists(VibePlusPolicyProvider::class))
		{
			if (!self::$missingVibePlusPolicyProviderWarningLogged)
			{
				$logger = (new LoggerFactory())->createById(self::VIBE_PLUS_LOGGER_ID) ?? new NullLogger();
				$logger->warning('Vibe+ policy provider is unavailable; limit messages keep the current behaviour.');
				self::$missingVibePlusPolicyProviderWarningLogged = true;
			}

			return null;
		}

		return new VibePlusPolicyProvider();
	}
}