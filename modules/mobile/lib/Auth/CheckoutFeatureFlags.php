<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Auth;

use Bitrix\Main\Config\Feature;
use Bitrix\Mobile\Public\Feature\AppFontSizeSystemFlag;

/**
 * Values of featureFlags shared by the checkout and guest checkout responses.
 */
final class CheckoutFeatureFlags
{
	/** Read by the iOS app by name: rename only together with the app. */
	public const APP_FONT_SIZE_SYSTEM = 'app_font_size_system';

	public static function isAppFontSizeSystemEnabled(): bool
	{
		return Feature::isEnabled(AppFontSizeSystemFlag::class);
	}
}
