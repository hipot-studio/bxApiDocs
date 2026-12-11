<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Dictionary;

use Bitrix\Crm\V2\Public\Entity\Dictionary\ActivityProviderEntry;
use Bitrix\Main\DB\Order;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Exception\InvalidOrderException;
use Bitrix\Rest\V3\Exception\InvalidPaginationException;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Structure\Filtering\Condition;
use Bitrix\Rest\V3\Structure\Filtering\Expressions\Expression;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Filtering\Logic;
use Bitrix\Rest\V3\Structure\Filtering\Operator;

/**
 * Applies the filter, the order and the pagination of a list request to the dictionary of activity providers
 * kept in memory, the way CommunicationTypeListRequestMapper does it for the value types of a channel: the two
 * answer the same requests alike.
 *
 * Without an order the entries keep the order of the registry. The cap of the limit and a page below the first
 * are decided by PaginationStructure while the request is built, not here.
 */
final class ActivityProviderListRequestMapper
{
	private const FILTER_FIELDS = ['id', 'isAvailable', 'isActive'];

	private const SORT_FIELDS = ['id'];

	private const FILTER_OPERATORS = [Operator::Equal, Operator::NotEqual, Operator::In];

	/**
	 * @param list<ActivityProviderEntry> $items
	 * @return list<ActivityProviderEntry>
	 */
	public function map(array $items, ListRequest $request): array
	{
		$items = $this->filter($items, $request->filter);
		$items = $this->sort($items, $request);

		return $this->paginate($items, $request);
	}

	/**
	 * @param list<ActivityProviderEntry> $items
	 * @return list<ActivityProviderEntry>
	 */
	private function filter(array $items, ?FilterStructure $filter): array
	{
		$effectiveGroups = [];
		if ($filter === null || !$this->collectEffectiveGroups($filter, $effectiveGroups))
		{
			return $items;
		}

		return array_values(array_filter(
			$items,
			fn(ActivityProviderEntry $item): bool => $this->matchesFilter($item, $filter, $effectiveGroups),
		));
	}

	/**
	 * Marks every group carrying a leaf condition, or a negation, in a single pass over the filter. A group
	 * carrying neither means "no filter", as it does for emailType; a negated one is refused in matchesFilter().
	 *
	 * @param array<int, true> $effectiveGroups Keyed by the object id of the group.
	 */
	private function collectEffectiveGroups(FilterStructure $filter, array &$effectiveGroups): bool
	{
		$isEffective = $filter->isNegative();
		foreach ($filter->getConditions() as $condition)
		{
			if ($condition instanceof Condition)
			{
				$isEffective = true;

				continue;
			}
			if ($condition instanceof FilterStructure)
			{
				$hasEffectiveNested = $this->collectEffectiveGroups($condition, $effectiveGroups);
				$isEffective = $isEffective || $hasEffectiveNested;
			}
		}

		if ($isEffective)
		{
			$effectiveGroups[spl_object_id($filter)] = true;
		}

		return $isEffective;
	}

	/**
	 * @param array<int, true> $effectiveGroups
	 */
	private function matchesFilter(ActivityProviderEntry $item, FilterStructure $filter, array $effectiveGroups): bool
	{
		if ($filter->isNegative())
		{
			throw new InvalidFilterException($filter->getList());
		}

		$matches = [];
		foreach ($filter->getConditions() as $condition)
		{
			if ($condition instanceof FilterStructure)
			{
				if (isset($effectiveGroups[spl_object_id($condition)]))
				{
					$matches[] = $this->matchesFilter($item, $condition, $effectiveGroups);
				}

				continue;
			}

			$matches[] = $this->matchesCondition($item, $condition);
		}

		return $filter->logic() === Logic::And
			? !in_array(false, $matches, true)
			: in_array(true, $matches, true)
		;
	}

	private function matchesCondition(ActivityProviderEntry $item, Condition $condition): bool
	{
		$field = $condition->getLeftOperand();
		$value = $condition->getRightOperand();
		$operator = $condition->getOperator();
		if (
			!is_string($field)
			|| !in_array($field, self::FILTER_FIELDS, true)
			|| !in_array($operator, self::FILTER_OPERATORS, true)
			|| $this->containsExpression($value)
		)
		{
			throw new InvalidFilterException($condition->getOperands());
		}

		$fieldValue = ActivityProviderDtoMapper::getFieldValue($item, $field);

		return match ($operator)
		{
			Operator::Equal => $fieldValue === $value,
			Operator::NotEqual => $fieldValue !== $value,
			Operator::In => $this->matchesIn($fieldValue, $value, $condition),
			default => throw new InvalidFilterException($condition->getOperands()),
		};
	}

	private function matchesIn(string|bool $fieldValue, mixed $value, Condition $condition): bool
	{
		if (!is_array($value))
		{
			throw new InvalidFilterException($condition->getOperands());
		}

		return in_array($fieldValue, $value, true);
	}

	private function containsExpression(mixed $value): bool
	{
		if ($value instanceof Expression)
		{
			return true;
		}
		if (!is_array($value))
		{
			return false;
		}

		foreach ($value as $item)
		{
			if ($this->containsExpression($item))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<ActivityProviderEntry> $items
	 * @return list<ActivityProviderEntry>
	 */
	private function sort(array $items, ListRequest $request): array
	{
		$order = $this->getOrder($request);
		if ($order === [])
		{
			return $items;
		}

		usort($items, static function (ActivityProviderEntry $left, ActivityProviderEntry $right) use ($order): int {
			foreach ($order as $field => $direction)
			{
				$comparison = strcmp(
					ActivityProviderDtoMapper::getFieldValue($left, $field),
					ActivityProviderDtoMapper::getFieldValue($right, $field),
				);
				if ($comparison !== 0)
				{
					return $direction === Order::Asc ? $comparison : -$comparison;
				}
			}

			return 0;
		});

		return $items;
	}

	/**
	 * OrderStructure accepts every sortable property of the dto, so a property outside SORT_FIELDS is refused
	 * here instead of being compared as a string.
	 *
	 * @return array<string, Order>
	 */
	private function getOrder(ListRequest $request): array
	{
		$order = [];
		foreach ($request->order?->getItems() ?? [] as $orderItem)
		{
			$field = $orderItem->getProperty();
			if (!in_array($field, self::SORT_FIELDS, true))
			{
				throw new InvalidOrderException($field);
			}

			$order[$field] = $orderItem->getOrder();
		}

		return $order;
	}

	/**
	 * @param list<ActivityProviderEntry> $items
	 * @return list<ActivityProviderEntry>
	 */
	private function paginate(array $items, ListRequest $request): array
	{
		if ($request->pagination === null)
		{
			return $items;
		}

		$limit = $request->pagination->getLimit();
		$offset = $request->pagination->getOffset();
		if ($limit <= 0)
		{
			throw new InvalidPaginationException(['limit' => $limit]);
		}
		if ($offset < 0)
		{
			throw new InvalidPaginationException(['offset' => $offset]);
		}

		return array_slice($items, $offset, $limit);
	}
}
