<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\Public\Feature;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * JN section "My activities" in place of the legacy webview pages.
 */
final class MyActivitiesFlag extends AbstractFlag
{
	// Both mobile menus (MenuListCache and the legacy "more" component) are cached under this tag.
	private const MENU_CACHE_TAG = 'bitrix24_left_menu';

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
		Application::getInstance()->getTaggedCache()->clearByTag(self::MENU_CACHE_TAG);
	}
}
