<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Item\ProductRow;

use Bitrix\Crm\V2\Public\Provider\ProductRow\Param\ProductRowListFilter;
use Bitrix\Crm\V2\Public\Provider\ProductRow\Param\ProductRowListSort;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Structure\Filtering\Condition;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Filtering\Logic;
use Bitrix\Rest\V3\Structure\Filtering\Operator;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;

final class ProductRowListQueryMapper
{
	public function mapFilter(?FilterStructure $filter): ProductRowListFilter
	{
		try
		{
			$conditions = [];
			$ranges = [];
			if ($filter !== null)
			{
				$this->readConditions($filter, $conditions, $ranges);
			}

			return new ProductRowListFilter(
				ownerId: $conditions['ownerId'] ?? null,
				ownerTypeId: $conditions['ownerTypeId'] ?? null,
				ids: $conditions['id'] ?? null,
				productIds: $conditions['productId'] ?? null,
				ranges: $ranges,
			);
		}
		catch (ArgumentException $exception)
		{
			throw new RequestValidationException([new Error($exception->getMessage(), 'filter')]);
		}
	}

	public function mapSort(?OrderStructure $order): ProductRowListSort
	{
		return new ProductRowListSort($order?->getList() ?? []);
	}

	public function mapPager(?PaginationStructure $pagination): Pager
	{
		if ($pagination === null)
		{
			return new Pager();
		}

		return new Pager($pagination->getLimit(), $pagination->getOffset());
	}

	private function readConditions(FilterStructure $filter, array &$conditions, array &$ranges): void
	{
		if ($filter->logic() !== Logic::And || $filter->isNegative())
		{
			throw new ArgumentException('Only AND filters are supported.', 'filter');
		}
		foreach ($filter->getConditions() as $condition)
		{
			if ($condition instanceof FilterStructure)
			{
				$this->readConditions($condition, $conditions, $ranges);
			}
			else
			{
				$this->readCondition($condition, $conditions, $ranges);
			}
		}
	}

	private function readCondition(Condition $condition, array &$conditions, array &$ranges): void
	{
		$field = $condition->getLeftOperand();
		if (!is_string($field) || !in_array($field, ['id', 'ownerId', 'ownerTypeId', 'productId'], true))
		{
			throw new ArgumentException('Unsupported filter field.', 'filter');
		}
		$operator = $condition->getOperator();
		$value = $condition->getRightOperand();
		if (
			$field !== 'ownerTypeId'
			&& in_array($operator, [
				Operator::Greater, Operator::GreaterOrEqual, Operator::Less, Operator::LessOrEqual, Operator::Between,
			], true)
		)
		{
			$ranges[$field][] = [$operator->value, $value];

			return;
		}
		if (array_key_exists($field, $conditions))
		{
			throw new ArgumentException('Repeated filter field.', 'filter');
		}
		if ($operator === Operator::Equal && is_int($value))
		{
			$conditions[$field] = in_array($field, ['id', 'productId'], true) ? [$value] : $value;

			return;
		}
		if (
			$operator === Operator::In
			&& in_array($field, ['id', 'productId'], true)
			&& is_array($value)
			&& array_is_list($value)
		)
		{
			foreach ($value as $item)
			{
				if (!is_int($item))
				{
					throw new ArgumentException('Expected integer filter values.', 'filter');
				}
			}
			$conditions[$field] = $value;

			return;
		}

		throw new ArgumentException('Unsupported filter condition.', 'filter');
	}
}
