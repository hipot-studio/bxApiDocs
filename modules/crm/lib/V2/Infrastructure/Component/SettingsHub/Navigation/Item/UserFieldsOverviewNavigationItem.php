<?php

namespace Bitrix\Crm\V2\Infrastructure\Component\SettingsHub\Navigation\Item;

use Bitrix\Crm\Service\Router;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\Service\UserPermissions\ConfigurationCallSite;
use Bitrix\Crm\Service\UserPermissions\ConfigurationScope;
use Bitrix\Crm\V2\Infrastructure\Component\SettingsHub\Navigation\SettingsHubUrlNavigationItem;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Uri;

Loc::loadMessages(__FILE__);

final class UserFieldsOverviewNavigationItem implements SettingsHubUrlNavigationItem
{
	public function __construct(private Router $router)
	{
	}

	public function id(): string
	{
		return 'user-fields-overview';
	}

	public function isVisible(UserPermissions $permissions): bool
	{
		$configuration = $permissions->configuration();
		$scope = ConfigurationScope::ofCrm();

		return $configuration->canManageFields(ConfigurationCallSite::CrmConfigsComponent, $scope)
			|| $configuration->canDeleteFields(ConfigurationCallSite::CrmConfigsComponent, $scope);
	}

	public function checkAvailability(UserPermissions $permissions): Result
	{
		$configuration = $permissions->configuration();
		$scope = ConfigurationScope::ofCrm();

		if (
			!$configuration->canManageFields(ConfigurationCallSite::FieldsListComponent, $scope)
			&& !$configuration->canDeleteFields(ConfigurationCallSite::FieldsListComponent, $scope)
		)
		{
			return (new Result())->addError(
				new Error(
					Loc::getMessage('CRM_SETTINGS_HUB_NAVIGATION_USER_FIELDS_OVERVIEW_ACCESS'),
					'CRM_SETTINGS_HUB_NAVIGATION_USER_FIELDS_ACCESS',
				),
			);
		}

		return new Result();
	}

	public function url(): ?Uri
	{
		return $this->router->getUserFieldOverviewUrl();
	}
}
