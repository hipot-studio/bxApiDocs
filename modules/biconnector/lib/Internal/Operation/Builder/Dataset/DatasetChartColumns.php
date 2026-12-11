<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Dataset;

use Bitrix\BIConnector\Integration\Superset\Integrator\IntegratorFactory;
use Bitrix\BIConnector\Integration\Superset\Integrator\Dto\User;
use Bitrix\BIConnector\Internal\Operation\Builder\EntityLookup;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;

/**
 * The columns the charts of a dataset read: a new query of the dataset must keep them, or the charts break.
 */
final class DatasetChartColumns
{
	private const PAGE_SIZE = 100;
	private const NUMERIC_AGGREGATES = [
		'SUM', 'AVG', 'STDDEV', 'STDDEV_POP', 'STDDEV_SAMP', 'VAR_POP', 'VAR_SAMP', 'VARIANCE',
	];

	/**
	 * Data: `charts` — a list of `{id, name, columns}`, columns the chart names in its params.
	 */
	public function read(int $datasetId, ?User $user, array $datasetColumns = []): Result
	{
		$ids = [];
		for ($page = 0; ; $page++)
		{
			$response = IntegratorFactory::getInstance()->listCharts(
				null, [], null, $page, self::PAGE_SIZE, useServiceAccount: true, datasetId: $datasetId,
			);
			$classified = (new EntityLookup())->classify($response);
			if (!$classified->isSuccess())
			{
				return $classified;
			}
			$data = $response->getData();
			$charts = is_array($data['charts'] ?? null) ? $data['charts'] : [];
			foreach ($charts as $chart)
			{
				$chartDataset = (int)($chart['dataset_id'] ?? $chart['datasource_id'] ?? 0);
				if (is_array($chart) && $chartDataset === $datasetId)
				{
					$ids[] = (int)($chart['id'] ?? 0);
				}
			}
			if (count($charts) < self::PAGE_SIZE)
			{
				break;
			}
		}

		$result = [];
		foreach (array_filter($ids) as $chartId)
		{
			$chart = (new EntityLookup())->chart($chartId, null);
			if (!$chart->isSuccess())
			{
				return Refusal::withSourceError(
					(new Result())->addErrors($chart->getErrors()),
					$chart->getData()['sourceError'] ?? null,
				);
			}
			$entity = $chart->getData()['entity'];
			$params = $entity['params'] ?? null;
			if (is_string($params))
			{
				try
				{
					$params = Json::decode($params);
				}
				catch (\Throwable)
				{
					$params = null;
				}
			}
			$columns = self::columnsOf($params);
			foreach ($datasetColumns as $definition)
			{
				if (
					$columns !== null && !empty($definition['expression'])
					&& in_array($definition['column_name'] ?? null, $columns, true)
				)
				{
					$columns = null;
					break;
				}
			}
			if ($columns === null)
			{
				return Refusal::error(
					FailureCode::InvalidArgument,
					'Cannot safely determine the columns of chart "'
					. (string)($entity['slice_name'] ?? $entity['chart_name'] ?? '') . '" (id ' . $chartId . '). '
					. 'Keep the SQL or remove SQL expressions and saved metrics from the chart first.',
				)->setData(['argumentPath' => 'sql']);
			}
			$result[] = [
				'id' => $chartId,
				'name' => (string)($entity['slice_name'] ?? $entity['chart_name'] ?? ''),
				'columns' => $columns,
				'numericColumns' => self::numericColumnsOf($params),
			];
		}

		return (new Result())->setData(['charts' => $result]);
	}

	/**
	 * Charts whose columns are missing or incompatible with their aggregates. Data: a list of `{id, name, missing}`.
	 *
	 * @param string[] $columns The columns of the dataset after the new query.
	 * @param array<string, string> $columnTypes The refreshed physical types, keyed by column name.
	 */
	public static function broken(array $charts, array $columns, array $columnTypes = []): array
	{
		$broken = [];
		foreach ($charts as $chart)
		{
			$missing = array_values(array_diff($chart['columns'], $columns));
			$incompatible = [];
			foreach ($chart['numericColumns'] ?? [] as $column)
			{
				if (!in_array($column, $missing, true) && !self::isNumericType((string)($columnTypes[$column] ?? '')))
				{
					$incompatible[] = $column . ' (numeric type required)';
				}
			}
			if ($missing !== [] || $incompatible !== [])
			{
				$broken[] = [
					'id' => $chart['id'], 'name' => $chart['name'],
					'missing' => array_merge($missing, $incompatible),
				];
			}
		}

		return $broken;
	}

	/**
	 * @return string[]|null Null when SQL expressions or saved metrics hide physical dependencies.
	 */
	public static function columnsOf(mixed $params): ?array
	{
		if (is_string($params))
		{
			try
			{
				$params = Json::decode($params);
			}
			catch (\Throwable)
			{
				return null;
			}
		}
		if (!is_array($params))
		{
			return null;
		}

		$metrics = self::metricsOf($params);
		if ($metrics === null)
		{
			return null;
		}
		$columns = [];
		foreach ($metrics as $metric)
		{
			$column = $metric['column']['column_name'];
			if ($column === '*' && strtoupper(trim((string)($metric['aggregate'] ?? ''))) === 'COUNT')
			{
				continue;
			}
			$columns[] = $column;
		}
		foreach (['groupby', 'columns', 'all_columns', 'groupbyRows', 'groupbyColumns', 'groupby_b'] as $key)
		{
			if (isset($params[$key]) && !is_array($params[$key]))
			{
				return null;
			}
			foreach ($params[$key] ?? [] as $column)
			{
				if (!is_string($column) || $column === '')
				{
					return null;
				}
				$columns[] = $column;
			}
		}
		foreach (['x_axis', 'granularity_sqla', 'series', 'entity'] as $key)
		{
			if (isset($params[$key]) && !is_string($params[$key]))
			{
				return null;
			}
			$columns[] = $params[$key] ?? null;
		}
		if (isset($params['order_by_cols']) && !is_array($params['order_by_cols']))
		{
			return null;
		}
		foreach ($params['order_by_cols'] ?? [] as $order)
		{
			if (!is_string($order) || !str_starts_with(ltrim($order), '['))
			{
				return null;
			}
			try
			{
				$order = Json::decode($order);
			}
			catch (\Throwable)
			{
				return null;
			}
			if (
				!is_array($order) || !array_is_list($order) || count($order) !== 2
				|| !is_string($order[0]) || $order[0] === '' || !is_bool($order[1])
			)
			{
				return null;
			}
			$columns[] = $order[0];
		}
		foreach (['adhoc_filters', 'adhoc_filters_b'] as $key)
		{
			if (isset($params[$key]) && !is_array($params[$key]))
			{
				return null;
			}
			foreach ($params[$key] ?? [] as $filter)
			{
				if (
					!is_array($filter) || ($filter['expressionType'] ?? 'SIMPLE') !== 'SIMPLE'
					|| !is_string($filter['subject'] ?? null) || $filter['subject'] === ''
				)
				{
					return null;
				}
				$columns[] = $filter['subject'];
			}
		}

		return array_values(array_unique(array_filter(
			$columns,
			static fn(mixed $column): bool => is_string($column) && $column !== '',
		)));
	}

	private static function metricsOf(array $params): ?array
	{
		$metrics = [];
		foreach (['metrics', 'metrics_b', 'percent_metrics'] as $key)
		{
			if (isset($params[$key]) && !is_array($params[$key]))
			{
				return null;
			}
			foreach ($params[$key] ?? [] as $metric)
			{
				$metrics[] = $metric;
			}
		}
		foreach (['metric', 'x', 'y', 'size', 'orderby'] as $key)
		{
			if (isset($params[$key]) && $params[$key] !== '')
			{
				$metrics[] = $params[$key];
			}
		}
		foreach ($metrics as $metric)
		{
			if (
				!is_array($metric) || ($metric['expressionType'] ?? 'SIMPLE') !== 'SIMPLE'
				|| isset($metric['sqlExpression']) || !empty($metric['column']['expression'])
				|| !is_string($metric['column']['column_name'] ?? null) || $metric['column']['column_name'] === ''
			)
			{
				return null;
			}
		}

		return $metrics;
	}

	private static function numericColumnsOf(array $params): array
	{
		$columns = [];
		foreach (self::metricsOf($params) ?? [] as $metric)
		{
			$aggregate = strtoupper(trim((string)($metric['aggregate'] ?? '')));
			if (in_array($aggregate, self::NUMERIC_AGGREGATES, true))
			{
				$columns[] = $metric['column']['column_name'];
			}
		}

		return array_values(array_unique($columns));
	}

	private static function isNumericType(string $type): bool
	{
		return preg_match(
			'/^(?:TINYINT|SMALLINT|INTEGER|INT|BIGINT|REAL|FLOAT|DOUBLE(?: PRECISION)?|DECIMAL|NUMERIC)'
				. '(?:\s*\([^)]*\))?$/D',
			strtoupper(trim($type)),
		) === 1;
	}

	public static function refusal(array $broken): Error
	{
		$parts = array_map(
			static fn(array $chart): string => '"' . $chart['name'] . '" (id ' . $chart['id'] . '): '
				. implode(', ', $chart['missing']),
			$broken,
		);

		return new Error(
			'The new SQL does not preserve columns required by the charts: ' . implode('; ', $parts)
			. '. The previous SQL is kept. Keep these columns in the query or change the charts first.',
		);
	}
}
