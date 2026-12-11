<?php

namespace Bitrix\BIConnector\Integration\Superset\Integrator;

final class SourceError
{
	public const TABLE_NOT_FOUND = 'TABLE_NOT_FOUND';
	public const UNKNOWN_ERROR = 'UNKNOWN_ERROR';

	public static function needsObjectParams(mixed $reason): bool
	{
		return is_array($reason) && is_array($reason['params'] ?? null) && array_is_list($reason['params']);
	}

	public static function needsPartialObjectParams(array $body): bool
	{
		if (self::needsObjectParams($body['reason'] ?? null))
		{
			return true;
		}
		foreach (is_array($body['charts'] ?? null) ? $body['charts'] : [] as $chart)
		{
			if (!is_array($chart))
			{
				continue;
			}
			if (self::needsObjectParams($chart['reason'] ?? null))
			{
				return true;
			}
			foreach (is_array($chart['query_result'] ?? null) ? $chart['query_result'] : [] as $query)
			{
				if (is_array($query) && self::needsObjectParams($query['reason'] ?? null))
				{
					return true;
				}
			}
		}

		return false;
	}

	public static function restoreReason(array $body, mixed $raw): array
	{
		if (is_array($body['reason'] ?? null) && $raw instanceof \stdClass
			&& ($raw->reason ?? null) instanceof \stdClass && ($raw->reason->params ?? null) instanceof \stdClass)
		{
			$body['reason']['params'] = $raw->reason->params;
		}

		return $body;
	}

	public static function restorePartialReasons(array $body, mixed $raw): array
	{
		$body = self::restoreReason($body, $raw);
		$rawCharts = (array)($raw instanceof \stdClass ? ($raw->charts ?? null) : null);
		foreach (is_array($body['charts'] ?? null) ? $body['charts'] : [] as $key => $chart)
		{
			if (!is_array($chart))
			{
				continue;
			}
			$rawChart = $rawCharts[$key] ?? null;
			$chart = self::restoreReason($chart, $rawChart);
			$rawQueries = (array)($rawChart instanceof \stdClass ? ($rawChart->query_result ?? null) : null);
			foreach (is_array($chart['query_result'] ?? null) ? $chart['query_result'] : [] as $index => $query)
			{
				if (is_array($query))
				{
					$chart['query_result'][$index] = self::restoreReason($query, $rawQueries[$index] ?? null);
				}
			}
			$body['charts'][$key] = $chart;
		}

		return $body;
	}

	public static function normalize(mixed $reason): array
	{
		$valid = is_array($reason)
			&& count($reason) === 4
			&& is_string($reason['code'] ?? null)
			&& is_string($reason['message'] ?? null)
			&& is_string($reason['safe_message'] ?? null)
			&& (
				($reason['params'] ?? null) instanceof \stdClass
				|| (is_array($reason['params'] ?? null)
					&& !array_is_list($reason['params']))
			)
		;
		$code = $valid ? $reason['code'] : null;
		if (!is_string($code) || preg_match('/\A[A-Z0-9_]{1,64}\z/D', $code) !== 1)
		{
			$code = self::UNKNOWN_ERROR;
		}

		$message = $code === self::TABLE_NOT_FOUND
			? 'The source table was not found.'
			: 'The BI request could not be completed.'
		;

		return [
			'code' => $code,
			'message' => $message,
			'safe_message' => $message,
			'params' => new \stdClass(),
		];
	}
}
