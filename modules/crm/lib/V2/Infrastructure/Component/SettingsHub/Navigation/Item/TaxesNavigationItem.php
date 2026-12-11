<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\SettingsHub\Navigation\Item;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\V2\Infrastructure\Component\SettingsHub\Navigation\SettingsHubUrlNavigationItem;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Uri;

Loc::loadMessages(__FILE__);

final class TaxesNavigationItem implements SettingsHubUrlNavigationItem
{
	public function __construct(
		private bool $isCatalogAvailable,
		private bool $canEditVat,
		private bool $areRequiredModulesAvailable,
	)
	{
	}

	public function id(): string
	{
		return 'taxes';
	}

	public function isVisible(UserPermissions $permissions): bool
	{
		return $permissions->isCrmAdmin() && $this->isCatalogAvailable && $this->canEditVat;
	}

	public function checkAvailability(UserPermissions $permissions): Result
	{
		if (!$this->areRequiredModulesAvailable)
		{
			return (new Result())->addError(
				new Error(
					Loc::getMessage('CRM_SETTINGS_HUB_NAVIGATION_TAXES_MODULES'),
					'CRM_SETTINGS_HUB_NAVIGATION_TAXES_MODULES',
				),
			);
		}

		return new Result();
	}

	public function url(): ?Uri
	{
		return Container::getInstance()->getRouter()->getTaxGridUrl();
	}
}
