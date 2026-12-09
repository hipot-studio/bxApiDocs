<?php

namespace Bitrix\Recyclebin\Internals;

final class TildeKeyFilter
{
	private const DEFAULT_MAX_DEPTH = 4096;

	public static function filter(string $payload, ?bool &$isRefused = null): string
	{
		$isRefused = false;

		if (!str_contains($payload, '~') && stripos($payload, '\7e') === false)
		{
			return $payload;
		}

		$data = @unserialize($payload, ['allowed_classes' => false]);
		if ($data === false && $payload !== 'b:0;')
		{
			return $payload;
		}

		if (!is_array($data))
		{
			return $payload;
		}

		$budget = strlen($payload);
		$maxDepth = (int)ini_get('unserialize_max_depth') ?: self::DEFAULT_MAX_DEPTH;
		$hasTildeKeys = false;

		if (!self::filterArray($data, $budget, 1, $maxDepth, $hasTildeKeys))
		{
			$isRefused = true;
			unset($data);

			return '';
		}

		if (!$hasTildeKeys)
		{
			unset($data);

			return $payload;
		}

		$result = serialize($data);
		unset($data);

		return $result;
	}

	private static function filterArray(
		array &$data,
		int &$budget,
		int $depth,
		int $maxDepth,
		bool &$hasTildeKeys,
	): bool
	{
		if ($depth > $maxDepth)
		{
			return false;
		}

		foreach ($data as $key => &$value)
		{
			if (--$budget < 0)
			{
				return false;
			}

			if (is_string($key) && str_starts_with($key, '~'))
			{
				unset($data[$key]);
				$hasTildeKeys = true;
				continue;
			}

			if (is_array($value))
			{
				if (!self::filterArray($value, $budget, $depth + 1, $maxDepth, $hasTildeKeys))
				{
					return false;
				}
			}
		}
		unset($value);

		return true;
	}
}
