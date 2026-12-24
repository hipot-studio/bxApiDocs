<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\Chart;

use Bitrix\BIConnector\Integration\Superset\Integrator\Dto\User;
use Bitrix\BIConnector\Integration\Superset\Integrator\IntegratorInterface;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool\DigestCallBudget;
use Bitrix\BIConnector\Internal\Operation\Builder\EntityLookup;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class ChartPeriodConfirmation
{
	public function __construct(private readonly IntegratorInterface $integrator)
	{
	}

	public function collect(
		array $chartIds,
		?User $user,
		?DigestCallBudget $budget = null,
		bool $arbitrateServiceFailure = true,
	): array
	{
		$reads = [];
		foreach ($chartIds as $chartId)
		{
			$reads[$chartId] = ['confirmed' => false, 'dashboardIds' => null, 'notFound' => false];
			if ($budget?->isExhausted())
			{
				continue;
			}
			try
			{
				$response = $this->integrator->getChartById(
					$chartId,
					$user,
					$budget?->getStreamTimeout(0) ?? 0,
					$arbitrateServiceFailure,
				);
			}
			catch (\Exception)
			{
				// Confirmation metadata is optional; a failed GET must not stop the data read.
				continue;
			}
			$classified = (new EntityLookup())->classify($response, $chartId);
			if (!$classified->isSuccess())
			{
				if ($classified->getErrors()[0]->getCode() === FailureCode::NotFound->value)
				{
					$reads[$chartId]['dashboardIds'] = [];
					$reads[$chartId]['notFound'] = true;
				}

				continue;
			}
			$chart = $response->getData();
			if (is_array($chart) && ($chart['id'] ?? null) === $chartId)
			{
				$reads[$chartId]['dashboardIds'] = self::dashboardIds($chart['dashboards'] ?? null);
			}
			$queryContext = is_array($chart) ? ($chart['query_context'] ?? null) : null;
			if (is_string($queryContext))
			{
				$queryContext = json_decode($queryContext);
				if ($queryContext instanceof \stdClass)
				{
					$queryContext = (array)$queryContext;
				}
			}
			if ($queryContext !== null)
			{
				$reads[$chartId]['confirmed'] = self::hasQueryContextTemporalBinding($queryContext);

				continue;
			}
			$params = is_array($chart) ? ($chart['params'] ?? null) : null;
			if (is_string($params))
			{
				$params = json_decode($params, true);
			}
			$reads[$chartId]['confirmed'] = is_array($params) && self::hasTemporalBinding($params);
		}

		return $reads;
	}

	public static function checkExistence(array $reads): Result
	{
		$missing = [];
		foreach ($reads as $chartId => $read)
		{
			if ($read['notFound'])
			{
				$missing[] = $chartId;
			}
		}
		$result = new Result();
		if ($missing !== [])
		{
			$result->addError(new Error(
				'Charts not found: ' . implode(', ', $missing) . '. Retry without these IDs.',
				'missing_chart_ids',
			));
		}

		return $result;
	}

	public static function areConfirmed(array $reads, array $chartIds): bool
	{
		if ($chartIds === [])
		{
			return false;
		}
		foreach ($chartIds as $chartId)
		{
			if (($reads[$chartId]['confirmed'] ?? false) !== true)
			{
				return false;
			}
		}

		return true;
	}

	public static function chartIdsForDashboard(array $reads, int $dashboardId): array
	{
		$chartIds = [];
		foreach ($reads as $chartId => $read)
		{
			if ($read['dashboardIds'] === null || in_array($dashboardId, $read['dashboardIds'], true))
			{
				$chartIds[] = $chartId;
			}
		}

		return $chartIds;
	}

	private static function dashboardIds(mixed $dashboards): ?array
	{
		if (!is_array($dashboards) || !array_is_list($dashboards))
		{
			return null;
		}
		$ids = [];
		foreach ($dashboards as $dashboard)
		{
			$id = is_array($dashboard) ? ($dashboard['id'] ?? null) : null;
			if (!is_int($id) || $id <= 0)
			{
				return null;
			}
			$ids[] = $id;
		}

		return $ids;
	}

	private static function hasQueryContextTemporalBinding(mixed $queryContext): bool
	{
		$queries = is_array($queryContext) ? ($queryContext['queries'] ?? null) : null;
		if (!is_array($queries) || !array_is_list($queries) || $queries === [])
		{
			return false;
		}
		foreach ($queries as $query)
		{
			if ($query instanceof \stdClass)
			{
				$query = (array)$query;
			}
			if (!is_array($query))
			{
				return false;
			}
			if (is_string($query['granularity'] ?? null) && trim($query['granularity']) !== '')
			{
				continue;
			}
			$hasTemporalFilter = false;
			foreach (is_array($query['filters'] ?? null) ? $query['filters'] : [] as $filter)
			{
				if ($filter instanceof \stdClass)
				{
					$filter = (array)$filter;
				}
				if (!is_array($filter) || ($filter['op'] ?? null) !== 'TEMPORAL_RANGE')
				{
					continue;
				}
				$column = $filter['col'] ?? null;
				if (is_array($column) || $column instanceof \stdClass)
				{
					$column = ((array)$column)['sqlExpression'] ?? null;
				}
				if (is_string($column) && trim($column) !== '')
				{
					$hasTemporalFilter = true;

					break;
				}
			}
			if (!$hasTemporalFilter)
			{
				return false;
			}
		}

		return true;
	}

	private static function hasTemporalBinding(array $params): bool
	{
		$axis = $params['x_axis'] ?? null;
		if (
			!$axis && $axis !== '0'
			&& is_string($params['granularity_sqla'] ?? null)
			&& trim($params['granularity_sqla']) !== ''
		)
		{
			return true;
		}
		foreach (is_array($params['adhoc_filters'] ?? null) ? $params['adhoc_filters'] : [] as $filter)
		{
			if (
				is_array($filter)
				&& ($filter['expressionType'] ?? null) === 'SIMPLE'
				&& ($filter['clause'] ?? null) === 'WHERE'
				&& ($filter['operator'] ?? null) === 'TEMPORAL_RANGE'
				&& is_string($filter['subject'] ?? null)
				&& trim($filter['subject']) !== ''
			)
			{
				return true;
			}
		}

		return false;
	}
}
