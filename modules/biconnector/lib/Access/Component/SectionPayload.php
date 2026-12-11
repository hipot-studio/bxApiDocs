<?php

namespace Bitrix\BIConnector\Access\Component;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Component\PermissionSection\SectionSet;
use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Service\TableGroupService;
use Bitrix\BIConnector\Access\Service\TableLinkAccess;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardGroupTable;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkReadService;

/**
 * Data of the groups the sections of the rights screen draw.
 *
 * Assembled by the component at the entry; the matrix is redrawn after a save from the answer of the
 * save itself, so the catalog is never sent a second time.
 */
final class SectionPayload
{
	public function __construct(
		private readonly SectionSet $sections,
		private readonly ?TableLinkReadService $tableLinks = null,
	)
	{
	}

	/**
	 * Keys of both axes are always present and the axis nobody draws stays empty: the template and
	 * the client read them whatever the sections of the person are.
	 *
	 * The catalog of an axis costs a read of its own, so it is asked for only where its section is
	 * editable: a person who may not set up the section gets the empty keys and no query behind them.
	 *
	 * The links between table rows mark the rows of every section, the read only ones included, so they come to
	 * whoever opens the screen, whatever his sections are; without the flag of the links neither the keys nor
	 * the queries behind them are there.
	 */
	public function getData(): array
	{
		$data = [
			'NEW_GROUP_PERMISSIONS' => [],
			'DASHBOARD_GROUPS' => [],
			'DASHBOARDS' => [],
			'ACCESSIBLE_GROUP_IDS' => [],
			'NEW_TABLE_GROUP_PERMISSIONS' => [],
			'NEW_TABLE_ROW_PERMISSION' => [],
			'TABLE_GROUPS' => [],
			'TABLES' => [],
		];

		if ($this->sections->hasSection(PermissionConfig::SECTION_DASHBOARD_GROUP_RIGHTS))
		{
			$data = array_merge($data, $this->getDashboardGroupData());
		}

		if ($this->sections->hasSection(PermissionConfig::SECTION_TABLE_GROUP_RIGHTS))
		{
			$data = array_merge($data, [
				'NEW_TABLE_GROUP_PERMISSIONS' => PermissionDictionary::getNewTableGroupPermissions(),
				// the client builds the rows of a table added to a group from it before the save
				'NEW_TABLE_ROW_PERMISSION' => PermissionDictionary::getTableRowPermission(
					0,
					'',
					'',
					Feature::isRowRulesEnabled(),
				),
				'TABLE_GROUPS' => TableGroupService::getGroups(),
				'TABLES' => TableGroupService::getTables(),
			]);
		}

		if (Feature::isTableLinksEnabled() && !$this->sections->isEmpty())
		{
			$data = array_merge($data, $this->getTableLinkData());
		}

		return $data;
	}

	/**
	 * After a save of the matrix the links are not sent again: the one who changed them may read them himself.
	 */
	private function getTableLinkData(): array
	{
		$userId = (int)AccessController::getCurrent()->getUser()->getUserId();

		$links = ($this->tableLinks ?? new TableLinkReadService())->getSliderLinks();

		return [
			'TABLE_LINKS' => $links['links'],
			// an object by the code of the table even when empty: an empty array would reach the client as a list
			'TABLE_LINK_TABLES' => (object)$links['tables'],
			'TABLE_LINKS_CAN_EDIT' => (new TableLinkAccess())->canEditInSlider($userId),
		];
	}

	private function getDashboardGroupData(): array
	{
		$resultGroups = [];
		$resultDashboards = [];
		$accessibleGroupIds = [];

		$allowedGroups = array_flip(
			AccessController::getCurrent()->getAllowedGroupValue(ActionDictionary::ACTION_BIC_DASHBOARD_VIEW),
		);

		$groups = SupersetDashboardGroupTable::getList([
			'select' => ['ID', 'NAME', 'TYPE', 'DASHBOARDS', 'SCOPE', 'DASHBOARD_SCOPES' => 'DASHBOARDS.SCOPE'],
			'cache' => ['ttl' => 3600],
		]);
		while ($group = $groups->fetchObject())
		{
			$groupScopes = [];
			foreach ($group->getScope() as $scope)
			{
				$groupScopes[] = [
					'code' => $scope->getScopeCode(),
					'name' => $scope->getName(),
				];
			}

			foreach ($group->getDashboards() as $dashboard)
			{
				$dashboardId = $dashboard->getId();
				if (isset($resultDashboards[$dashboardId]))
				{
					continue;
				}

				$resultDashboards[$dashboardId] = [
					'id' => $dashboardId,
					'name' => $dashboard->getTitle(),
					'type' => $dashboard->getType(),
					'createdById' => $dashboard->getCreatedById(),
					'scopes' => [],
				];
				foreach ($dashboard->getScope() as $scope)
				{
					$resultDashboards[$dashboardId]['scopes'][] = [
						'code' => $scope->getScopeCode(),
						'name' => $scope->getName(),
					];
				}
			}

			$groupId = PermissionDictionary::getDashboardGroupPermissionId($group->getId());

			if (isset($allowedGroups[$group->getId()]))
			{
				$accessibleGroupIds[] = $groupId;
			}

			$resultGroups[] = [
				'id' => $groupId,
				'name' => $group->getName(),
				'type' => $group->getType(),
				'dashboardIds' => $group->getDashboards()->getIdList(),
				'scopes' => $groupScopes,
			];
		}

		return [
			'NEW_GROUP_PERMISSIONS' => PermissionDictionary::getNewGroupPermissions(),
			'DASHBOARD_GROUPS' => $resultGroups,
			'DASHBOARDS' => $resultDashboards,
			'ACCESSIBLE_GROUP_IDS' => $accessibleGroupIds,
		];
	}
}
