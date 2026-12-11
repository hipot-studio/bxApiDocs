<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Integration\Bitrix24;

use Bitrix\Main\Loader;

final class LicenseProvider
{
	private readonly bool $isModuleIncluded;

	public function __construct()
	{
		$this->isModuleIncluded = Loader::includeModule('bitrix24');
	}

	public function isFree(): bool
	{
		return $this->isModuleIncluded && \CBitrix24::isFreeLicense();
	}
}
