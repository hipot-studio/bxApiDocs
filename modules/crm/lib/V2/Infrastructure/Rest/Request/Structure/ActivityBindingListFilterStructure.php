<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Structure;

use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Exception\UnknownFilterOperatorException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldsInRequestFilterPropertyException;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\Filtering\FilterValidator;
use Bitrix\Rest\V3\Structure\Filtering\Operator;
use Bitrix\Rest\V3\Structure\Structure;

/**
 * The filter of `crm.activity.binding.list`: `[["activityId", "=", 745]]` and nothing else.
 *
 * The bindings are answered for one activity at a time, so the filter names exactly that activity, by equality to
 * a positive integer. Any other condition beside it, or in its place, would be a condition the list does not read.
 *
 * The REST transport may wrap the filter of the body into a list of its own
 * (`CRestApiServer::applyBodyOverridesToQueryParams()`) and a tool of MCP may hand the single condition over as it
 * is, so up to two lists of one element around the condition are taken off.
 */
final class ActivityBindingListFilterStructure extends Structure
{
	/** The property of the request the filter is read into: the address of a refusal. */
	private const REQUEST_PROPERTY = 'filter';
	private const ACTIVITY_ID = 'activityId';
	private const MAX_WRAPPERS = 2;

	private int $activityId = 0;

	private function __construct()
	{
	}

	/**
	 * @throws InvalidFilterException
	 * @throws InvalidRequestFieldTypeException
	 * @throws RequiredFieldInRequestException
	 * @throws RequiredFieldsInRequestFilterPropertyException
	 * @throws UnknownFilterOperatorException
	 */
	public static function create(mixed $value, string $dtoClass, Request $request): self
	{
		if (!is_array($value))
		{
			throw new RequiredFieldInRequestException(self::REQUEST_PROPERTY);
		}

		$conditions = self::conditionsOf($value);
		if ($conditions === [])
		{
			throw new RequiredFieldsInRequestFilterPropertyException(self::REQUEST_PROPERTY, [self::ACTIVITY_ID]);
		}
		if (count($conditions) > 1)
		{
			throw new InvalidFilterException($value);
		}

		$condition = $conditions[0];
		if (!self::isCondition($condition))
		{
			throw new InvalidFilterException($condition);
		}
		if ($condition[0] !== self::ACTIVITY_ID)
		{
			throw new RequiredFieldsInRequestFilterPropertyException(self::REQUEST_PROPERTY, [self::ACTIVITY_ID]);
		}

		$structure = new self();
		$structure->activityId = self::readActivityId($condition);

		return $structure;
	}

	/** Always positive: {@see create()} refuses a filter without one. */
	public function getActivityId(): int
	{
		return $this->activityId;
	}

	/**
	 * The conditions of the client under the lists of one element put around them.
	 *
	 * @return list<mixed>
	 * @throws InvalidFilterException
	 */
	private static function conditionsOf(array $value): array
	{
		for ($wrappers = 0; $wrappers < self::MAX_WRAPPERS; $wrappers++)
		{
			if (self::isCondition($value) || count($value) !== 1 || !is_array($value[0] ?? null))
			{
				break;
			}
			$value = $value[0];
		}

		if (!array_is_list($value))
		{
			throw new InvalidFilterException($value);
		}

		return self::isCondition($value) ? [$value] : $value;
	}

	private static function isCondition(mixed $node): bool
	{
		return is_array($node) && array_is_list($node) && is_string($node[0] ?? null);
	}

	/**
	 * @throws InvalidFilterException
	 * @throws InvalidRequestFieldTypeException
	 * @throws UnknownFilterOperatorException
	 */
	private static function readActivityId(array $condition): int
	{
		[$operator, $activityId] = match (count($condition))
		{
			2 => [is_array($condition[1]) ? Operator::In : Operator::Equal, $condition[1]],
			3 => [
				FilterValidator::validateOperator(is_string($condition[1]) ? $condition[1] : null),
				$condition[2],
			],
			default => throw new InvalidFilterException($condition),
		};
		if ($operator !== Operator::Equal)
		{
			throw new InvalidFilterException($condition);
		}
		if (!is_int($activityId))
		{
			throw new InvalidRequestFieldTypeException(self::ACTIVITY_ID, 'int');
		}
		if ($activityId <= 0)
		{
			throw new InvalidFilterException($condition);
		}

		return $activityId;
	}
}
