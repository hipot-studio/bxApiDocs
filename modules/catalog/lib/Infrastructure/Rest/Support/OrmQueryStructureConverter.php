<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Support;

use Bitrix\Main\ORM\Query\Filter\Condition as OrmCondition;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\Text\StringHelper;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Structure\FieldsConverter;
use Bitrix\Rest\V3\Structure\Filtering\Condition;
use Bitrix\Rest\V3\Structure\Filtering\Expressions\ColumnExpression;
use Bitrix\Rest\V3\Structure\Filtering\Expressions\Expression;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Filtering\FilterValidator;
use Bitrix\Rest\V3\Structure\Filtering\Operator;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * Translates V3 select/order/filter structures of one resource into ORM query parts.
 *
 * A DTO field maps to the UPPER_SNAKE column of the same name; a resource whose column differs
 * passes the exception in $columnAliases. The primary columns are always read and give the
 * default order, so a collection is always buildable and the page is stable.
 */
final class OrmQueryStructureConverter
{
	/**
	 * @param class-string<Dto> $dtoClass resource DTO the default select is taken from
	 * @param non-empty-list<string> $primaryColumns
	 * @param array<string, string> $columnAliases DTO field name => ORM column
	 * @param list<string> $nullableFlagFields DTO flag fields whose switched off state may be stored as NULL
	 */
	public function __construct(
		private readonly string $dtoClass,
		private readonly array $primaryColumns,
		private readonly array $columnAliases = [],
		private readonly array $nullableFlagFields = [],
	)
	{
	}

	/**
	 * @return list<string>
	 */
	public function toSelect(?SelectStructure $select): array
	{
		$properties = $select?->getList() ?? [];
		if ($properties === [])
		{
			foreach ($this->dtoClass::create()->getFields() as $field)
			{
				$properties[] = $field->getPropertyName();
			}
		}

		$columns = $this->primaryColumns;
		foreach ($properties as $property)
		{
			$columns[] = $this->toColumn((string)$property);
		}

		return array_values(array_unique($columns));
	}

	/**
	 * @return array<string, string>
	 */
	public function toOrder(?OrderStructure $order): array
	{
		$items = $order?->getList() ?? [];
		if ($items === [])
		{
			return [$this->primaryColumns[0] => 'ASC'];
		}

		$result = [];
		foreach ($items as $property => $direction)
		{
			$result[$this->toColumn((string)$property)] = $direction;
		}

		return $result;
	}

	/**
	 * @throws InvalidFilterException a condition the query cannot express
	 */
	public function toFilter(?FilterStructure $filter): ?ConditionTree
	{
		if ($filter === null || $filter->getConditions() === [])
		{
			return null;
		}

		return $this->toConditionTree($filter, $filter->isNegative());
	}

	/**
	 * Negations compose, they do not accumulate: a group inside a negated group is read positively
	 * again. So the polarity a condition is finally read under is the XOR of the negations above it,
	 * and it is carried down instead of being read off the nearest group.
	 *
	 * @throws InvalidFilterException
	 */
	private function toConditionTree(FilterStructure $filter, bool $negated): ConditionTree
	{
		$tree = new ConditionTree();
		$tree->logic($filter->logic()->value);
		$tree->negative($filter->isNegative());

		foreach ($filter->getConditions() as $condition)
		{
			if ($condition instanceof FilterStructure)
			{
				if ($condition->getConditions() === [])
				{
					continue;
				}

				$tree->where($this->toConditionTree($condition, $negated !== $condition->isNegative()));

				continue;
			}

			if (!$condition instanceof Condition)
			{
				continue;
			}

			$tree->where($this->toOrmCondition($condition, $negated));
		}

		return $tree;
	}

	/**
	 * A flag declared as nullable is stored either as 'N' or as NULL when it is switched off, and
	 * the mapper answers both as `false`. A condition addressing such a flag is therefore given to
	 * the query as a predicate that reads a row stored as NULL exactly as the `false` the resource
	 * has just answered for it, or the resource would not find that row back:
	 *
	 * - a condition the switched off state satisfies is widened to the NULL shape as well;
	 * - a condition it does not satisfy already drops the row, because a comparison with NULL is
	 *   NULL rather than true. Under an odd number of negations that is not enough: the negation
	 *   above would read NULL back as NULL and drop the row again, so there the condition is made
	 *   never NULL and the negation stays classical.
	 *
	 * @throws InvalidFilterException
	 */
	private function toOrmCondition(Condition $condition, bool $negated): OrmCondition|ConditionTree
	{
		$field = $this->toFieldName($condition->getLeftOperand());
		$column = $this->toColumn($field);
		$operator = $condition->getOperator();
		$value = $this->toPlainValue($condition);
		if ($condition->getLeftOperand() instanceof ColumnExpression)
		{
			$value = $this->toTypedValue($field, $operator, $value);
		}

		$plain = new OrmCondition($column, $operator->value, $value);
		if (!in_array($field, $this->nullableFlagFields, true))
		{
			return $plain;
		}

		if ($this->selectsSwitchedOffFlag($operator, $value))
		{
			return $this->withNullRows($column, $plain);
		}

		return $negated ? $this->withoutNullRows($column, $plain) : $plain;
	}

	/**
	 * `<condition> OR COL IS NULL` — the NULL shape of the switched off state answers the condition
	 * together with the plain 'N'. The predicate is never NULL itself, so a negation above it stays
	 * classical.
	 */
	private function withNullRows(string $column, OrmCondition $condition): ConditionTree
	{
		$tree = new ConditionTree();
		$tree->logic(ConditionTree::LOGIC_OR);
		$tree->where($condition);
		$tree->whereNull($column);

		return $tree;
	}

	/**
	 * `<condition> AND COL IS NOT NULL` — a row stored as NULL is rejected by a defined false rather
	 * than by NULL, so the negation above reads it back in instead of dropping it a second time.
	 */
	private function withoutNullRows(string $column, OrmCondition $condition): ConditionTree
	{
		$tree = new ConditionTree();
		$tree->where($condition);
		$tree->whereNotNull($column);

		return $tree;
	}

	/**
	 * Whether the switched off state satisfies the condition. The flag has two values ordered as
	 * `false < true`, so an ordinal comparison degenerates into one of four answers: `< true` and
	 * `<= false` select the switched off state alone, `<= true` and `>= false` hold over the whole
	 * domain and so select it as well, `> false` and `>= true` select the switched on state alone,
	 * and `< false` and `> true` select nothing at all.
	 */
	private function selectsSwitchedOffFlag(Operator $operator, mixed $value): bool
	{
		return match ($operator)
		{
			Operator::Equal => $value === false,
			Operator::NotEqual => $value === true,
			Operator::In => is_array($value) && in_array(false, $value, true),
			Operator::Less => $value === true,
			Operator::LessOrEqual => is_bool($value),
			Operator::GreaterOrEqual => $value === false,
			default => false,
		};
	}

	/**
	 * The transport accepts an expression as an operand. A column expression names a resource field
	 * and reads exactly as that field; any other expression has no column behind it, so it is
	 * refused instead of reaching the query as an object.
	 *
	 * @throws InvalidFilterException
	 */
	private function toFieldName(mixed $operand): string
	{
		if (is_string($operand))
		{
			return $operand;
		}

		if ($operand instanceof ColumnExpression)
		{
			return $operand->getProperty();
		}

		throw new InvalidFilterException('filter');
	}

	/**
	 * Comparing a field with another field or with a computed expression is not supported here.
	 *
	 * An empty `in` set the transport lets through (it only checks for an array) has no column value
	 * behind it and would reach the query as `COL IN ()`, which is not valid SQL. The bridge does not
	 * guess an intent for it and refuses it the same way.
	 *
	 * @throws InvalidFilterException
	 */
	private function toPlainValue(Condition $condition): mixed
	{
		$value = $condition->getRightOperand();

		if ($value instanceof Expression)
		{
			throw new InvalidFilterException('filter');
		}

		if ($condition->getOperator() === Operator::In && $value === [])
		{
			throw new InvalidFilterException('filter');
		}

		return $value;
	}

	/**
	 * The transport converts and checks the right operand against the DTO field only when the left
	 * operand is a plain field name: `FilterStructure` has no field to read a type from once the
	 * operand is an expression, and `FilterValidator` skips the shape and type checks for it. So a
	 * column expression, which does name a field, is put back through the same mechanism here —
	 * otherwise a date would reach the query as a string and an `in`/`between` of the wrong shape
	 * would reach it as broken SQL instead of a filter error.
	 *
	 * @throws InvalidFilterException
	 */
	private function toTypedValue(string $field, Operator $operator, mixed $value): mixed
	{
		$dto = $this->dtoClass::create();
		$dtoField = $dto->getFields()[$field] ?? null;
		if ($dtoField === null)
		{
			throw new InvalidFilterException('filter');
		}

		$typed = is_array($value)
			? array_map(
				static fn (mixed $item): mixed => FieldsConverter::convertValueByDtoField($dtoField, $item),
				$value,
			)
			: FieldsConverter::convertValueByDtoField($dtoField, $value)
		;

		FilterValidator::validateOperands(new Condition($field, $operator, $typed), $dto);

		return $typed;
	}

	private function toColumn(string $property): string
	{
		return $this->columnAliases[$property] ?? strtoupper(StringHelper::camel2snake($property));
	}
}
