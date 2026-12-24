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
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Filtering\Logic;
use Bitrix\Rest\V3\Structure\Filtering\Operator;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;
use Bitrix\Timeman\V2\Infrastructure\Rest\Request\Record\ListRequest;
use Bitrix\Timeman\V2\Public\Provider\Params\ListParams;
use Bitrix\Timeman\V2\Public\Provider\Params\Record\FieldsEnum;
use Bitrix\Timeman\V2\Public\Provider\Params\Record\Filter;
use Bitrix\Timeman\V2\Public\Provider\Params\Record\FilterGroup;
use Bitrix\Timeman\V2\Public\Provider\Params\Record\Select;
use Bitrix\Timeman\V2\Public\Provider\Params\Record\Sort;

final class RecordListRequestMapper
{
	/**
	 * @throws InvalidFilterException
	 * @throws RequiredFieldInRequestException
	 */
	public static function extractUserId(ListRequest $request): int
	{
		return self::resolveUserId($request->filter);
	}

	/**
	 * @throws ArgumentException
	 * @throws InvalidFilterException
	 * @throws RequiredFieldInRequestException
	 */
	public static function mapToListParams(ListRequest $request): ListParams
	{
		$userId = self::extractUserId($request);

		$pager = $request->pagination !== null
			? new Pager($request->pagination->getLimit(), $request->pagination->getOffset())
			: new Pager();

		return new ListParams(
			pager: $pager,
			filter: new Filter(
				userId: $userId,
				filterGroup: self::mapFilterGroup($request->filter),
			),
			sort: self::mapOrder($request->order),
			select: self::mapSelect($request->select),
		);
	}

	private static function mapSelect(?SelectStructure $select): Select
	{
		$map = [
			'id' => FieldsEnum::Id,
			'userId' => FieldsEnum::UserId,
			'startTime' => FieldsEnum::RecordedStartTimestamp,
			'endTime' => FieldsEnum::RecordedStopTimestamp,
			'duration' => FieldsEnum::RecordedDuration,
			'isApproved' => FieldsEnum::Approved,
		];

		$result = [];
		foreach ($select?->getList() ?? [] as $field)
		{
			$mappedField = $map[$field] ?? null;
			if ($mappedField === null)
			{
				continue;
			}

			$result[] = $mappedField->value;
		}

		return new Select(array_values(array_unique($result)));
	}

	private static function mapOrder(?OrderStructure $order): Sort
	{
		$map = [
			'id' => FieldsEnum::Id,
			'userId' => FieldsEnum::UserId,
			'startTime' => FieldsEnum::RecordedStartTimestamp,
			'endTime' => FieldsEnum::RecordedStopTimestamp,
			'duration' => FieldsEnum::RecordedDuration,
		];

		$result = [];
		foreach ($order?->getItems() ?? [] as $item)
		{
			$mappedField = $map[$item->getProperty()] ?? null;
			if ($mappedField === null)
			{
				continue;
			}

			$result[$mappedField->value] = strtolower($item->getOrder()->value) === Order::Desc->value
				? Order::Desc->value
				: Order::Asc->value;
		}

		return new Sort($result);
	}

	/**
	 * @throws InvalidFilterException
	 * @throws RequiredFieldInRequestException
	 */
	private static function resolveUserId(?FilterStructure $filter): int
	{
		$userId = null;

		foreach (self::getFlatConditions($filter) as $condition)
		{
			if ($condition->getLeftOperand() !== 'userId' || $condition->getOperator() !== Operator::Equal)
			{
				continue;
			}

			$currentUserId = (int)$condition->getRightOperand();
			if ($userId !== null && $userId !== $currentUserId)
			{
				throw new InvalidFilterException('Multiple different values for filter.userId are not allowed.');
			}

			$userId = $currentUserId;
		}

		if (!$userId)
		{
			throw new RequiredFieldInRequestException('filter.userId');
		}

		return $userId;
	}

	private static function mapFilterGroup(?FilterStructure $filter): ?FilterGroup
	{
		if ($filter === null)
		{
			return null;
		}

		$conditions = [];
		foreach ($filter->getConditions() as $condition)
		{
			if ($condition instanceof FilterStructure)
			{
				$group = self::mapFilterGroup($condition);
				if ($group !== null)
				{
					$conditions[] = $group;
				}

				continue;
			}

			$field = $condition->getLeftOperand();
			$operator = $condition->getOperator();
			$value = $condition->getRightOperand();
			if ($field === 'userId' && $operator === Operator::Equal)
			{
				$conditions[] = [FieldsEnum::UserId, (int)$value, (int)$value];
			}
			elseif ($field === 'startTime')
			{
				if ($operator === Operator::NotEqual && $value instanceof DateTime)
				{
					$timestamp = $value->getTimestamp();
					$conditions[] = new FilterGroup(
						[[FieldsEnum::RecordedStartTimestamp, $timestamp, $timestamp]],
						matchAny: false,
						negative: true,
					);

					continue;
				}

				[$from, $to] = self::mapStartTimeBounds($operator, $value);
				if ($from !== null || $to !== null)
				{
					$conditions[] = [FieldsEnum::RecordedStartTimestamp, $from, $to];
				}
			}
		}

		return $conditions === [] ? null : new FilterGroup(
			$conditions,
			$filter->logic() === Logic::Or,
			$filter->isNegative(),
		);
	}

	/**
	 * @return array{?int, ?int}
	 */
	private static function mapStartTimeBounds(Operator $operator, mixed $value): array
	{
		if ($operator === Operator::Between && is_array($value))
		{
			return [
				self::convertDateTimeToTimestamp($value[0] ?? null),
				self::convertDateTimeToTimestamp($value[1] ?? null),
			];
		}

		$timestamp = self::convertDateTimeToTimestamp($value);
		if ($timestamp === null)
		{
			return [null, null];
		}

		return match ($operator)
		{
			Operator::Equal => [$timestamp, $timestamp],
			Operator::Greater => [$timestamp + 1, null],
			Operator::GreaterOrEqual => [$timestamp, null],
			Operator::Less => [null, $timestamp - 1],
			Operator::LessOrEqual => [null, $timestamp],
			default => [null, null],
		};
	}

	/**
	 * @return Condition[]
	 */
	private static function getFlatConditions(?FilterStructure $filter): array
	{
		if ($filter === null)
		{
			return [];
		}

		$result = [];
		foreach ($filter->getConditions() as $condition)
		{
			if ($condition instanceof Condition)
			{
				$result[] = $condition;

				continue;
			}

			if ($condition instanceof FilterStructure)
			{
				$result = array_merge($result, self::getFlatConditions($condition));
			}
		}

		return $result;
	}

	private static function convertDateTimeToTimestamp(mixed $value): ?int
	{
		return $value instanceof DateTime ? $value->getTimestamp() : null;
	}
}
