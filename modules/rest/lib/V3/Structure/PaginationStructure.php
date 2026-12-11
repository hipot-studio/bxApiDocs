<?php

namespace Bitrix\Rest\V3\Structure;

use Bitrix\Rest\V3\Exception\InvalidPaginationException;
use Bitrix\Rest\V3\Interaction\Request\Request;

final class PaginationStructure extends Structure
{
	public const MAX_LIMIT = 1000;

	public const DEFAULT_LIMIT = 50;

	protected int $limit = self::DEFAULT_LIMIT;

	protected int $offset = 0;

	public static function create(mixed $value, ?string $dtoClass = null, ?Request $request = null): self
	{
		$structure = new self();

		if (isset($value['limit']))
		{
			if (!is_numeric($value['limit']) || $value['limit'] <= 0)
			{
				throw new InvalidPaginationException(['limit' => $value['limit']]);
			}

			$limit = $value['limit'] > self::MAX_LIMIT ? self::MAX_LIMIT : self::toInteger($value['limit']);
			if ($limit === null || $limit < 1)
			{
				throw new InvalidPaginationException(['limit' => $value['limit']]);
			}

			$structure->limit = $limit;
		}

		if (isset($value['offset']))
		{
			$offset = is_numeric($value['offset']) && $value['offset'] >= 0 ? self::toInteger($value['offset']) : null;
			if ($offset === null)
			{
				throw new InvalidPaginationException(['offset' => $value['offset']]);
			}

			$structure->offset = $offset;
		}

		if (isset($value['page']))
		{
			if (!is_numeric($value['page']))
			{
				throw new InvalidPaginationException(['page' => $value['page']]);
			}

			$page = $value['page'] > 0 ? self::toInteger($value['page']) : 0;
			if ($page === null || $page - 1 > intdiv(PHP_INT_MAX, $structure->limit))
			{
				throw new InvalidPaginationException(['page' => $value['page']]);
			}

			$structure->offset = $page > 1 ? ($page - 1) * $structure->limit : 0;
		}

		return $structure;
	}

	private static function toInteger(int|float|string $value): ?int
	{
		$number = is_string($value) ? $value + 0 : $value;
		if (is_int($number))
		{
			return $number;
		}

		// (float)PHP_INT_MAX rounds up to 2^63, which is already beyond int
		if (!is_finite($number) || $number < (float)PHP_INT_MIN || $number >= (float)PHP_INT_MAX)
		{
			return null;
		}

		return (int)$number;
	}

	public function getLimit(): int
	{
		return $this->limit;
	}

	public function getOffset(): int
	{
		return $this->offset;
	}
}
