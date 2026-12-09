<?php

namespace Bitrix\Sale\PaySystem\SberB2b;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Release flag of the Sber B2B (SBP) pay system.
 * Check it with Feature::isEnabled(FeatureFlag::class).
 */
final class FeatureFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}
