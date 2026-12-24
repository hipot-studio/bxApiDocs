<?php

namespace Bitrix\BIConnector\Superset\Dashboard;

use Bitrix\BIConnector\Internal\Integration\AiAssistant\Filter\AppliedFilters;
use Bitrix\BIConnector\Superset\Dashboard\EmbeddedFilter\DateTime;
use Bitrix\BIConnector\Superset\Dashboard\UrlParameter\ScopeMap;

/** Conditions shared by the charts that contributed data to one successful overview request. */
final class ReportSlice
{
	public static function fromRead(
		int $dashboardId,
		array $resolvedFilters,
		array $urlParams,
		array $chartIds,
		array $coverage,
		array $nativeConfig,
		?array $reportedPeriod = null,
		array $availableFilters = [],
	): ?array
	{
		if (!$chartIds)
		{
			return null;
		}

		$period = null;
		$columns = [];
		foreach ($resolvedFilters as $filter)
		{
			$name = $filter['name'] ?? '';
			$value = $filter['value'] ?? null;
			if ($name === 'period')
			{
				if ($period !== null || !isset($value['from'], $value['to']))
				{
					return null;
				}
				$period = ['from' => $value['from'], 'to' => $value['to']];

				continue;
			}

			$values = array_values(array_filter((array)$value, static fn($v) => $v !== '' && $v !== null));
			if (!$values || $name === '')
			{
				continue;
			}
			if (isset($columns[$name]) || !self::covers($coverage[$name] ?? null, $chartIds))
			{
				return null;
			}
			if (!self::supportsValues($values))
			{
				return null;
			}
			$columns[$name] = ['name' => $name, 'value' => $values];
		}

		if ($reportedPeriod !== null)
		{
			$bounds = ['from' => $reportedPeriod['from'] ?? null, 'to' => $reportedPeriod['to'] ?? null];
			foreach ($bounds as $date)
			{
				if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $matches)
					|| !checkdate((int)$matches[2], (int)$matches[3], (int)$matches[1]))
				{
					return null;
				}
			}
			if ($bounds['from'] > $bounds['to'] || ($period !== null && $bounds !== $period))
			{
				return null;
			}
			if ($period === null)
			{
				// The overview drops wall-clock times from its hint. Midnight boundaries can be replayed as dates.
				foreach ($nativeConfig as $filter)
				{
					if (!is_array($filter) || ($filter['filterType'] ?? '') !== DateTime::getFilterType())
					{
						continue;
					}
					$default = DateTime::getConfiguredRange($filter);
					if ($default !== null && preg_match('/(?:T| )(?!00:00(?::00)?(?:\s|$))\d{2}:\d{2}/', $default))
					{
						return null;
					}
				}
			}
			$period = $bounds;
		}
		if ($period === null)
		{
			// Relative defaults and dates inferred from chart rows cannot establish the executed bounds.
			return null;
		}
		if (!AppliedFilters::checkPeriodWithinYearLimit($period)->isSuccess())
		{
			return null;
		}
		foreach ($availableFilters as $filter)
		{
			$name = $filter['column'] ?? '';
			if (!$name || !isset($filter['default']) || isset($columns[$name]) || $name === 'period')
			{
				continue;
			}
			$values = array_values((array)$filter['default']);
			if (!self::supportsValues($values) || !self::covers($coverage[$name] ?? null, $chartIds))
			{
				return null;
			}
			$columns[$name] = ['name' => $name, 'value' => $values];
		}
		// Includes implicit server selections (for example the current user on an org-structure filter).
		foreach ($coverage as $name => $condition)
		{
			if (!isset($columns[$name]) && !in_array($name, ['period', 'time_range'], true)
				&& is_array($condition) && array_intersect($chartIds, $condition['applied_to'] ?? []))
			{
				return null;
			}
		}
		foreach (['period', 'time_range'] as $key)
		{
			if (array_key_exists($key, $coverage) && !self::covers($coverage[$key], $chartIds))
			{
				return null;
			}
		}

		foreach ($nativeConfig as $filter)
		{
			$type = $filter['filterType'] ?? '';
			$col = $filter['targets'][0]['column']['name'] ?? '';
			if ($type === 'filter_time')
			{
				if (array_intersect($filter['scope']['excluded'] ?? [], $chartIds)
					|| (isset($filter['chartsInScope']) && array_diff($chartIds, $filter['chartsInScope'])))
				{
					return null;
				}
			}
			elseif ($type === 'filter_company_structure' && count($columns[$col]['value'] ?? []) !== 1)
			{
				// /overview drops invisible nodes from a compound selection without echoing which ones remain.
				return null;
			}
			elseif (!isset($columns[$col]) && !empty($filter['defaultDataMask']['filterState']['value']))
			{
				// A server-side default cannot be described by echoing the caller's empty selection.
				return null;
			}
		}

		foreach (ScopeMap::getGlobals() as $global)
		{
			unset($urlParams[$global->code()]);
		}
		ksort($columns);
		ksort($urlParams);

		return [
			'dashboardId' => $dashboardId,
			'period' => $period,
			'appliedFilters' => array_values($columns),
			'urlParams' => $urlParams,
		];
	}

	private static function supportsValues(array $values): bool
	{
		foreach ($values as $value)
		{
			if (!is_string($value) && !is_int($value) && !is_float($value))
			{
				return false;
			}
		}

		return true;
	}

	private static function covers(mixed $coverage, array $chartIds): bool
	{
		return is_array($coverage)
			&& is_array($coverage['applied_to'] ?? null)
			&& is_array($coverage['skipped'] ?? null)
			&& !array_diff($chartIds, $coverage['applied_to'])
			&& !array_intersect($chartIds, $coverage['skipped'])
		;
	}

	/** One unambiguous native control per condition. Keep its scope and defaults bound to the link. */
	public static function nativeControls(array $slice, array $config): ?array
	{
		// Bound the number of permission/value lookups a recipient can trigger on page load.
		if (count($slice['appliedFilters']) > 8)
		{
			return null;
		}
		foreach ($slice['appliedFilters'] as $filter)
		{
			if (count($filter['value']) > 16)
			{
				return null;
			}
		}
		$needed = ['period' => true] + array_fill_keys(array_column($slice['appliedFilters'], 'name'), true);
		$controls = [];
		foreach ($config as $filter)
		{
			$type = $filter['filterType'] ?? '';
			$name = $type === 'filter_time' ? 'period' : ($filter['targets'][0]['column']['name'] ?? '');
			if (!isset($needed[$name]))
			{
				continue;
			}
			if (isset($controls[$name]) || empty($filter['id'])
				|| !in_array($type, [
					'filter_time', 'filter_select', 'filter_company_structure', 'filter_tasks_flow', 'filter_bp_workflow_template',
				], true)
				|| !empty($filter['controlValues']['inverseSelection'])
				|| !self::hasOneDataTarget($filter))
			{
				return null;
			}
			$controls[$name] = $filter;
		}

		return array_diff_key($needed, $controls) ? null : $controls;
	}

	private static function hasOneDataTarget(array $filter): bool
	{
		$targets = $filter['targets'] ?? [];
		if (!is_array($targets))
		{
			return false;
		}
		if (count($targets) <= 1)
		{
			return true;
		}
		if ($filter['filterType'] !== 'filter_company_structure')
		{
			return false;
		}

		// Superset appends the two lookup datasets to the report column when it saves an org selector.
		$lookups = [
			$filter['controlValues']['structureDatasetId'] ?? null,
			$filter['controlValues']['depUsersDatasetId'] ?? null,
		];
		foreach (array_slice($targets, 1) as $target)
		{
			$id = $target['datasetId'] ?? null;
			if (!is_int($id) || $id <= 0 || ($target['column'] ?? null) !== 'id' || !in_array($id, $lookups, true))
			{
				return false;
			}
		}

		return true;
	}
}
