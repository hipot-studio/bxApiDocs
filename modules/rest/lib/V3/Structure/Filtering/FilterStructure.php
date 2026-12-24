<?php

namespace Bitrix\Rest\V3\Structure\Filtering;

use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Exception\UnknownDtoPropertyException;
use Bitrix\Rest\V3\Exception\UnknownFilterOperatorException;
use Bitrix\Rest\V3\Exception\Validation\DtoFieldRequiredAttributeException;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\FieldsConverter;
use Bitrix\Rest\V3\Structure\ReferencesDtoFields;
use Bitrix\Rest\V3\Structure\Structure;

final class FilterStructure extends Structure implements ReferencesDtoFields
{
	/** @var Condition[]|static[] */
	protected array $conditions = [];

	protected array $rawData = [];

	/** @var Logic All 0-level conditions will be imploded by this logic */
	protected Logic $logic = Logic::And;

	/** @var bool Whether to set NOT before all the conditions */
	protected bool $isNegative = false;

	protected \StringBackedEnum $operator;

	public static function create(mixed $value, string $dtoClass, Request $request): self
	{
		$value = (array)$value;

		/** @var Dto $dto */
		$dto = self::getDto($dtoClass);

		return self::fillStructure($value, $dto);
	}

	/**
	 * Walks the raw filter the way fillStructure() and Condition::__construct() read it.
	 *
	 * @return list<string>
	 * @throws InvalidFilterException
	 */
	public static function getReferencedFields(mixed $value): array
	{
		$fields = [];
		self::collectNodeFields((array)$value, $fields);

		return array_values(array_unique($fields));
	}

	/**
	 * @param list<string> $fields
	 * @throws InvalidFilterException
	 */
	private static function collectNodeFields(mixed $node, array &$fields): void
	{
		if (!is_array($node))
		{
			throw new InvalidFilterException($node);
		}

		if (!self::isGroupNode($node))
		{
			self::collectSimpleConditionFields($node, $fields);

			return;
		}

		if (!isset($node['conditions']) || !is_array($node['conditions']))
		{
			throw new InvalidFilterException($node);
		}

		foreach ($node['conditions'] as $conditionItem)
		{
			if (!is_array($conditionItem) || !self::isGroupNode($conditionItem))
			{
				self::collectNodeFields($conditionItem, $fields);

				continue;
			}

			match ($conditionItem['type'] ?? null)
			{
				'filter' => self::collectNodeFields($conditionItem, $fields),
				'condition' => self::collectStaticConditionFields($conditionItem, $fields),
				default => throw new InvalidFilterException($conditionItem),
			};
		}
	}

	private static function isGroupNode(array $node): bool
	{
		return isset($node['type']) || isset($node['logic']) || isset($node['conditions']) || isset($node['negative']);
	}

	/**
	 * @param list<string> $fields
	 * @throws InvalidFilterException
	 */
	private static function collectSimpleConditionFields(array $node, array &$fields): void
	{
		if (empty($node))
		{
			return;
		}

		if (is_array($node[0] ?? null) && !isset($node[0]['expression']))
		{
			foreach ($node as $item)
			{
				self::collectNodeFields($item, $fields);
			}

			return;
		}

		$count = count($node);
		if (!array_key_exists(0, $node) || ($count !== 2 && $count !== 3))
		{
			throw new InvalidFilterException($node);
		}

		self::collectLeftOperandFields($node[0], $fields);
		self::collectRightOperandFields($count === 3 ? ($node[2] ?? null) : ($node[1] ?? null), $fields);
	}

	/**
	 * @param list<string> $fields
	 * @throws InvalidFilterException
	 */
	private static function collectStaticConditionFields(array $conditionItem, array &$fields): void
	{
		self::collectLeftOperandFields($conditionItem['leftOperand'] ?? null, $fields);
		self::collectRightOperandFields($conditionItem['rightOperand'] ?? null, $fields);
	}

	/**
	 * @param list<string> $fields
	 * @throws InvalidFilterException
	 */
	private static function collectLeftOperandFields(mixed $operand, array &$fields): void
	{
		if (is_string($operand))
		{
			$fields[] = $operand;

			return;
		}

		if (is_array($operand) && isset($operand['expression']))
		{
			self::collectExpressionFields($operand, $fields);

			return;
		}

		if (is_scalar($operand))
		{
			// FilterValidator looks such an operand up among the DTO fields as a key
			$fields[] = (string)$operand;

			return;
		}

		throw new InvalidFilterException(['leftOperand' => $operand]);
	}

	/**
	 * A value becomes a column only through an expression, anything else is kept as a plain value.
	 *
	 * @param list<string> $fields
	 * @throws InvalidFilterException
	 */
	private static function collectRightOperandFields(mixed $operand, array &$fields): void
	{
		if (is_array($operand) && isset($operand['expression']))
		{
			self::collectExpressionFields($operand, $fields);
		}
	}

	/**
	 * Expressions\Factory casts parameters to an array and passes them to the expression as column names.
	 *
	 * @param list<string> $fields
	 * @throws InvalidFilterException
	 */
	private static function collectExpressionFields(array $operand, array &$fields): void
	{
		$parameters = (array)($operand['parameters'] ?? null);
		if ($parameters === [])
		{
			throw new InvalidFilterException($operand);
		}

		foreach ($parameters as $parameter)
		{
			if (!is_string($parameter) || $parameter === '')
			{
				throw new InvalidFilterException($operand);
			}

			$fields[] = $parameter;
		}
	}

	/**
	 * Sets logic for conditions imploding and returns self
	 * Returns current logic when no argument passed
	 *
	 * @param ?Logic $logic
	 *
	 * @return $this|Logic
	 */
	public function logic(?Logic $logic = null): static|Logic
	{
		if ($logic === null)
		{
			return $this->logic;
		}

		$this->logic = $logic;

		return $this;
	}

	/**
	 * Sets NOT before all the conditions.
	 *
	 * @param bool $negative
	 *
	 * @return $this
	 */
	public function negative(bool $negative = true): static
	{
		$this->isNegative = $negative;

		return $this;
	}

	public function isNegative(): bool
	{
		return $this->isNegative;
	}

	/**
	 * General condition. In regular case used with 3 parameters:
	 *   where(columnName, operator, value), e.g. ('id', '=', 1); ('salary', '>', '500')
	 *
	 * List of available operators can be found in Operator class.
	 * @param mixed ...$filter
	 *
	 * @return $this
	 *
	 * @throws InvalidFilterException
	 * @throws UnknownFilterOperatorException
	 * @see Operator::$operators
	 *
	 * Can be used in short format:
	 *   where(columnName, value), with operator '=' by default
	 * Can be used in ultra short format:
	 *   where(columnName), for boolean fields only
	 *
	 * Can be used for subfilter set:
	 *   where(Filter subfilter)
	 *
	 * Instead of columnName, you can use runtime field:
	 *   where(new ExpressionField('TMP', 'CONCAT(%s, %s)', ["NAME", "LAST_NAME"]), 'Anton Ivanov')
	 *     or with expr helper
	 *   where(Query::expr()->concat("NAME", "LAST_NAME"), 'Anton Ivanov')
	 */
	public function where(...$filter): static
	{
		$this->conditions[] = match (count($filter))
		{
			1 => $this->handleSingleFilter($filter[0]),
			2 => $this->createCondition($filter[0], is_array($filter[1]) ? Operator::In : Operator::Equal, $filter[1]),
			3 => $this->createCondition($filter[0], $filter[1], $filter[2]),
			default => throw new InvalidFilterException($filter),
		};

		return $this;
	}

	/**
	 * @throws InvalidFilterException
	 * @throws UnknownFilterOperatorException
	 */
	private function handleSingleFilter(mixed $filter): Condition|array
	{
		return match (true)
		{
			$filter instanceof static, $filter instanceof Condition => $filter,
			is_array($filter) => $this->handleArrayFilter($filter),
			default => $this->createCondition($filter, Operator::Equal, true),
		};
	}

	/**
	 * @throws InvalidFilterException
	 * @throws UnknownFilterOperatorException
	 */
	private function handleArrayFilter(array $filter): array
	{
		$conditions = [];
		foreach ($filter as $condition)
		{
			$conditions[] = $this->where(...$condition);
		}

		return $conditions;
	}

	/**
	 * @throws UnknownFilterOperatorException
	 * @throws InvalidFilterException
	 */
	private function createCondition(mixed $column, Operator|string|null $operator, mixed $value): Condition
	{
		$operator = $operator instanceof Operator
			? $operator
			: FilterValidator::validateOperator($operator, allowLike: true)
		;

		return new Condition($column, $operator, $value);
	}

	/**
	 * Sets NOT before any conditions or subfilter.
	 * @param mixed ...$filter
	 *
	 * @return $this
	 * @see static::where()
	 */
	public function whereNot(...$filter): static
	{
		$subFilter = new static();
		call_user_func_array([$subFilter, 'where'], $filter);

		$this->conditions[] = $subFilter->negative();

		return $this;
	}

	/**
	 * The same logic as where(), but value will be taken as another column name.
	 * @param mixed ...$filter
	 *
	 * @return $this
	 * @throws InvalidFilterException
	 * @throws UnknownFilterOperatorException
	 * @see ConditionTree::where()
	 */
	public function whereColumn(...$filter): static
	{
		if (count($filter) === 3)
		{
			[$column, $operator, $value] = $filter;
		}
		elseif (count($filter) === 2)
		{
			[$column, $value] = $filter;
			$operator = Operator::Equal;
		}
		else
		{
			throw new InvalidFilterException($filter);
		}

		// convert value to column format
		$value = new Expressions\ColumnExpression($value);

		// put through general method
		$this->where($column, $operator, $value);

		return $this;
	}

	/**
	 * Compares column with NULL.
	 *
	 * @param string $column
	 *
	 * @return $this
	 */
	public function whereNull(string $column): static
	{
		$this->conditions[] = new Condition($column, Operator::Equal, null);

		return $this;
	}

	/**
	 * Compares column with NOT NULL.
	 *
	 * @param string $column
	 *
	 * @return $this
	 */
	public function whereNotNull(string $column): static
	{
		$this->conditions[] = new Condition($column, Operator::NotEqual, null);

		return $this;
	}

	/**
	 * IN() condition.
	 *
	 * @param string $column
	 * @param array $values
	 *
	 * @return $this
	 */
	public function whereIn(string $column, array $values): static
	{
		if (!empty($values))
		{
			$this->conditions[] = new Condition($column, Operator::In, $values);
		}

		return $this;
	}

	/**
	 * Negative IN() condition.
	 * @param string $column
	 * @param array $values
	 *
	 * @return $this
	 * @see ConditionTree::whereIn()
	 */
	public function whereNotIn(string $column, array $values): static
	{
		$subFilter = new static();
		$this->conditions[] = $subFilter->whereIn($column, $values)->negative();

		return $this;
	}

	/**
	 * BETWEEN condition.
	 *
	 * @param $column
	 * @param $valueMin
	 * @param $valueMax
	 *
	 * @return $this
	 */
	public function whereBetween($column, $valueMin, $valueMax): static
	{
		$this->conditions[] = new Condition($column, Operator::Between, [$valueMin, $valueMax]);

		return $this;
	}

	/**
	 * Negative BETWEEN condition.
	 * @param $column
	 * @param $valueMin
	 * @param $valueMax
	 *
	 * @return $this
	 * @see ConditionTree::whereBetween()
	 */
	public function whereNotBetween($column, $valueMin, $valueMax): static
	{
		$subFilter = new static();
		$this->conditions[] = $subFilter->whereBetween($column, $valueMin, $valueMax)->negative();

		return $this;
	}

	/**
	 * Returns all conditions and subfilters.
	 *
	 * @return static[]|Condition[]
	 */
	public function getConditions(): array
	{
		return $this->conditions;
	}

	/**
	 * Adds prepared condition.
	 *
	 * @param Condition|static $condition
	 *
	 * @return $this
	 */
	public function addCondition(Condition|self $condition): static
	{
		$this->conditions[] = $condition;

		return $this;
	}

	/**
	 * @throws DtoFieldRequiredAttributeException
	 * @throws InvalidFilterException
	 * @throws UnknownDtoPropertyException
	 * @throws UnknownFilterOperatorException
	 * @throws \ReflectionException
	 */
	protected static function fillStructure(array $filterItem, Dto $dto, ?self $structure = null): self
	{
		$structure ??= new self();
		$structure->rawData = $filterItem;

		if (isset($filterItem['logic']))
		{
			try
			{
				$structure->logic(Logic::from($filterItem['logic']));
			}
			catch (\Throwable)
			{
				throw new InvalidFilterException(['logic' => $filterItem['logic']]);
			}
		}

		if (!isset($filterItem['type']) && !isset($filterItem['logic']) && !isset($filterItem['conditions']) && !isset($filterItem['negative']))
		{
			return self::handleSimpleCondition($filterItem, $dto, $structure);
		}

		if (isset($filterItem['negative']))
		{
			if (!is_bool($filterItem['negative']))
			{
				throw new InvalidFilterException(['negative' => $filterItem['negative']]);
			}
			$structure->negative($filterItem['negative']);
		}

		if (!isset($filterItem['conditions']))
		{
			throw new InvalidFilterException($filterItem);
		}

		foreach ($filterItem['conditions'] as $conditionItem)
		{
			if (!isset($conditionItem['type']) && !isset($conditionItem['logic']) && !isset($conditionItem['conditions']) && !isset($conditionItem['negative']))
			{
				$newItem = static::fillStructure($conditionItem, $dto);
				$structure->addCondition($newItem);

				continue;
			}

			if (!isset($conditionItem['type']))
			{
				throw new InvalidFilterException($conditionItem);
			}

			$newItem = match ($conditionItem['type'])
			{
				'filter' => static::fillStructure($conditionItem, $dto),
				'condition' => self::createStaticCondition($conditionItem, $dto),
				default => throw new InvalidFilterException($conditionItem),
			};

			$structure->addCondition($newItem);
		}

		return $structure;
	}

	/**
	 * @throws UnknownDtoPropertyException
	 * @throws DtoFieldRequiredAttributeException
	 * @throws UnknownFilterOperatorException
	 * @throws InvalidFilterException
	 * @throws \ReflectionException
	 */
	private static function handleSimpleCondition(array $filterItem, Dto $dto, self $structure): static
	{
		if (empty($filterItem))
		{
			return $structure;
		}

		if (is_array($filterItem[0]) && !isset($filterItem[0]['expression']))
		{
			return self::handleArrayCondition($filterItem, $dto, $structure);
		}

		$condition = match (count($filterItem))
		{
			2 => self::createConditionWithOperatorAndValue($dto, $filterItem[0], is_array($filterItem[1]) ? Operator::In : Operator::Equal, $filterItem[1]),
			3 => self::createConditionWithOperatorAndValue($dto, $filterItem[0], $filterItem[1], $filterItem[2]),
			default => throw new InvalidFilterException('Unknown filter condition'),
		};

		FilterValidator::validateOperands($condition, $dto);
		$structure->addCondition($condition);

		return $structure;
	}

	/**
	 * @throws DtoFieldRequiredAttributeException
	 * @throws InvalidFilterException
	 * @throws UnknownDtoPropertyException
	 * @throws UnknownFilterOperatorException
	 * @throws \ReflectionException
	 */
	private static function handleArrayCondition(array $filterItem, Dto $dto, self $structure): static
	{
		foreach ($filterItem as $item)
		{
			$newItem = static::fillStructure($item, $dto);
			$structure->addCondition($newItem);
		}

		return $structure;
	}

	/**
	 * @throws InvalidFilterException
	 * @throws UnknownFilterOperatorException
	 */
	private static function createConditionWithOperatorAndValue(Dto $dto, mixed $fieldName, Operator|string|null $operator, mixed $value): Condition
	{
		$operator = $operator instanceof Operator
			? $operator
			: FilterValidator::validateOperator($operator, allowLike: true)
		;

		$field = is_scalar($fieldName) ? $dto->getFields()->getMeta($fieldName) : null;

		if (is_array($value))
		{
			foreach ($value as &$valueItem)
			{
				$valueItem = $field !== null
					? FieldsConverter::convertValueByFieldMeta($field, $valueItem)
					: FieldsConverter::convertValueByType(null, $valueItem);
			}
			unset($valueItem);
		}
		else
		{
			$value = $field !== null
				? FieldsConverter::convertValueByFieldMeta($field, $value)
				: FieldsConverter::convertValueByType(null, $value);
		}

		return new Condition($fieldName, $operator, $value);
	}

	/**
	 * @throws DtoFieldRequiredAttributeException
	 * @throws UnknownDtoPropertyException
	 * @throws UnknownFilterOperatorException
	 * @throws \ReflectionException
	 * @throws InvalidFilterException
	 */
	private static function createStaticCondition(array $conditionItem, Dto $dto): Condition
	{
		$newItem = self::createConditionWithOperatorAndValue(
			$dto,
			$conditionItem['leftOperand'] ?? null,
			$conditionItem['operator'] ?? null,
			$conditionItem['rightOperand'] ?? null,
		);
		FilterValidator::validateOperands($newItem, $dto);

		return $newItem;
	}

	public function getList(): array
	{
		return $this->rawData;
	}

	public function getFields(): array
	{
		$fields = [];
		foreach ($this->conditions as $condition)
		{
			if ($condition instanceof self)
			{
				$fields = array_merge($fields, $condition->getFields());
			}
			elseif (method_exists($condition, 'getLeftOperand'))
			{
				$fields[] = $condition->getLeftOperand();
			}
		}

		return array_unique($fields);
	}

	/**
	 * @throws InvalidFilterException
	 */
	public function getSimpleFilterConditions(): array
	{
		$fields = [];

		foreach ($this->conditions as $condition)
		{
			if (
				$condition instanceof FilterStructure &&
				count($condition->getConditions()) === 1 &&
				$condition->getConditions()[0] instanceof Condition &&
				$condition->getConditions()[0]->getOperator() === Operator::Equal
			)
			{
				$condition = $condition->getConditions()[0];
			}

			if (!($condition instanceof Condition) || ($condition->getOperator() !== Operator::Equal))
			{
				continue;
			}

			$field = $condition->getLeftOperand();
			// an expression or an ORM field on the left cannot be a key, skipping it would widen the caller's result
			if (!is_scalar($field) && $field !== null)
			{
				throw new InvalidFilterException('The left operand of an equality condition must be a field name.');
			}

			$fields[$field] = $condition->getRightOperand();
		}

		return $fields;
	}

	/**
	 * Conditions that restrict the whole result: no group on the way from the root is negative
	 * or joins several items by OR. The field compares with a value, not with an expression.
	 *
	 * @return list<Condition>
	 */
	public function getConjunctiveConditions(Operator ...$operators): array
	{
		if ($operators === [] || !$this->isConjunctive())
		{
			return [];
		}

		$result = [];

		foreach ($this->conditions as $condition)
		{
			if ($condition instanceof self)
			{
				array_push($result, ...$condition->getConjunctiveConditions(...$operators));
			}
			elseif ($condition instanceof Condition && self::comparesFieldWithValue($condition, $operators))
			{
				$result[] = $condition;
			}
		}

		return $result;
	}

	private function isConjunctive(): bool
	{
		return !$this->isNegative && ($this->logic === Logic::And || count($this->conditions) <= 1);
	}

	/**
	 * @param Operator[] $operators
	 */
	private static function comparesFieldWithValue(Condition $condition, array $operators): bool
	{
		$operator = $condition->getOperator();
		$value = $condition->getRightOperand();

		return
			is_string($condition->getLeftOperand())
			&& in_array($operator, $operators, true)
			&& !$value instanceof Expressions\Expression
			&& ($operator !== Operator::In || is_array($value))
		;
	}
}
