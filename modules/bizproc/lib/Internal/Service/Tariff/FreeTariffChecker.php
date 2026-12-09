<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Tariff;

use Bitrix\Main\Loader;

/**
 * Not final: tests replace the service in the locator with a descendant.
 */
class FreeTariffChecker
{
	public const SERVICE_ID = 'bizproc.service.tariff.freeTariffChecker';

	public function isFree(): bool
	{
		return Loader::includeModule('bitrix24') && \CBitrix24::isFreeLicense();
	}
}
