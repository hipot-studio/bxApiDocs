<?php

namespace Bitrix\BIConnector\Access\Table;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;

/**
 * Chart data export rights of an employee, as the portal passes them to Superset in the guest token and in the
 * login JWT. Superset never asks the portal for them.
 *
 * With the table permission axis off the rights are ['axis' => false] and Superset applies no table limits;
 * with the axis on they are built by ExportRights from the codes the access rules allow.
 */
final class ExportRightsService
{
	/**
	 * Rights of the current user while the chart data export feature is on.
	 *
	 * @return array|null Null when the feature is off, there is no user, or the rights cannot be resolved:
	 *         without rights Superset shows no export at all.
	 */
	public function getForCurrentUser(): ?array
	{
		if (!Feature::isChartDataExportEnabled())
		{
			return null;
		}

		$userId = (int)CurrentUser::get()->getId();

		return $userId > 0 ? $this->getForUser($userId) : null;
	}

	/**
	 * @param int $userId
	 * @return array|null Null when the rights cannot be resolved or do not fit into the token.
	 */
	public function getForUser(int $userId): ?array
	{
		if (!Feature::isTablePermissionsEnabled())
		{
			return ['axis' => false];
		}

		try
		{
			$controller = AccessController::getInstance($userId);

			return ExportRights::build(
				$controller->getAllowedTableValue(ActionDictionary::ACTION_BIC_TABLE_VIEW),
				$controller->getAllowedTableValue(ActionDictionary::ACTION_BIC_TABLE_EXPORT),
			);
		}
		catch (\Throwable $exception)
		{
			// Defensive: the same tables are read when the report itself is checked, which fails first
			Logger::logErrors([new Error('Export rights are unavailable: ' . $exception->getMessage())]);

			return null;
		}
	}
}
