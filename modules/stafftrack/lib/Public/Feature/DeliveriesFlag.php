<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Feature;

use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\StaffTrack\Internal\Integration\Crm\CrmApiAvailability;

class DeliveriesFlag extends AbstractFlag
{
	public function getRequirements(): array
	{
		return [
			fn(): bool => $this->crmApi()->isAvailable(),
		];
	}

	protected function crmApi(): CrmApiAvailability
	{
		return new CrmApiAvailability();
	}

	protected function onEnable(): void
	{
		$this->clearMenuCache();
	}

	protected function onDisable(): void
	{
		$this->clearMenuCache();
	}

	protected function clearMenuCache(): void
	{
		global $CACHE_MANAGER;

		$CACHE_MANAGER->ClearByTag('bitrix24_left_menu');
		$CACHE_MANAGER->CleanDir('menu');
		$this->clearComponentCache('bitrix:menu');
	}

	protected function clearComponentCache(string $componentName): void
	{
		\CBitrixComponent::clearComponentCache($componentName);
	}
}
