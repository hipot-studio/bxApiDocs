<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Placement;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardGroupBindingTable;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardGroupTable;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Superset\Scope\ScopeService;
use Bitrix\Main\Result;

final class PlacementReader
{
	private readonly PlacementGuard $guard;

	public function __construct(?PlacementGuard $guard = null)
	{
		$this->guard = $guard ?? new PlacementGuard();
	}

	public function read(int $dashboardId, Actor $actor): Result
	{
		$result = $this->guard->forView($dashboardId, $actor);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$visibleIds = (new AccessController($actor->userId))->getAllowedGroupValue(
			ActionDictionary::ACTION_BIC_DASHBOARD_VIEW,
		) ?? [];
		$bindings = SupersetDashboardGroupBindingTable::getList([
			'select' => ['GROUP_ID'], 'filter' => ['=DASHBOARD_ID' => $dashboardId],
		])->fetchAll();
		$ids = array_values(array_intersect(array_column($bindings, 'GROUP_ID'), $visibleIds));
		$groups = [];
		if ($ids !== [])
		{
			foreach (SupersetDashboardGroupTable::getList([
				'select' => ['ID', 'NAME', 'TYPE'], 'filter' => ['@ID' => $ids], 'order' => ['ID' => 'ASC'],
			])->fetchAll() as $group)
			{
				$groups[] = ['id' => (int)$group['ID'], 'name' => $group['NAME'], 'type' => $group['TYPE']];
			}
		}

		$service = ScopeService::getInstance();
		$codes = array_values(array_unique(array_intersect(
			$service->getDashboardScopes($dashboardId),
			$service->getScopeList(true, $actor->userId),
		)));
		sort($codes, SORT_STRING);
		$scopes = [];
		foreach ($codes as $code)
		{
			$scopes[] = ['code' => $code, 'name' => $service->getScopeName($code)];
		}

		return (new Result())->setData(['dashboardId' => $dashboardId, 'groups' => $groups, 'scopes' => $scopes]);
	}
}
