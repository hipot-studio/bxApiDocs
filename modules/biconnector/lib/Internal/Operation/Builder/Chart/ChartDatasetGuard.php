<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Chart;

use Bitrix\BIConnector\Integration\Superset\Integrator\Dto\User;
use Bitrix\BIConnector\Internal\Operation\Builder\Argument\ArgumentViolationFormatter;
use Bitrix\BIConnector\Internal\Operation\Builder\EntityLookup;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\Main\Result;

final class ChartDatasetGuard
{
	public function validate(array $config, ?User $user, bool $allowMissingDataset = false): Result
	{
		$lookup = (new EntityLookup())->dataset((int)($config['datasetId'] ?? 0), $user);
		if (!$lookup->isSuccess())
		{
			if ($allowMissingDataset && $lookup->getErrors()[0]->getCode() === FailureCode::NotFound->value)
			{
				return new Result();
			}

			return $lookup;
		}

		$columns = [];
		foreach ($lookup->getData()['entity']['columns'] ?? [] as $column)
		{
			if (is_array($column) && is_string($column['column_name'] ?? null))
			{
				$columns[$column['column_name']] = $column;
			}
		}

		$temporalColumn = trim((string)($config['temporalColumn'] ?? ''));
		$temporal = $columns[$temporalColumn] ?? null;
		if ($temporal === null || !self::isTemporal($temporal))
		{
			return Refusal::error(
				FailureCode::InvalidArgument,
				'temporalColumn must reference a date/datetime column of the dataset.',
			);
		}

		$refusal = self::columnRefusal($config, $columns);
		if ($refusal !== null)
		{
			return $refusal;
		}

		return (new Result())->setData(['temporalIsDttm' => ($temporal['is_dttm'] ?? false) === true]);
	}

	/**
	 * The first column of the chart the dataset has not, or a SUM/AVG over a column that is not a number:
	 * the service saves such a chart and fails only when its query runs.
	 *
	 * @param array<string, array> $columns
	 */
	private static function columnRefusal(array $config, array $columns): ?Result
	{
		$references = [];
		foreach (array_values((array)($config['metrics'] ?? [])) as $index => $metric)
		{
			$metric = (array)$metric;
			$counted = in_array(strtoupper(trim((string)($metric['aggregate'] ?? ''))), ['COUNT', 'COUNT_DISTINCT'], true);
			// COUNT(*) counts the rows and names no column of the dataset.
			if (!$counted || trim((string)($metric['column'] ?? '')) !== '*')
			{
				$references['metrics[' . $index . '].column'] = $metric['column'] ?? null;
			}
		}
		foreach (array_values((array)($config['dimensions'] ?? [])) as $index => $dimension)
		{
			$references['dimensions[' . $index . ']'] = $dimension;
		}
		$references['xAxis'] = $config['xAxis'] ?? null;
		foreach (array_values((array)($config['filters'] ?? [])) as $index => $filter)
		{
			$references['filters[' . $index . '].column'] = ((array)$filter)['column'] ?? null;
		}

		foreach ($references as $path => $name)
		{
			$name = is_string($name) ? trim($name) : '';
			if ($name !== '' && !isset($columns[$name]))
			{
				return self::refuse($path, $path . ' must name a column of the dataset: `'
					. ArgumentViolationFormatter::identifier($name) . '` is not one of them. '
					. 'Read the columns with biconnector.builder.dataset.get.');
			}
		}

		foreach (array_values((array)($config['metrics'] ?? [])) as $index => $metric)
		{
			$metric = (array)$metric;
			$aggregate = strtoupper(trim((string)($metric['aggregate'] ?? '')));
			$type = $columns[trim((string)($metric['column'] ?? ''))]['type'] ?? null;
			if (in_array($aggregate, ['SUM', 'AVG'], true) && is_string($type) && !self::isNumericOrUnknown($type))
			{
				return self::refuse(
					'metrics[' . $index . '].aggregate',
					'metrics[' . $index . '].aggregate ' . $aggregate . ' needs a numeric column: `'
						. ArgumentViolationFormatter::identifier(trim((string)$metric['column'])) . '` is of type '
						. ArgumentViolationFormatter::identifier($type) . '. Use COUNT, COUNT_DISTINCT, MIN or MAX.',
				);
			}
		}

		return null;
	}

	private static function refuse(string $path, string $message): Result
	{
		return Refusal::error(FailureCode::InvalidArgument, $message)->setData(['argumentPath' => $path]);
	}

	/**
	 * Only a type that is plainly not a number refuses SUM/AVG: an unknown type of a database is let through.
	 */
	private static function isNumericOrUnknown(string $type): bool
	{
		return preg_match(
			'/^\s*(VARCHAR|CHAR|STRING|TEXT|BOOLEAN|BOOL|DATE|DATETIME|TIMESTAMP|TIME|INTERVAL|JSON|VARBINARY|'
				. 'UUID|ARRAY|MAP|ROW|IPADDRESS)(?![A-Z0-9_])/i',
			$type,
		) !== 1;
	}

	/**
	 * The column type decides, not the `is_dttm` mark a user may set on any column. Columns written through
	 * the proxy are typed DATE/DATETIME, while an SQL dataset carries the type of its database,
	 * such as `TIMESTAMP(3)` in Trino.
	 */
	private static function isTemporal(array $column): bool
	{
		$type = $column['type'] ?? null;

		return is_string($type) && preg_match('/^\s*(DATE|DATETIME|TIMESTAMP)(?![A-Z0-9_])/i', $type) === 1;
	}
}
