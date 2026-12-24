<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Operation\DataConnection;

use Bitrix\Main\Loader;

class PortalIdentity
{
	public function getPortalKey(): ?string
	{
		$value = $this->read();

		return is_string($value) && $value !== '' ? $value : null;
	}

	protected function read(): mixed
	{
		return Loader::includeModule('rest') ? \CRestUtil::getMemberId() : null;
	}
}
