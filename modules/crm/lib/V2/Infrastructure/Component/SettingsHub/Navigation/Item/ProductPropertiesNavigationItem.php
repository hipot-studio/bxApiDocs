<?php

namespace Bitrix\Crm\V2\Infrastructure\Component\SettingsHub\Navigation\Item;

use Bitrix\Crm\Service\Router;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\V2\Infrastructure\Component\SettingsHub\Navigation\SettingsHubUrlNavigationItem;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Uri;

Loc::loadMessages(__FILE__);

final class ProductPropertiesNavigationItem implements SettingsHubUrlNavigationItem
{
	public function __construct(
		private bool $isCatalogAvailable,
		private bool $canReadCatalog,
		private bool $areRequiredModulesAvailable,
		private Router $router,
	)
	{
	}

	public function id(): string
	{
		return 'product-properties';
	}

	public function isVisible(UserPermissions $permissions): bool
	{
		return $permissions->isCrmAdmin() && $this->isCatalogAvailable && $this->canReadCatalog;
	}

	public function checkAvailability(UserPermissions $permissions): Result
	{
		if (!$this->areRequiredModulesAvailable)
		{
			return (new Result())->addError(
				new Error(
					Loc::getMessage('CRM_SETTINGS_HUB_NAVIGATION_PRODUCT_PROPERTIES_MODULES'),
					'CRM_SETTINGS_HUB_NAVIGATION_PRODUCT_PROPERTIES_MODULES',
				),
			);
		}

		return new Result();
	}

	public function url(): ?Uri
	{
		return $this->router->getProductPropertyListUrl();
	}
}
