<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24;

use Bitrix\Bitrix24\License;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;

class PortalIntegrator
{
	/**
	 * @return array{id: ?int}
	 */
	public function get(): array
	{
		$id = $this->readLicensePartnerId();

		return ['id' => $id > 0 ? $id : null];
	}

	protected function readLicensePartnerId(): int
	{
		return Loader::includeModule('bitrix24')
			? License::getCurrent()->getPartnerId()
			: Application::getInstance()->getLicense()->getPartnerId()
		;
	}
}
