<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

final class ExclusionQuery
{
	private const MAX_NAME_LENGTH = 255;

	public readonly array $filter;
	public readonly ?array $cursor;

	public function __construct(
		array $filter = [],
		public readonly string $sortBy = 'id',
		public readonly string $direction = 'asc',
		public readonly int $pageSize = 20,
		?array $cursor = null,
	)
	{
		if (
			array_diff(array_keys($filter), ['entityId', 'name']) !== []
			|| !in_array($sortBy, ['id', 'name'], true)
			|| !in_array($direction, ['asc', 'desc'], true)
			|| !in_array($pageSize, [20, 50, 100], true)
		)
		{
			throw new \InvalidArgumentException('INVALID_ARGUMENT');
		}

		$normalized = [];
		if (array_key_exists('entityId', $filter))
		{
			$entityId = self::normalizePositiveInteger($filter['entityId']);
			if ($entityId === null)
			{
				throw new \InvalidArgumentException('INVALID_ARGUMENT');
			}
			$normalized['entityId'] = $entityId;
		}
		if (array_key_exists('name', $filter))
		{
			if (
				!is_string($filter['name'])
				|| mb_strlen($filter['name'], 'UTF-8') > self::MAX_NAME_LENGTH
			)
			{
				throw new \InvalidArgumentException('INVALID_ARGUMENT');
			}
			if ($filter['name'] !== '')
			{
				$normalized['name'] = $filter['name'];
			}
		}
		$this->filter = $normalized;
		$normalizedCursor = null;

		if ($cursor !== null)
		{
			$keys = $sortBy === 'name' ? ['entityId', 'titleValue'] : ['entityId'];
			$cursorEntityId = self::normalizePositiveInteger($cursor['entityId'] ?? null);
			if (
				array_diff(array_keys($cursor), $keys) !== []
				|| array_diff($keys, array_keys($cursor)) !== []
				|| $cursorEntityId === null
				|| ($sortBy === 'name' && !is_string($cursor['titleValue']))
			)
			{
				throw new \InvalidArgumentException('INVALID_ARGUMENT');
			}
			$normalizedCursor = [...$cursor, 'entityId' => $cursorEntityId];
		}
		$this->cursor = $normalizedCursor;
	}

	private static function normalizePositiveInteger(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value > 0 ? $value : null;
		}
		if (!is_string($value) || preg_match('/^[1-9][0-9]*$/D', $value) !== 1)
		{
			return null;
		}
		$integer = (int)$value;

		return (string)$integer === $value ? $integer : null;
	}
}
