<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\Order;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Structure\Filtering\Condition;
use Bitrix\Rest\V3\Structure\Filtering\Expressions\Expression;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Filtering\Logic;
use Bitrix\Rest\V3\Structure\Filtering\Operator;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Timeman\V2\Infrastructure\Rest\Request\FullReport\ListRequest;
use Bitrix\Timeman\V2\Public\Provider\Params\FullReport\FieldsEnum;
use Bitrix\Timeman\V2\Public\Provider\Params\FullReport\Filter;
use Bitrix\Timeman\V2\Public\Provider\Params\FullReport\PeriodBound;
use Bitrix\Timeman\V2\Public\Provider\Params\FullReport\Sort;
use Bitrix\Timeman\V2\Public\Provider\Params\ListParams;
use Bitrix\Timeman\V2\Public\Provider\Params\SortDirection;

/**
 * The filter is a conjunction of plain conditions: one equality names the employee the access is checked for, and
 * the period fields compare the bounds of the report period as written. What the conjunction cannot carry as is,
 * another logic, a negation, a nested group or an expression, is refused rather than flattened.
 */
final class FullReportListRequestMapper
{
	private const USER_FIELD = 'userId';

	private const PERIOD_FIELDS = [
		'dateFrom' => FieldsEnum::DateFrom,
		'dateTo' => FieldsEnum::DateTo,
	];

	private const PERIOD_OPERATORS = [
		Operator::Equal,
		Operator::Greater,
		Operator::GreaterOrEqual,
		Operator::Less,
		Operator::LessOrEqual,
		Operator::Between,
	];

	private const SORT_FIELDS = [
		'id' => FieldsEnum::Id,
		'dateFrom' => FieldsEnum::DateFrom,
		'dateTo' => FieldsEnum::DateTo,
	];

	private const GROUP_KEYS = ['type', 'logic', 'conditions', 'negative'];

	/**
	 * @throws ArgumentException
	 * @throws InvalidFilterException
	 * @throws RequiredFieldInRequestException
	 */
	public static function mapToListParams(ListRequest $request): ListParams
	{
		$userId = null;
		$periodBounds = [];

		foreach (self::getConditions($request->filter) as $condition)
		{
			if ($condition->getLeftOperand() !== self::USER_FIELD)
			{
				$periodBounds[] = self::mapPeriodBound($condition);

				continue;
			}

			$conditionUserId = self::mapUserId($condition);
			if ($userId !== null && $userId !== $conditionUserId)
			{
				throw new InvalidFilterException('Multiple different values for filter.userId are not allowed.');
			}

			$userId = $conditionUserId;
		}

		if ($userId === null || $userId <= 0)
		{
			throw new RequiredFieldInRequestException('filter.userId');
		}

		$pager = $request->pagination !== null
			? new Pager($request->pagination->getLimit(), $request->pagination->getOffset())
			: new Pager();

		return new ListParams(
			pager: $pager,
			filter: new Filter(
				userId: $userId,
				periodBounds: $periodBounds,
			),
			sort: self::mapOrder($request->order),
		);
	}

	/**
	 * @return list<Condition>
	 * @throws InvalidFilterException
	 */
	private static function getConditions(?FilterStructure $filter): array
	{
		if ($filter === null)
		{
			return [];
		}

		if ($filter->logic() !== Logic::And || $filter->isNegative())
		{
			throw new InvalidFilterException($filter->getList());
		}

		$conditions = [];
		foreach ($filter->getConditions() as $item)
		{
			$condition = $item instanceof FilterStructure ? self::unwrapCondition($item) : $item;
			if (!is_string($condition->getLeftOperand()) || $condition->getRightOperand() instanceof Expression)
			{
				throw new InvalidFilterException('Expressions are not supported in the filter.');
			}

			$conditions[] = $condition;
		}

		return $conditions;
	}

	/**
	 * Every item of a filter list comes as a structure of one condition. A structure of its own logic, negation
	 * or of several items is a nested group.
	 *
	 * @throws InvalidFilterException
	 */
	private static function unwrapCondition(FilterStructure $filter): Condition
	{
		$items = $filter->getConditions();
		$isGroup = (
			$filter->logic() !== Logic::And
			|| $filter->isNegative()
			|| count($items) !== 1
			|| array_intersect_key($filter->getList(), array_flip(self::GROUP_KEYS)) !== []
		);
		if ($isGroup)
		{
			throw new InvalidFilterException($filter->getList());
		}

		$item = $items[0];

		return $item instanceof FilterStructure ? self::unwrapCondition($item) : $item;
	}

	/**
	 * @throws InvalidFilterException
	 */
	private static function mapUserId(Condition $condition): int
	{
		$value = $condition->getRightOperand();
		if (is_string($value) && preg_match('/^\d+$/', $value) === 1)
		{
			$value = (int)$value;
		}

		if ($condition->getOperator() !== Operator::Equal || !is_int($value))
		{
			throw new InvalidFilterException('filter.userId accepts a single value with the "=" operator.');
		}

		return $value;
	}

	/**
	 * @throws ArgumentException
	 * @throws InvalidFilterException
	 */
	private static function mapPeriodBound(Condition $condition): PeriodBound
	{
		$fieldName = (string)$condition->getLeftOperand();
		$field = self::PERIOD_FIELDS[$fieldName] ?? null;
		if ($field === null)
		{
			throw new InvalidFilterException("Field \"{$fieldName}\" is not supported in the filter.");
		}

		$operator = $condition->getOperator();
		if (!in_array($operator, self::PERIOD_OPERATORS, true))
		{
			throw new InvalidFilterException(
				"Operator \"{$operator->value}\" is not supported for filter.{$fieldName}.",
			);
		}

		$value = $condition->getRightOperand();
		if ($operator !== Operator::Between)
		{
			if (!$value instanceof DateTime)
			{
				throw new InvalidFilterException("filter.{$fieldName} requires a date and time value.");
			}

			return new PeriodBound($field, $operator->value, $value->getTimestamp());
		}

		$values = is_array($value) ? array_values($value) : [];
		if (count($values) !== 2 || !$values[0] instanceof DateTime || !$values[1] instanceof DateTime)
		{
			throw new InvalidFilterException("filter.{$fieldName} between requires two date and time values.");
		}

		return new PeriodBound(
			$field,
			PeriodBound::OPERATOR_BETWEEN,
			$values[0]->getTimestamp(),
			$values[1]->getTimestamp(),
		);
	}

	private static function mapOrder(?OrderStructure $order): Sort
	{
		$result = [];
		foreach ($order?->getItems() ?? [] as $item)
		{
			$field = self::SORT_FIELDS[$item->getProperty()] ?? null;
			if ($field === null)
			{
				continue;
			}

			$result[$field->value] = $item->getOrder() === Order::Desc
				? SortDirection::Desc->value
				: SortDirection::Asc->value;
		}

		return new Sort($result);
	}
}
