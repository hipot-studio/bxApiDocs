<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Integration\Bitrix24;

use Bitrix\Bitrix24\Integrator;
use Bitrix\Main\Loader;

final class IntegratorProvider
{
	/**
	 * Returns active integrator IDs when the cloud module is available.
	 *
	 * @return array
	 */
	public function getIds(): array
	{
		return Loader::includeModule('bitrix24') ? Integrator::getIntegratorsId() : [];
	}
}
