<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Placement;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Model\DashboardAccessItem;
use Bitrix\BIConnector\Configuration\DashboardTariffConfigurator;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboard;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardTable;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardGroupTable;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardGroupBindingTable;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\BIConnector\Superset\Selfhost\License\SelfHostedLicenseLock;
use Bitrix\Intranet\Settings\Tools\ToolsManager;
use Bitrix\Intranet\Util;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * Loads local placement data under the report form or group editor permissions.
 * Entry points retain their family flags and rate limits; successful data is not an API response.
 */
final class PlacementGuard
{
	public function forView(int $dashboardId, Actor $actor): Result
	{
		$result = $this->load($dashboardId, $actor);
		if (!$result->isSuccess())
		{
			return $result;
		}
		if (!$this->canAct(ActionDictionary::ACTION_BIC_DASHBOARD_VIEW, $result->getData()['dashboard'], $actor))
		{
			return Refusal::error(FailureCode::AccessDenied, 'Access denied.');
		}

		return $result;
	}

	public function forReplacement(int $dashboardId, Actor $actor): Result
	{
		$result = $this->load($dashboardId, $actor);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$dashboard = $result->getData()['dashboard'];
		$action = $dashboard->getType() === SupersetDashboardTable::DASHBOARD_TYPE_CUSTOM
			? ActionDictionary::ACTION_BIC_DASHBOARD_EDIT
			: ActionDictionary::ACTION_BIC_DASHBOARD_MODIFY_SETTINGS;
		if (!$this->canAct($action, $dashboard, $actor))
		{
			return Refusal::error(FailureCode::AccessDenied, 'Access denied.');
		}

		return $result;
	}

	public function forMembership(int $dashboardId, int $groupId, string $action, Actor $actor): Result
	{
		if (!in_array($action, ['add', 'remove'], true))
		{
			return Refusal::error(FailureCode::InvalidArgument, 'Unknown membership action.');
		}
		$result = $this->forGroup($dashboardId, $groupId, $actor);
		if (!$result->isSuccess())
		{
			return $result;
		}
		if ($action === 'remove')
		{
			return $this->requireMembership($dashboardId, $groupId, $result);
		}
		$dashboard = $result->getData()['dashboard'];
		if (
			!$this->canAct(ActionDictionary::ACTION_BIC_DASHBOARD_VIEW, $dashboard, $actor)
			|| !DashboardTariffConfigurator::isAvailableDashboard((string)$dashboard->getAppId())
		)
		{
			return Refusal::error(FailureCode::AccessDenied, 'Dashboard is not available for this group.');
		}

		return $result;
	}

	public function forExplicitScopes(int $dashboardId, int $groupId, Actor $actor): Result
	{
		$result = $this->forGroup($dashboardId, $groupId, $actor);

		return $result->isSuccess() ? $this->requireMembership($dashboardId, $groupId, $result) : $result;
	}

	public function forCreation(Actor $actor): Result
	{
		$result = $this->availability($actor);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$controller = new AccessController($actor->userId);
		if (!$controller->check(ActionDictionary::ACTION_BIC_DASHBOARD_EDIT)
			|| empty($controller->getAllowedGroupValue(ActionDictionary::ACTION_BIC_DASHBOARD_EDIT)))
		{
			return Refusal::error(FailureCode::AccessDenied, 'Access denied.');
		}

		return $result;
	}

	private function availability(Actor $actor): Result
	{
		if (!Feature::isBuilderEnabled())
		{
			return Refusal::error(FailureCode::FeatureDisabled, 'BI Builder is not enabled on this portal.');
		}
		if (SelfHostedLicenseLock::isDashboardLocked())
		{
			return Refusal::error(FailureCode::AccessDenied, 'Dashboard access is restricted by the license.');
		}
		if (!(new AccessController($actor->userId))->check(ActionDictionary::ACTION_BIC_ACCESS))
		{
			return Refusal::error(FailureCode::AccessDenied, 'Access denied.');
		}

		return new Result();
	}

	private function load(int $dashboardId, Actor $actor, bool $groupEditor = false): Result
	{
		$result = $this->availability($actor);
		if (!$result->isSuccess())
		{
			return $result;
		}
		if ($groupEditor && Loader::includeModule('intranet'))
		{
			if (!ToolsManager::getInstance()->checkAvailabilityByToolId('crm_bi'))
			{
				return Refusal::error(FailureCode::FeatureDisabled, 'BI Builder tool is disabled.');
			}
			if (!Util::isIntranetUser($actor->userId))
			{
				return Refusal::error(FailureCode::AccessDenied, 'Only intranet users can edit groups.');
			}
		}
		if ($dashboardId <= 0)
		{
			return Refusal::error(FailureCode::InvalidArgument, 'Dashboard ID must be positive.');
		}
		$dashboard = SupersetDashboardTable::getById($dashboardId)->fetchObject();
		if ($dashboard === null)
		{
			return Refusal::error(FailureCode::NotFound, 'Dashboard not found.');
		}

		return (new Result())->setData(['dashboard' => $dashboard]);
	}

	private function forGroup(int $dashboardId, int $groupId, Actor $actor): Result
	{
		$result = $this->load($dashboardId, $actor, true);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$accessController = new AccessController($actor->userId);
		if (
			!$accessController->check(ActionDictionary::ACTION_BIC_SECTION_EDIT_DASHBOARD_RIGHTS)
			|| !in_array($groupId, array_map('intval', $accessController->getAllowedGroupValue(
				ActionDictionary::ACTION_BIC_DASHBOARD_VIEW,
			) ?? []), true)
		)
		{
			return Refusal::error(FailureCode::AccessDenied, 'Group access denied.');
		}
		$group = SupersetDashboardGroupTable::getById($groupId)->fetchObject();
		if ($group === null)
		{
			return Refusal::error(FailureCode::NotFound, 'Group not found.');
		}

		return $result->setData([...$result->getData(), 'group' => $group]);
	}

	private function requireMembership(int $dashboardId, int $groupId, Result $result): Result
	{
		if (SupersetDashboardGroupBindingTable::getCount([
			'=DASHBOARD_ID' => $dashboardId,
			'=GROUP_ID' => $groupId,
		]) === 0)
		{
			return Refusal::error(FailureCode::DomainRule, 'Dashboard is not a member of this group.');
		}

		return $result;
	}

	private function canAct(string $action, SupersetDashboard $dashboard, Actor $actor): bool
	{
		return (new AccessController($actor->userId))->check(
			$action,
			DashboardAccessItem::createFromArray($dashboard->collectValues()),
		);
	}
}
