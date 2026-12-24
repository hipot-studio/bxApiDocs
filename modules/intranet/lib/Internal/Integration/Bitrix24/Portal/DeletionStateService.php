<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Bitrix24\Portal;

use Bitrix\Bitrix24\Public\Dto\Portal\DeletionState;
use Bitrix\Bitrix24\Public\Provider\Portal\DeletionStateProvider;
use Bitrix\Main\Loader;

class DeletionStateService
{
	public function getState(?int $verificationUserId = null): ?DeletionState
	{
		return $this->isAvailable() ? $this->getProvider()->getState($verificationUserId) : null;
	}

	public function isAllowedByLicense(): bool
	{
		return $this->isAvailable() && $this->getProvider()->isAllowedByLicense();
	}

	protected function isAvailable(): bool
	{
		return Loader::includeModule('bitrix24') && class_exists(DeletionStateProvider::class);
	}

	protected function getProvider(): DeletionStateProvider
	{
		return new DeletionStateProvider();
	}
}
