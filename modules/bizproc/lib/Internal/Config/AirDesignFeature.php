<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Config;

/**
 * The single gate of the Air view of the screens and the only place of its rule: the Air site template.
 * A screen asks it once per request and passes the answer on to its view.
 */
final class AirDesignFeature
{
	private static ?\Closure $templateProbe = null;

	public static function isEnabled(): bool
	{
		return self::isAirTemplate();
	}

	public static function isAirTemplate(): bool
	{
		if (self::$templateProbe !== null)
		{
			return (bool)(self::$templateProbe)();
		}

		return defined('AIR_SITE_TEMPLATE') && AIR_SITE_TEMPLATE;
	}

	/**
	 * A test cannot take a defined constant back, so it answers for the template through the probe instead;
	 * null restores the check of AIR_SITE_TEMPLATE.
	 *
	 * @internal tests
	 */
	public static function setTemplateProbe(?\Closure $probe): void
	{
		self::$templateProbe = $probe;
	}
}
