<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Rest\Service;

/**
 * Tariff availability of the function `bizproc` for the REST V3 methods of the module.
 *
 * Not final: tests replace the service in the locator with a descendant.
 */
class TariffGate
{
	public const SERVICE_ID = 'bizproc.rest.tariff';

	public function isAvailable(): bool
	{
		return \CBPRuntime::isFeatureEnabled('bizproc');
	}
}
