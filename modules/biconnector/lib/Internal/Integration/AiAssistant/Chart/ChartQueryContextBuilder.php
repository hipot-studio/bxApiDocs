<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\Chart;

use Bitrix\BIConnector\Superset\Dashboard\EmbeddedFilter\DateTime;
use Bitrix\Main\Web\Json;

/**
 * The stored query context of a chart the builder writes.
 *
 * Without a stored context the dashboard overview of the BI service rebuilds one from the chart params, and the
 * period of the caller reaches that query only as `from_dttm`/`to_dttm` of the dataset SQL: the TEMPORAL_RANGE
 * placeholder of the chart keeps "No filter", so a dataset without such a template is read for all time. The context
 * here is that same rebuilt query plus `granularity`, the column the service filters by the period, so the data of
 * the chart follows the period as in the dashboard UI. A context of a previous config is replaced, not kept.
 */
final class ChartQueryContextBuilder
{
	/**
	 * @param array $payload The chart payload of ChartParamsBuilder::build().
	 * @param bool $periodColumn Whether the service takes the temporal column for the period: it does only for
	 *     a column marked `is_dttm`, and replaces any other one with the main temporal column of the dataset.
	 */
	public static function attach(array $payload, string $temporalColumn, bool $periodColumn): array
	{
		$params = Json::decode((string)($payload['params'] ?? '{}'));
		if (!is_array($params) || $params === [])
		{
			return $payload;
		}

		$query = [];
		$columns = $params['groupby'] ?? null;
		if (empty($columns))
		{
			$columns = $params['columns'] ?? null;
		}
		if (empty($columns))
		{
			$columns = $params['all_columns'] ?? [];
		}
		$columns = array_values((array)$columns);
		$xAxis = $params['x_axis'] ?? null;
		if (is_string($xAxis) && $xAxis !== '' && !in_array($xAxis, $columns, true))
		{
			array_unshift($columns, $xAxis);
		}
		if ($columns !== [])
		{
			$query['columns'] = $columns;
		}

		$metrics = $params['metrics'] ?? [];
		if (empty($metrics) && !empty($params['metric']))
		{
			$metrics = [$params['metric']];
		}
		if (!empty($metrics))
		{
			$query['metrics'] = array_values($metrics);
			// The row limit of a pie and an aggregated table keeps the top rows by the first measure,
			// as the queries of their UI order them; a table sorted by the caller keeps its measure and direction.
			if (($params['viz_type'] ?? null) === 'table' && isset($params['timeseries_limit_metric']))
			{
				$query['orderby'] = [[$params['timeseries_limit_metric'], !($params['order_desc'] ?? true)]];
			}
			elseif (in_array($params['viz_type'] ?? null, ['pie', 'table'], true))
			{
				$query['orderby'] = [[$query['metrics'][0], false]];
			}
		}
		// A sorted bar, line or scatter: the rows come in the order its axis shows them.
		if (isset($params['x_axis_sort'], $params['x_axis_sort_asc']))
		{
			$ascending = (bool)$params['x_axis_sort_asc'];
			$byMetric = null;
			foreach ($query['metrics'] ?? [] as $metric)
			{
				if (is_array($metric) && ($metric['label'] ?? null) === $params['x_axis_sort'])
				{
					$byMetric = $metric;
					break;
				}
			}
			$query['orderby'] = [[$byMetric ?? (string)$params['x_axis_sort'], $ascending]];
		}

		$query['time_range'] = $params['time_range'] ?? DateTime::NO_TIME_RANGE;
		if ($periodColumn && $temporalColumn !== '')
		{
			$query['granularity'] = $temporalColumn;
		}
		if (isset($params['row_limit']))
		{
			$query['row_limit'] = (int)$params['row_limit'];
		}
		if (isset($params['order_desc']))
		{
			$query['order_desc'] = (bool)$params['order_desc'];
		}

		$filters = [];
		foreach ($params['adhoc_filters'] ?? [] as $filter)
		{
			if (is_array($filter) && ($filter['expressionType'] ?? null) === 'SIMPLE'
				&& ($filter['clause'] ?? null) === 'WHERE')
			{
				$filters[] = [
					'col' => $filter['subject'] ?? null,
					'op' => $filter['operator'] ?? null,
					'val' => $filter['comparator'] ?? null,
				];
			}
		}
		if ($filters !== [])
		{
			$query['filters'] = $filters;
		}

		$payload['query_context'] = Json::encode([
			'datasource' => ['id' => (int)($payload['datasource_id'] ?? 0), 'type' => 'table'],
			'force' => false,
			'queries' => [$query],
			// Decoded again as objects: an empty extra_form_data stays a JSON object, as the params keep it.
			'form_data' => json_decode((string)$payload['params'], false, 512, JSON_THROW_ON_ERROR),
			'result_format' => 'json',
			'result_type' => 'full',
		]);

		return $payload;
	}
}
