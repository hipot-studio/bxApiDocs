<?php

declare(strict_types=1);

namespace Bitrix\Disk\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

final class FilesTerminologyFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}

	protected function onEnable(): void
	{
		$this->clearMenuCache();
	}

	protected function onDisable(): void
	{
		$this->clearMenuCache();
	}

	private function clearMenuCache(): void
	{
		global $CACHE_MANAGER;

		$CACHE_MANAGER->ClearByTag('bitrix24_left_menu');
		$CACHE_MANAGER->CleanDir('menu');
		\CBitrixComponent::clearComponentCache('bitrix:menu');
	}
}
