<?php

namespace Bitrix\Superset\Internal\Support;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Json;
use Bitrix\Superset\Internal\RequestResult;

final class SupersetSourceError
{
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
		$code = is_array($reason) ? ($reason['code'] ?? null) : null;
		$params = is_array($reason) ? ($reason['params'] ?? null) : null;
		$hasObjectParams = $params instanceof \stdClass
			|| (is_array($params) && !array_is_list($params));
		if (
			!is_array($reason) || count($reason) !== 4
			|| !is_string($code) || preg_match('/^[A-Z0-9_]{1,64}$/D', $code) !== 1
			|| !is_string($reason['message'] ?? null) || !is_string($reason['safe_message'] ?? null)
			|| !$hasObjectParams
		)
		{
			$code = 'UNKNOWN_ERROR';
		}
		$message = $code === 'TABLE_NOT_FOUND'
			? 'The source table was not found.'
			: 'The BI request could not be completed.';

		return [
			'code' => $code,
			'message' => $message,
			'safe_message' => $message,
			'params' => new \stdClass(),
		];
	}

	public static function fromBody(?array $body): array
	{
		if (ActAs::isTableAccessDenied($body) || ActAs::findForkRefusal($body) !== null)
		{
			return self::normalize(null);
		}

		foreach (is_array($body['errors'] ?? null) ? $body['errors'] : [] as $error)
		{
			if (
				is_array($error)
				&& in_array($error['error_type'] ?? null, [
					'QUERY_SECURITY_ACCESS_ERROR', 'TABLE_SECURITY_ACCESS_ERROR', 'DATASOURCE_SECURITY_ACCESS_ERROR',
				], true)
			)
			{
				return self::normalize(null);
			}
		}

		return self::normalize($body['reason'] ?? null);
	}

	public static function normalizePartialError(array $body): array
	{
		if (
			empty($body['stats_omitted'])
			&& (
				!empty($body['error']) || !empty($body['errors']) || ($body['status'] ?? null) === 'failed'
				|| in_array($body['error_code'] ?? null, ['chart_query_rejected', ActAs::TABLE_ACCESS_DENIED], true)
			)
		)
		{
			$body['reason'] = self::fromBody($body);
		}

		return $body;
	}

	public static function decodeObject(string $content): ?\stdClass
	{
		try
		{
			$raw = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
		}
		catch (\JsonException)
		{
			return null;
		}

		return $raw instanceof \stdClass ? $raw : null;
	}

	public static function decode(string $content, bool $partial = false): mixed
	{
		$body = Json::decode($content);
		if (!is_array($body))
		{
			return $body;
		}
		$hasRootReason = self::needsObjectParams($body['reason'] ?? null);
		$hasPartialReason = $partial && is_array($body['result'] ?? null)
			&& self::needsPartialObjectParams($body['result']);
		if (!$hasRootReason && !$hasPartialReason)
		{
			return $body;
		}
		$raw = self::decodeObject($content);
		if ($hasRootReason)
		{
			$body = self::restoreReason($body, $raw);
		}
		if ($hasPartialReason)
		{
			$body['result'] = self::restorePartialReasons($body['result'], $raw->result ?? null);
		}

		return $body;
	}

	public static function fromRequest(?RequestResult $requestResult): array
	{
		if ($requestResult === null || in_array($requestResult->getHttpStatus(), [401, 403], true))
		{
			return self::normalize(null);
		}
		try
		{
			$body = self::decode($requestResult->getAnswer());
		}
		catch (ArgumentException)
		{
			return self::normalize(null);
		}

		return self::fromBody(is_array($body) ? $body : null);
	}
}
