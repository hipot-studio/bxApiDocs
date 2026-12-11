<?php

declare(strict_types=1);

namespace Bitrix\Rest\V3\Realisation\Field;

use Bitrix\Main\DB\Order;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Structure\Filtering\Condition;
use Bitrix\Rest\V3\Structure\Filtering\Expressions\Expression;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Filtering\Logic;
use Bitrix\Rest\V3\Structure\Filtering\Operator;
use Bitrix\Rest\V3\Structure\Ordering\OrderItem;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;

/**
 * Applies the filter, the order and the pagination of a list request to rows already loaded in memory.
 *
 * @internal
 */
final class ListQuery
{
	/**
	 * @param array<int|string, array<string, mixed>> $rows DTO values by property names
	 *
	 * @return list<int|string> keys of $rows in the order of the result
	 * @throws InvalidFilterException
	 */
	public static function apply(
		array $rows,
		?FilterStructure $filter,
		?OrderStructure $order,
		?PaginationStructure $pagination,
	): array
	{
		if ($filter !== null)
		{
			self::assertEvaluable($filter);
			$rows = array_filter($rows, static fn(array $row): bool => self::matchesGroup($row, $filter));
		}

		$keys = array_keys($rows);

		if ($order !== null && !empty($order->getItems()))
		{
			$keys = self::sortKeys($rows, $keys, $order->getItems());
		}

		if ($pagination !== null)
		{
			$keys = array_slice($keys, $pagination->getOffset(), $pagination->getLimit());
		}

		return $keys;
	}

	/**
	 * @throws InvalidFilterException
	 */
	private static function assertEvaluable(FilterStructure $filter): void
	{
		foreach ($filter->getConditions() as $condition)
		{
			if ($condition instanceof FilterStructure)
			{
				self::assertEvaluable($condition);

				continue;
			}

			if (!$condition instanceof Condition || !self::isEvaluable($condition))
			{
				throw new InvalidFilterException($filter->getList());
			}
		}
	}

	private static function isEvaluable(Condition $condition): bool
	{
		$value = $condition->getRightOperand();

		if (!is_string($condition->getLeftOperand()) || $value instanceof Expression)
		{
			return false;
		}

		return match ($condition->getOperator())
		{
			Operator::In => is_array($value),
			Operator::Between => is_array($value) && count($value) === 2,
			default => true,
		};
	}

	private static function matchesGroup(array $row, FilterStructure $filter): bool
	{
		$conditions = $filter->getConditions();
		if (empty($conditions))
		{
			return true;
		}

		$isOr = $filter->logic() === Logic::Or;
		$matches = !$isOr;

		foreach ($conditions as $condition)
		{
			$matches = $condition instanceof FilterStructure
				? self::matchesGroup($row, $condition)
				: self::matchesCondition($row, $condition)
			;

			if ($matches === $isOr)
			{
				break;
			}
		}

		return $filter->isNegative() ? !$matches : $matches;
	}

	private static function matchesCondition(array $row, Condition $condition): bool
	{
		$value = $row[$condition->getLeftOperand()] ?? null;
		$operand = $condition->getRightOperand();

		return match ($condition->getOperator())
		{
			Operator::Equal => $value === $operand,
			Operator::NotEqual => $value !== $operand,
			Operator::In => in_array($value, $operand, true),
			Operator::Between => self::isBetween($value, ...array_values($operand)),
			default => self::compares($value, $condition->getOperator(), $operand),
		};
	}

	/**
	 * Like SQL, a range never matches an empty value.
	 */
	private static function compares(mixed $value, Operator $operator, mixed $operand): bool
	{
		if ($value === null || $operand === null)
		{
			return false;
		}

		return match ($operator)
		{
			Operator::Greater => $value > $operand,
			Operator::GreaterOrEqual => $value >= $operand,
			Operator::Less => $value < $operand,
			Operator::LessOrEqual => $value <= $operand,
		};
	}

	private static function isBetween(mixed $value, mixed $min, mixed $max): bool
	{
		return
			self::compares($value, Operator::GreaterOrEqual, $min)
			&& self::compares($value, Operator::LessOrEqual, $max)
		;
	}

	/**
	 * @param list<int|string> $keys
	 * @param OrderItem[] $items
	 *
	 * @return list<int|string>
	 */
	private static function sortKeys(array $rows, array $keys, array $items): array
	{
		usort(
			$keys,
			static function (int|string $left, int|string $right) use ($rows, $items): int {
				foreach ($items as $item)
				{
					$property = $item->getProperty();
					$comparison = ($rows[$left][$property] ?? null) <=> ($rows[$right][$property] ?? null);
					if ($comparison !== 0)
					{
						return $item->getOrder() === Order::Desc ? -$comparison : $comparison;
					}
				}

				return 0;
			},
		);

		return $keys;
	}
}
