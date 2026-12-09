<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\Catalog\Item\ExternalToken;

use Bitrix\Main;

final class RevokeAllCatalogItemExternalTokensCommand extends Main\Command\AbstractCommand
{
	protected function execute(): Main\Result
	{
		(new RevokeAllCatalogItemExternalTokensCommandHandler())($this);

		return new Main\Result();
	}
}
