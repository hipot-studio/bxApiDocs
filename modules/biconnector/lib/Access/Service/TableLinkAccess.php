<?php

namespace Bitrix\BIConnector\Access\Service;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Public\Provider\RowRule\RowRuleAccessProvider;
use Bitrix\Intranet\Settings\Tools\ToolsManager;
use Bitrix\Main\Loader;

/**
 * Who may read and change the links between table rows, in every place they are read and changed.
 *
 * The flag of the links is checked by the callers before these rights. The right to the row rules is the one of
 * their grid: the access to BI Builder, the analyst workspace and the right to the rules together.
 */
class TableLinkAccess
{
	private readonly RowRuleAccessProvider $rowRules;

	public function __construct(?RowRuleAccessProvider $rowRules = null)
	{
		$this->rowRules = $rowRules ?? new RowRuleAccessProvider();
	}

	/**
	 * The links are read by whoever manages the row rules or arranges the table groups: the popup of a group shows
	 * them to the one who arranges the groups without the right to the rules as well.
	 */
	public function canRead(int $userId): bool
	{
		return $this->rowRules->canManage($userId)
			|| $this->check($userId, ActionDictionary::ACTION_BIC_TABLE_GROUP_MANAGE)
		;
	}

	/**
	 * The selectors of the window of a link: the right of canRead(), where the one who arranges the groups needs
	 * the access to BI Builder as well, the pre-filter of the controllers asks it of everybody else. The selectors
	 * have no pre-filter, so BI Builder of the tariff and the tool of the portal are asked here as the pre-filter
	 * BIConstructorAccess asks them.
	 */
	public function canReadInSelector(int $userId): bool
	{
		if (!self::isBuilderAvailable())
		{
			return false;
		}

		return $this->rowRules->canManage($userId)
			|| (
				$this->check($userId, ActionDictionary::ACTION_BIC_ACCESS)
				&& $this->check($userId, ActionDictionary::ACTION_BIC_TABLE_GROUP_MANAGE)
			)
		;
	}

	/**
	 * Any change of the links in the popup of a group of the dataset list.
	 */
	public function canEditInGroup(int $userId): bool
	{
		return $this->check($userId, ActionDictionary::ACTION_BIC_TABLE_GROUP_MANAGE)
			&& $this->rowRules->canManage($userId)
		;
	}

	/**
	 * Removing or changing a link: it takes the restriction off the rows of the child table.
	 */
	public function canWiden(int $userId): bool
	{
		return $this->check($userId, ActionDictionary::ACTION_BIC_SETTINGS_EDIT_TABLE_RIGHTS);
	}

	/**
	 * Any change of the links by the common save of the rights slider.
	 */
	public function canEditInSlider(int $userId): bool
	{
		return $this->check($userId, ActionDictionary::ACTION_BIC_SETTINGS_EDIT_TABLE_RIGHTS);
	}

	private static function isBuilderAvailable(): bool
	{
		return Feature::isBuilderEnabled()
			&& (!Loader::includeModule('intranet') || ToolsManager::getInstance()->checkAvailabilityByToolId('crm_bi'))
		;
	}

	private function check(int $userId, string $action): bool
	{
		return $userId > 0 && AccessController::getInstance($userId)->check($action);
	}
}
