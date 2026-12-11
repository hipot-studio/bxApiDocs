<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Bitrix24;

use Bitrix\Bitrix24\Feature;
use Bitrix\Main\Loader;

/**
 * The single point CRM V2 asks the cloud platform whether the tariff of the portal opens the call tracking.
 *
 * The platform is an optional dependency: a self-hosted portal has none, and the call tracking is then open -
 * the conclusion the pool screen of legacy reaches by asking the feature only when the platform is there.
 *
 * The gateway answers and never refuses: turning a closed tariff into a refusal belongs to the scenario that
 * asked.
 *
 * The class is open for the tests alone: the answer of the platform is checked on a portal without one.
 *
 * @internal
 */
class CallTrackingTariffGateway
{
	private const MODULE_ID = 'bitrix24';
	private const FEATURE_ID = 'crm_tracking_call';

	public function isAvailable(): bool
	{
		if (!$this->isPlatformAvailable())
		{
			return true;
		}

		return $this->isFeatureEnabled(self::FEATURE_ID);
	}

	protected function isPlatformAvailable(): bool
	{
		return Loader::includeModule(self::MODULE_ID);
	}

	protected function isFeatureEnabled(string $featureId): bool
	{
		return (bool)Feature::isFeatureEnabled($featureId);
	}
}
