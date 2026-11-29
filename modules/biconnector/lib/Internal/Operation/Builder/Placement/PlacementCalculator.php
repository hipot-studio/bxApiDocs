<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Placement;

use Bitrix\BIConnector\Integration\Superset\Model;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\BIConnector\Superset\Scope\ScopeService;
use Bitrix\Main\Result;

final class PlacementCalculator
{
	/**
	 * Calculates changes from authorized state without reading or writing storage.
	 * @param array{type:string,groupIds:array,scopeCodes:array,groupScopes:array,parameterScopes:array} $state
	 * @param array{editableGroupIds:array,visibleGroupIds:array,canClearGroups:bool,canViewDashboard:bool,
	 *     allowedScopeCodes:array,existingScopeCodes:array} $context
	 */
	public function calculate(PlacementCommand $command, array $state, array $context): Result
	{
		$beforeGroups = self::ids($state['groupIds']);
		$beforeScopes = self::codes($state['scopeCodes']);
		$afterGroups = $beforeGroups;
		$editable = self::ids($context['editableGroupIds']);
		$custom = $state['type'] === Model\SupersetDashboardTable::DASHBOARD_TYPE_CUSTOM;
		if ($command->groupIds !== null)
		{
			$readonly = array_diff($beforeGroups, $editable);
			$permitted = $custom ? $editable : [...$editable, ...$readonly];
			if (array_diff($command->groupIds, $permitted) !== [])
			{
				return Refusal::error(FailureCode::AccessDenied, 'Group selection is not permitted.');
			}
			$selected = $custom ? $command->groupIds : [...$command->groupIds, ...$readonly];
			if (!$context['canClearGroups'] && $selected === [])
			{
				return Refusal::error(FailureCode::DomainRule, 'Select at least one group.');
			}
			$afterGroups = self::ids([...$command->groupIds, ...$readonly]);
		}
		if ($command->membership !== null)
		{
			$groupId = $command->membership['groupId'];
			$afterGroups = $command->membership['action'] === 'add'
				? self::ids([...$beforeGroups, $groupId])
				: self::ids(array_diff($beforeGroups, [$groupId]));
		}

		$derived = $this->derive($command, $state, $context, $beforeGroups, $afterGroups, $beforeScopes);
		$afterScopes = $beforeScopes;
		if ($command->scopeSelection === null)
		{
			if ($derived !== self::normalizeScopes($beforeScopes))
			{
				$plan = $this->makePlan($command, $context, $beforeGroups, $afterGroups, $beforeScopes, $derived);

				return Refusal::error(FailureCode::DomainRule, 'Confirm scope changes with mode groups.')
					->setData(['preview' => $plan->preview()])
				;
			}
		}
		elseif ($command->scopeSelection['mode'] === 'groups')
		{
			$afterScopes = self::codes(array_intersect($derived, $context['existingScopeCodes']));
		}
		else
		{
			$selection = $command->scopeSelection;
			if (!in_array($selection['groupId'], $beforeGroups, true))
			{
				return Refusal::error(FailureCode::DomainRule, 'An existing group membership is required.');
			}
			$requested = self::normalizeScopes($selection['codes']);
			$original = self::normalizeScopes($beforeScopes);
			$new = array_diff($requested, $original);
			if (array_diff($new, $context['existingScopeCodes']) !== [])
			{
				return Refusal::error(FailureCode::DomainRule, 'Unknown scope selection.');
			}
			if (array_diff($new, $context['allowedScopeCodes']) !== [])
			{
				return Refusal::error(FailureCode::AccessDenied, 'Scope selection is not permitted.');
			}
			$hidden = array_diff($original, $context['allowedScopeCodes']);
			$requested = self::codes([...$requested, ...$hidden]);
			$retained = [];
			foreach ($afterGroups as $groupId)
			{
				$retained = [...$retained, ...self::normalizeScopes($state['groupScopes'][$groupId] ?? [])];
			}
			$present = $command->membership === null && $command->groupIds === null
				? $original : [...$original, ...$derived];
			if (array_diff(array_intersect($retained, $context['existingScopeCodes'], $present), $requested) !== [])
			{
				return Refusal::error(FailureCode::DomainRule, 'Scopes retained by groups cannot be removed.');
			}
			$afterScopes = self::codes(array_intersect($requested, $context['existingScopeCodes']));
		}

		return (new Result())->setData(['plan' => $this->makePlan(
			$command, $context, $beforeGroups, $afterGroups, $beforeScopes, $afterScopes,
		)]);
	}

	private function derive(
		PlacementCommand $command, array $state, array $context,
		array $beforeGroups, array $afterGroups, array $beforeScopes,
	): array
	{
		$scopeSet = array_fill_keys(self::normalizeScopes($beforeScopes), true);
		$knownGroupScopes = [...$context['existingScopeCodes'], ...self::normalizeScopes($beforeScopes)];
		$scopesFor = static fn(int $id): array => self::codes(array_intersect(
			self::normalizeScopes($state['groupScopes'][$id] ?? []), $knownGroupScopes,
		));
		if ($command->membership !== null)
		{
			$groupId = $command->membership['groupId'];
			if ($command->membership['action'] === 'add')
			{
				foreach ($scopesFor($groupId) as $code)
				{
					$scopeSet[$code] = true;
				}
			}
			else
			{
				$others = [];
				foreach ($afterGroups as $id)
				{
					$others = [...$others, ...$scopesFor($id)];
				}
				foreach (array_diff($scopesFor($groupId), $others) as $code)
				{
					unset($scopeSet[$code]);
				}
			}
		}
		else
		{
			$initial = $state['type'] === Model\SupersetDashboardTable::DASHBOARD_TYPE_CUSTOM
				? array_intersect($beforeGroups, $context['editableGroupIds']) : $beforeGroups;
			$finalSelected = $state['type'] === Model\SupersetDashboardTable::DASHBOARD_TYPE_CUSTOM
				? array_intersect($afterGroups, $context['editableGroupIds']) : $afterGroups;
			if ($state['type'] !== Model\SupersetDashboardTable::DASHBOARD_TYPE_CUSTOM && $context['canClearGroups'])
			{
				$initial = array_intersect($initial, $context['visibleGroupIds']);
				$finalSelected = array_intersect($finalSelected, $context['visibleGroupIds']);
			}
			$owners = [];
			foreach (array_intersect(self::normalizeScopes($state['parameterScopes']), array_keys($scopeSet)) as $code)
			{
				$owners[$code]['param'] = true;
			}
			if ($state['type'] === Model\SupersetDashboardTable::DASHBOARD_TYPE_CUSTOM)
			{
				foreach (array_diff($beforeGroups, $context['editableGroupIds']) as $id)
				{
					foreach ($scopesFor((int)$id) as $code)
					{
						if (isset($scopeSet[$code]))
						{
							$owners[$code][$id] = true;
						}
					}
				}
			}
			foreach ($initial as $id)
			{
				foreach ($scopesFor((int)$id) as $code)
				{
					$owners[$code][$id] = true;
					$scopeSet[$code] = true;
				}
			}
			foreach (array_diff($initial, $finalSelected) as $id)
			{
				foreach ($scopesFor((int)$id) as $code)
				{
					unset($owners[$code][$id]);
					if (empty($owners[$code]))
					{
						unset($scopeSet[$code]);
					}
				}
			}
			foreach (array_diff($finalSelected, $initial) as $id)
			{
				foreach ($scopesFor((int)$id) as $code)
				{
					$scopeSet[$code] = true;
				}
			}
		}
		foreach (array_diff(self::normalizeScopes($beforeScopes), $context['allowedScopeCodes']) as $hidden)
		{
			$scopeSet[$hidden] = true;
		}

		return self::codes(array_keys($scopeSet));
	}

	private function makePlan(
		PlacementCommand $command, array $context, array $beforeGroups, array $afterGroups,
		array $beforeScopes, array $afterScopes,
	): PlacementPlan
	{
		$changed = $beforeGroups !== $afterGroups || $beforeScopes !== $afterScopes;
		$preview = ['dashboardId' => $command->dashboardId, 'changed' => $changed];
		if ($context['canViewDashboard'])
		{
			$preview['groupIds'] = self::ids(array_intersect($afterGroups, $context['visibleGroupIds']));
			$preview['scopeCodes'] = self::codes(array_intersect($afterScopes, $context['allowedScopeCodes']));
		}

		return new PlacementPlan(
			$command->dashboardId, $beforeGroups, $afterGroups, $beforeScopes, $afterScopes, $preview,
		);
	}

	private static function ids(array $ids): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		sort($ids, SORT_NUMERIC);

		return $ids;
	}

	private static function codes(array $codes): array
	{
		$codes = array_values(array_unique($codes));
		sort($codes, SORT_STRING);

		return $codes;
	}

	private static function normalizeScopes(array $codes): array
	{
		return self::codes(array_map(static fn(string $code): string => in_array(
			$code, [ScopeService::BIC_SCOPE_TASKS_EFFICIENCY, ScopeService::BIC_SCOPE_TASKS_FLOWS], true,
		) ? ScopeService::BIC_SCOPE_TASKS : $code, $codes));
	}
}
