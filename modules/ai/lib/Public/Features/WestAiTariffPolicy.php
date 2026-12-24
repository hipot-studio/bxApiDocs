<?php

declare(strict_types=1);

namespace Bitrix\AI\Public\Features;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Config\Feature\Context;

/**
 * Feature flag of the West AI tariff policy: monthly quotas of Essentials and Vibe+, an honest
 * accounting failure and the Vibe+ upgrade state.
 *
 * The code of the feature is the fully qualified name of this class. It is a portal flag: it is
 * read without a user, so every user of the portal gets the same policy.
 *
 * Not released yet, so it ships disabled and has no updater.
 */
final class WestAiTariffPolicy extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}

	public static function isActive(): bool
	{
		return Feature::isEnabled(self::class, new Context());
	}
}
