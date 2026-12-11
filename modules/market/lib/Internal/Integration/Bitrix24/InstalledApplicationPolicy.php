<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Integration\Bitrix24;

use Bitrix\Bitrix24\Public\Provider\License\VibePlusPolicyProvider;
use Bitrix\Main\Loader;

class InstalledApplicationPolicy
{
	public function isActive(): bool
	{
		try
		{
			return $this->isAvailable() && $this->readPolicy();
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	protected function isAvailable(): bool
	{
		return Loader::includeModule('bitrix24')
			&& class_exists(VibePlusPolicyProvider::class)
			&& method_exists(VibePlusPolicyProvider::class, 'isActive');
	}

	protected function readPolicy(): bool
	{
		return (new VibePlusPolicyProvider())->isActive();
	}
}
