<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Service\Rest;

/**
 * Whether document contractors come from an external provider (CRM) instead of `b_catalog_contractor`.
 */
interface ContractorProviderStateInterface
{
	public function isProviderActive(): bool;
}
