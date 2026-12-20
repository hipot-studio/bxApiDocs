<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Bitrix24;

use Bitrix\Bitrix24\Service\PortalSettings;
use Bitrix\Main\Loader;

class CreatorEmailConfirmationService
{
	public function isCloud(): bool
	{
		return $this->includeModule();
	}

	public function getCreatorId(): int
	{
		return $this->getPortalSettings()->portalCreatorSettings()->getCreatorId();
	}

	public function isConfirmed(): bool
	{
		return $this->getPortalSettings()->getCreatorEmailConfirmation()->isConfirmed();
	}

	protected function includeModule(): bool
	{
		return Loader::includeModule('bitrix24');
	}

	protected function getPortalSettings(): PortalSettings
	{
		return PortalSettings::getInstance();
	}
}
