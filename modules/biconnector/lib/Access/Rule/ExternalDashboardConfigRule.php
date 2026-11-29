<?php

namespace Bitrix\BIConnector\Access\Rule;

use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Service\SourceAccessService;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\Main\Access\AccessibleItem;

final class ExternalDashboardConfigRule extends BaseRule
{
	/**
	 * Check access permission.
	 * @param AccessibleItem|null $item
	 * @param null $params
	 *
	 * @return bool
	 */
	public function execute(?AccessibleItem $item = null, $params = null): bool
	{
		if (!Feature::isExternalEntitiesEnabled())
		{
			return false;
		}

		$sourceAccessService = SourceAccessService::getInstance();
		if ($sourceAccessService->isEnabled())
		{
			$userId = $this->user->getUserId();

			return $sourceAccessService->canAddExternalData($userId)
				|| !empty($sourceAccessService->filterUsable($sourceAccessService->getAxisSourceIds(), $userId))
				|| $this->canViewTables($item, $params)
			;
		}

		return parent::execute($item, $params);
	}

	/**
	 * The workspace also lists the tables, system ones included: a person who may work with some table keeps
	 * the entry without any source, whether a group or a cell of a single table gives the right.
	 * Without the table axis the old right of the workspace answers, as before.
	 */
	private function canViewTables(?AccessibleItem $item, $params): bool
	{
		if (!Feature::isTablePermissionsEnabled())
		{
			return parent::execute($item, $params);
		}

		$actions = [
			ActionDictionary::ACTION_BIC_TABLE_VIEW,
			ActionDictionary::ACTION_BIC_TABLE_EDIT,
			ActionDictionary::ACTION_BIC_TABLE_EXPORT,
		];
		foreach ($actions as $action)
		{
			if (
				!empty($this->controller->getAllowedGroupValue($action))
				|| !empty($this->controller->getAllowedTableValue($action))
			)
			{
				return true;
			}
		}

		return false;
	}
}
