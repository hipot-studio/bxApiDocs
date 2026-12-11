<?php

namespace Bitrix\Crm\V2\Infrastructure\Component\SettingsHub\Navigation\Item;

use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\V2\Infrastructure\Component\SettingsHub\Navigation\SettingsHubUrlNavigationItem;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Uri;

final class RequisiteTemplatesNavigationItem implements SettingsHubUrlNavigationItem
{
	public function __construct(private readonly ?Uri $pageUrl)
	{
	}

	public function id(): string
	{
		return 'requisite-templates';
	}

	public function isVisible(UserPermissions $permissions): bool
	{
		return $permissions->isCrmAdmin();
	}

	public function checkAvailability(UserPermissions $permissions): Result
	{
		return new Result();
	}

	public function url(): ?Uri
	{
		return $this->pageUrl;
	}
}
