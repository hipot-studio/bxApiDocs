<?php

namespace Bitrix\TasksMobile\Controller;

use Bitrix\Main\Config\Feature;
use Bitrix\TasksMobile\Public\Feature\UnifiedFiltersFlag;

class Settings extends Base
{
	protected function getQueryActionNames(): array
	{
		return [
			'isBetaAvailable',
			'isBetaActive',
			'isUnifiedFiltersEnabled',
		];
	}

	public function isBetaAvailableAction(): bool
	{
		return \Bitrix\TasksMobile\Settings::getInstance()->isBetaAvailable();
	}

	public function isBetaActiveAction(): bool
	{
		return \Bitrix\TasksMobile\Settings::getInstance()->isBetaActive();
	}

	public function activateBetaAction(): void
	{
		\Bitrix\TasksMobile\Settings::getInstance()->activateBeta();
	}

	public function deactivateBetaAction(): void
	{
		\Bitrix\TasksMobile\Settings::getInstance()->deactivateBeta();
	}

	/**
	 * @ajaxAction tasksmobile.Settings.isUnifiedFiltersEnabled
	 * @return bool
	 */
	public function isUnifiedFiltersEnabledAction(): bool
	{
		return Feature::isEnabled(UnifiedFiltersFlag::class);
	}
}
