<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Support;

use Bitrix\Main\Error;
use Bitrix\Rest\V3\Structure\Filtering\Condition;
use Bitrix\Rest\V3\Structure\Filtering\Expressions\ColumnExpression;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Filtering\Operator;

/**
 * Server-side catalog boundary for product property resources.
 *
 * Engine applied the boundary to list/add/update/delete but not to get, so a single point builds
 * the same array filter for every read. The result is meant for
 * CatalogOrmRepository::getCollectionWithExtraFilters(), which ANDs it as a separate nested group.
 */
final class PropertyCatalogBoundary
{
	private const PROPERTY_COLUMN = 'IBLOCK_ID';

	private const PROPERTY_CHILD_COLUMN = 'PROPERTY.IBLOCK_ID';

	/** DTO fields addressing the boundary itself: negation over them is rejected, not narrowed. */
	private const GUARDED_FIELDS = ['iblockId', 'propertyId'];

	private const NO_IBLOCK = 0;

	/**
	 * Boundary for the property itself.
	 *
	 * @param list<int> $catalogIblockIds
	 * @return array<string, list<int>>
	 */
	public static function forProperty(array $catalogIblockIds): array
	{
		return self::build(self::PROPERTY_COLUMN, $catalogIblockIds);
	}

	/**
	 * Boundary for entities owned by a property: enum values, features, section links.
	 *
	 * @param list<int> $catalogIblockIds
	 * @return array<string, list<int>>
	 */
	public static function forPropertyChild(array $catalogIblockIds): array
	{
		return self::build(self::PROPERTY_CHILD_COLUMN, $catalogIblockIds);
	}

	/**
	 * The full filter tree is supported, except negation over the fields addressing the boundary:
	 * such a condition reads as "everything but X" while the boundary silently keeps it inside the
	 * catalog, so it is rejected instead of being narrowed without notice.
	 */
	public static function findUnsupportedNegation(?FilterStructure $filter): ?Error
	{
		if ($filter === null)
		{
			return null;
		}

		return self::walk($filter, $filter->isNegative());
	}

	/**
	 * @param list<int> $catalogIblockIds
	 * @return array<string, list<int>>
	 */
	private static function build(string $column, array $catalogIblockIds): array
	{
		// An empty IN renders as invalid SQL, so an empty catalog is expressed by an id no iblock
		// can have: the boundary stays a condition and the result stays empty.
		$ids = $catalogIblockIds === [] ? [self::NO_IBLOCK] : array_values($catalogIblockIds);

		return ['@' . $column => $ids];
	}

	/**
	 * Negations compose, they do not accumulate: a group inside a negated group is read positively
	 * again, and `!=` under a negated group reads as `=`. Only a condition whose resulting polarity
	 * is negative addresses "everything but X".
	 */
	private static function walk(FilterStructure $filter, bool $negated): ?Error
	{
		foreach ($filter->getConditions() as $condition)
		{
			if ($condition instanceof FilterStructure)
			{
				$error = self::walk($condition, $negated !== $condition->isNegative());
				if ($error !== null)
				{
					return $error;
				}

				continue;
			}

			if (!$condition instanceof Condition)
			{
				continue;
			}

			$isNegativeCondition = $negated !== ($condition->getOperator() === Operator::NotEqual);
			if (!$isNegativeCondition)
			{
				continue;
			}

			$field = self::resolveFieldName($condition->getLeftOperand());
			if ($field !== null && in_array($field, self::GUARDED_FIELDS, true))
			{
				return new Error("Filter negation over `{$field}` is not supported");
			}
		}

		return null;
	}

	private static function resolveFieldName(mixed $operand): ?string
	{
		if (is_string($operand))
		{
			return $operand;
		}

		if ($operand instanceof ColumnExpression)
		{
			return $operand->getProperty();
		}

		return null;
	}
}
