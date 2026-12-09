<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Service\Contractor;

use Bitrix\Catalog\v2\Contractor\Provider\Manager;

final class ContractorProviderService
{
	public function hasActiveProvider(): bool
	{
		return Manager::isActiveProviderExists();
	}

	/**
	 * Starts the migration of contractors to the provider while it is not completed; until then returns false.
	 */
	public function isStoreDocumentProvidedBy(string $moduleId): bool
	{
		return Manager::isActiveProviderByModule(Manager::PROVIDER_STORE_DOCUMENT, $moduleId);
	}
}
