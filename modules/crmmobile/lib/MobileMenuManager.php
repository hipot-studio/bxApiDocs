<?php

namespace Bitrix\CrmMobile;

use Bitrix\CrmMobile\Public\Menu\MyActivitiesMenuItem;
use Bitrix\Intranet\Settings\Tools\ToolsManager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Mobile\Menu\Manager\MobileMenuManager as BaseMobileMenuManager;
use Bitrix\Mobile\Menu\MenuList;
use Bitrix\Mobile\Menu\Analytics;

class MobileMenuManager extends BaseMobileMenuManager
{
	public static function onMobileMenuStructureBuilt(array $menu, mixed $context): array
	{
		if (
			self::isToolAvailable('crm')
			&& (
				// @phpstan-ignore function.alreadyNarrowedType (the crm of the portal may predate the method)
				method_exists(\Bitrix\Crm\Service\UserPermissions::class, 'entityType')
					? \Bitrix\Crm\Service\Container::getInstance()->getUserPermissions()->entityType()->canReadSomeItemsInCrmOrAutomatedSolutions()
					: \CCrmPerms::IsAccessEnabled()
			)
		)
		{
			$activityItem = self::prepareActivityItem();

			$menu =  self::addMenuItem($menu, MenuList::SECTION_CRM, $activityItem);
		}

		return $menu;
	}

	private static function prepareActivityItem(): array
	{
		$title = Loc::getMessage('MENU_CRM_SECTION_ACTIVITY');
		$onClick = MyActivitiesMenuItem::getOnClick((string)$title);

		$entryPoint = $onClick !== null ? ['onclick' => $onClick] : ['url' => '/mobile/crm/activity/list.php'];
		$params = $entryPoint + [
			'id' => 'crm_activity_list',
			'analytics' => Analytics::crmActivity(),
		];

		return [
			'id' => 'activity',
			'sort' => 300,
			'title' => $title,
			'imageName' => 'my_deals',
			'counter' => 'activity',
			'params' => $params,
		];
	}

	private static function isToolAvailable(string $toolId): bool
	{
		if (Loader::includeModule('intranet'))
		{
			return ToolsManager::getInstance()->checkAvailabilityByToolId($toolId);
		}

		return true;
	}
}
