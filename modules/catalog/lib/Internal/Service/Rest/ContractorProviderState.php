<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Service\Rest;

use Bitrix\Catalog\Internal\Service\Contractor\ContractorProviderService;

final class ContractorProviderState implements ContractorProviderStateInterface
{
	public function isProviderActive(): bool
	{
		return (new ContractorProviderService())->hasActiveProvider();
	}
}
