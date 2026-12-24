<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Placement;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Service\DashboardGroupService;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardGroupBindingTable;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardGroupScopeTable;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardGroupTable;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardTable;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Superset\Scope\ScopeService;
use Bitrix\Main\Result;

final class PlacementOptions
{
	private readonly PlacementGuard $guard;

	public function __construct(?PlacementGuard $guard = null)
	{
		$this->guard = $guard ?? new PlacementGuard();
	}

	public function options(?int $dashboardId, Actor $actor, ?int $contextGroupId = null): Result
	{
		$isMember = false;
		if ($dashboardId === null)
		{
			$result = $this->guard->forCreation($actor);
		}
		elseif ($contextGroupId !== null)
		{
			$isMember = SupersetDashboardGroupBindingTable::getCount([
				'=DASHBOARD_ID' => $dashboardId, '=GROUP_ID' => $contextGroupId,
			]) > 0;
			$result = $this->guard->forMembership($dashboardId, $contextGroupId, $isMember ? 'remove' : 'add', $actor);
		}
		else
		{
			$result = $this->guard->forReplacement($dashboardId, $actor);
		}
		if (!$result->isSuccess())
		{
			return $result;
		}
		if ($contextGroupId !== null && !$this->guard->forView($dashboardId, $actor)->isSuccess())
		{
			return (new Result())->setData(['dashboardId' => $dashboardId]);
		}

		$dashboard = $result->getData()['dashboard'] ?? null;
		$controller = new AccessController($actor->userId);
		$editableIds = array_map('intval', $controller->getAllowedGroupValue(
			ActionDictionary::ACTION_BIC_DASHBOARD_EDIT,
		) ?? []);
		$canClearGroups = $controller->check(ActionDictionary::ACTION_BIC_SECTION_EDIT_DASHBOARD_RIGHTS);
		if ($dashboardId === null)
		{
			$selected = DashboardGroupService::getDashboardCreateGroupIds(null, $editableIds);
			$catalogIds = $editableIds;
			$canClearGroups = false;
		}
		elseif ($contextGroupId !== null)
		{
			$selected = $isMember ? [$contextGroupId] : [];
			$catalogIds = [$contextGroupId];
		}
		else
		{
			$bindings = array_map('intval', array_column(SupersetDashboardGroupBindingTable::getList([
				'select' => ['GROUP_ID'], 'filter' => ['=DASHBOARD_ID' => $dashboardId],
			])->fetchAll(), 'GROUP_ID'));
			$selected = $dashboard->getType() === SupersetDashboardTable::DASHBOARD_TYPE_CUSTOM
				? array_values(array_intersect($bindings, $editableIds))
				: $bindings;
			$catalogIds = array_values(array_unique([...$editableIds, ...$selected]));
			if ($dashboard->getType() !== SupersetDashboardTable::DASHBOARD_TYPE_CUSTOM && $canClearGroups)
			{
				$visibleIds = array_map('intval', $controller->getAllowedGroupValue(
					ActionDictionary::ACTION_BIC_DASHBOARD_VIEW,
				) ?? []);
				$selected = array_values(array_intersect($selected, $visibleIds));
				$catalogIds = array_values(array_intersect($catalogIds, $visibleIds));
			}
		}
		$selected = array_values(array_unique($selected));
		sort($selected, SORT_NUMERIC);

		$service = ScopeService::getInstance();
		$allowedScopes = $service->getScopeList(true, $actor->userId);
		$groups = [];
		if ($catalogIds !== [])
		{
			$groupScopes = [];
			foreach (SupersetDashboardGroupScopeTable::getList([
				'select' => ['GROUP_ID', 'SCOPE_CODE'], 'filter' => ['@GROUP_ID' => $catalogIds],
			])->fetchAll() as $scope)
			{
				$groupScopes[(int)$scope['GROUP_ID']][] = $scope['SCOPE_CODE'];
			}
			foreach (SupersetDashboardGroupTable::getList([
				'select' => ['ID', 'NAME', 'TYPE'], 'filter' => ['@ID' => $catalogIds], 'order' => ['ID' => 'ASC'],
			])->fetchAll() as $group)
			{
				$id = (int)$group['ID'];
				$selectable = $contextGroupId !== null || in_array($id, $editableIds, true);
				$groups[] = [
					'id' => $id, 'name' => $group['NAME'], 'type' => $group['TYPE'],
					'selectable' => $selectable, 'readonly' => !$selectable,
					'groupScopes' => $this->scopeNames($groupScopes[$id] ?? [], $allowedScopes),
				];
			}
		}

		$canModifyScopes = $contextGroupId !== null && $isMember;

		return (new Result())->setData([
			...($dashboardId === null ? [] : ['dashboardId' => $dashboardId]),
			'groups' => $groups,
			'scopes' => $canModifyScopes ? $this->scopeNames($allowedScopes, $allowedScopes) : [],
			'selectedGroupIds' => $selected,
			'canClearGroups' => $canClearGroups,
			'canModify' => true,
			'canModifyScopes' => $canModifyScopes,
			'published' => $dashboard !== null && $dashboard->getStatus() === SupersetDashboardTable::DASHBOARD_STATUS_READY,
		]);
	}

	private function scopeNames(array $codes, array $allowedScopes): array
	{
		$codes = array_values(array_unique(array_intersect($codes, $allowedScopes)));
		sort($codes, SORT_STRING);
		$result = [];
		foreach ($codes as $code)
		{
			$result[] = ['code' => $code, 'name' => ScopeService::getInstance()->getScopeName($code)];
		}

		return $result;
	}
}
