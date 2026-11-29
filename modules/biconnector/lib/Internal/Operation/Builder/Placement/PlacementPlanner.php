<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Placement;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Integration\Superset\Model;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Superset\Dashboard\UrlParameter;
use Bitrix\BIConnector\Superset\Scope\ScopeService;
use Bitrix\Main\Result;

final class PlacementPlanner
{
	private readonly PlacementGuard $guard;

	public function __construct(?PlacementGuard $guard = null)
	{
		$this->guard = $guard ?? new PlacementGuard();
	}

	public function plan(PlacementCommand $command, Actor $actor): Result
	{
		$id = $command->dashboardId;
		$membership = $command->membership;
		if ($membership !== null)
		{
			$result = $this->guard->forMembership($id, $membership['groupId'], $membership['action'], $actor);
		}
		elseif ($command->groupIds !== null || ($command->scopeSelection['mode'] ?? null) === 'groups')
		{
			$result = $this->guard->forReplacement($id, $actor);
		}
		else
		{
			$result = $this->guard->forExplicitScopes($id, $command->scopeSelection['groupId'], $actor);
		}
		if (!$result->isSuccess())
		{
			return $result;
		}
		if (($command->scopeSelection['mode'] ?? null) === 'explicit'
			&& ($membership !== null || $command->groupIds !== null))
		{
			$explicit = $this->guard->forExplicitScopes($id, $command->scopeSelection['groupId'], $actor);
			if (!$explicit->isSuccess())
			{
				return $explicit;
			}
		}

		$dashboard = $result->getData()['dashboard'];
		$groups = array_map('intval', array_column(Model\SupersetDashboardGroupBindingTable::getList([
			'select' => ['GROUP_ID'], 'filter' => ['=DASHBOARD_ID' => $id],
		])->fetchAll(), 'GROUP_ID'));
		$allIds = array_values(array_unique(array_map('intval', [
			...$groups, ...($command->groupIds ?? []),
			...($membership !== null ? [$membership['groupId']] : []),
		])));
		$groupScopes = [];
		foreach ($allIds as $groupId)
		{
			$groupScopes[$groupId] = [];
		}
		if ($allIds !== [])
		{
			foreach (Model\SupersetDashboardGroupScopeTable::getList([
				'select' => ['GROUP_ID', 'SCOPE_CODE'], 'filter' => ['@GROUP_ID' => $allIds],
			])->fetchAll() as $row)
			{
				$groupScopes[(int)$row['GROUP_ID']][] = $row['SCOPE_CODE'];
			}
		}
		$parameterScopes = [];
		foreach ((new UrlParameter\Service($dashboard))->getUrlParameters() as $parameter)
		{
			$parameterScopes = [...$parameterScopes, ...UrlParameter\ScopeMap::getParameterScopeCodes($parameter)];
		}
		$service = ScopeService::getInstance();
		$controller = new AccessController($actor->userId);

		return (new PlacementCalculator())->calculate($command, [
			'type' => $dashboard->getType(), 'groupIds' => $groups,
			'scopeCodes' => array_column(Model\SupersetScopeTable::getList([
				'select' => ['SCOPE_CODE'], 'filter' => ['=DASHBOARD_ID' => $id],
			])->fetchAll(), 'SCOPE_CODE'),
			'groupScopes' => $groupScopes, 'parameterScopes' => $parameterScopes,
		], [
			'editableGroupIds' => $controller->getAllowedGroupValue(ActionDictionary::ACTION_BIC_DASHBOARD_EDIT) ?? [],
			'visibleGroupIds' => $controller->getAllowedGroupValue(ActionDictionary::ACTION_BIC_DASHBOARD_VIEW) ?? [],
			'canClearGroups' => $controller->check(ActionDictionary::ACTION_BIC_SECTION_EDIT_DASHBOARD_RIGHTS),
			'canViewDashboard' => $this->guard->forView($id, $actor)->isSuccess(),
			'allowedScopeCodes' => $service->getScopeList(true, $actor->userId),
			'existingScopeCodes' => $service->getScopeList(false),
		]);
	}
}
