<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item\ExternalToken;

use Bitrix\Vibecodeconnector\Internal\Service\App\AppApiKeyVersion;

final class RevokeAllCatalogItemExternalTokensCommandHandler
{
	public function __construct(
		private readonly AppApiKeyVersion $keyVersion = new AppApiKeyVersion(),
	)
	{
	}

	public function __invoke(RevokeAllCatalogItemExternalTokensCommand $command): void
	{
		$this->keyVersion->raise();
	}
}
