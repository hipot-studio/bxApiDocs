<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\List;

use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoField;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Exception\UnknownDtoPropertyException;
use Bitrix\Rest\V3\Exception\UnknownFilterOperatorException;
use Bitrix\Rest\V3\Exception\Validation\DtoFieldRequiredAttributeException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\FieldsConverter;
use Bitrix\Rest\V3\Structure\FieldsValidator;
use Bitrix\Rest\V3\Structure\ReferencesDtoFields;
use Bitrix\Rest\V3\Structure\Structure;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\FieldNotSupportedException;
use Bitrix\Tasks\V2\Public\Provider\Params\FilterOperator;

final class FilterStructure extends Structure implements ReferencesDtoFields
{
	/**
	 * @var array<int, array{0: string, 1: FilterOperator, 2: mixed}>
	 */
	private array $conditions = [];

	public static function create(mixed $value, string $dtoClass, Request $request): self
	{
		if (!is_array($value))
		{
			throw new InvalidFilterException($value);
		}

		$dto = self::getDto($dtoClass);
		if (!$dto instanceof Dto)
		{
			throw new InvalidFilterException($value);
		}

		$structure = new self();
		foreach (self::normalizeConditions($value) as $condition)
		{
			$structure->conditions[] = self::createCondition($condition, $dto);
		}

		return $structure;
	}

	public static function getReferencedFields(mixed $value): array
	{
		if (!is_array($value))
		{
			throw new InvalidFilterException($value);
		}

		$fields = [];
		foreach (self::normalizeConditions($value) as $condition)
		{
			$fieldName = $condition[0];
			if (!is_string($fieldName))
			{
				throw new InvalidFilterException($condition);
			}

			$fields[$fieldName] = $fieldName;
		}

		return array_values($fields);
	}

	/**
	 * @return array<int, array{0: string, 1: FilterOperator, 2: mixed}>
	 */
	public function getConditions(): array
	{
		return $this->conditions;
	}

	/**
	 * @return array<int, array{0: mixed, 1: mixed}|array{0: mixed, 1: mixed, 2: mixed}>
	 */
	private static function normalizeConditions(array $filter): array
	{
		if ($filter === [])
		{
			return [];
		}

		if (!array_is_list($filter))
		{
			return self::normalizeConditionGroup($filter);
		}

		if (in_array(count($filter), [2, 3], true) && !is_array($filter[0]))
		{
			return [$filter];
		}

		$conditions = [];
		foreach ($filter as $condition)
		{
			if (is_array($condition) && !array_is_list($condition))
			{
				$conditions[] = self::normalizeConditionObject($condition);

				continue;
			}

			if (
				!is_array($condition)
				|| !in_array(count($condition), [2, 3], true)
			)
			{
				throw new FieldNotSupportedException(self::resolveFieldName($condition));
			}

			if (is_array($condition[0]))
			{
				throw new FieldNotSupportedException(self::resolveFieldName($condition));
			}

			$conditions[] = $condition;
		}

		return $conditions;
	}

	/**
	 * @return array{0: mixed, 1: mixed, 2: mixed}
	 */
	private static function normalizeConditionObject(array $condition): array
	{
		if (($condition['type'] ?? null) !== 'condition')
		{
			throw new FieldNotSupportedException(self::resolveFieldName($condition));
		}

		$requiredKeys = ['type', 'leftOperand', 'operator', 'rightOperand'];
		if (
			array_diff($requiredKeys, array_keys($condition)) !== []
			|| array_diff(array_keys($condition), $requiredKeys) !== []
		)
		{
			throw new InvalidFilterException($condition);
		}

		return [$condition['leftOperand'], $condition['operator'], $condition['rightOperand']];
	}

	/**
	 * @return array<int, array{0: mixed, 1: mixed}|array{0: mixed, 1: mixed, 2: mixed}>
	 */
	private static function normalizeConditionGroup(array $filter): array
	{
		$allowedKeys = ['type', 'logic', 'negative', 'conditions'];
		foreach (array_keys($filter) as $key)
		{
			if (!is_string($key) || !in_array($key, $allowedKeys, true))
			{
				throw new InvalidFilterException($filter);
			}
		}

		if (array_key_exists('type', $filter) && $filter['type'] !== 'filter')
		{
			throw new InvalidFilterException(['type' => $filter['type']]);
		}

		if (array_key_exists('logic', $filter) && $filter['logic'] !== 'and')
		{
			throw new FieldNotSupportedException(self::resolveFieldName($filter));
		}

		if (array_key_exists('negative', $filter))
		{
			if (!is_bool($filter['negative']))
			{
				throw new InvalidFilterException(['negative' => $filter['negative']]);
			}

			if ($filter['negative'])
			{
				throw new FieldNotSupportedException(self::resolveFieldName($filter));
			}
		}

		if (!isset($filter['conditions']) || !is_array($filter['conditions']))
		{
			throw new InvalidFilterException($filter);
		}

		return self::normalizeConditions($filter['conditions']);
	}

	/**
	 * @param array{0: mixed, 1: mixed}|array{0: mixed, 1: mixed, 2: mixed} $condition
	 * @return array{0: string, 1: FilterOperator, 2: mixed}
	 */
	private static function createCondition(array $condition, Dto $dto): array
	{
		if (count($condition) === 2)
		{
			[$fieldName, $value] = $condition;
			$operator = is_array($value) ? 'in' : '=';
		}
		else
		{
			[$fieldName, $operator, $value] = $condition;
		}

		if (!is_string($fieldName))
		{
			throw new InvalidFilterException($condition);
		}

		$field = $dto->getFields()[$fieldName] ?? null;
		if (!$field instanceof DtoField)
		{
			throw new UnknownDtoPropertyException($dto->getShortName(), $fieldName);
		}
		if (!$field->isFilterable())
		{
			throw new DtoFieldRequiredAttributeException($dto->getShortName(), $fieldName, Filterable::class);
		}

		$operator = self::mapOperator($operator, $fieldName);
		$value = self::normalizeValue($field, $operator, $value);

		return [$fieldName, $operator, $value];
	}

	private static function mapOperator(mixed $operator, string $fieldName): FilterOperator
	{
		if (!is_string($operator))
		{
			throw new InvalidFilterException($operator);
		}

		return match ($operator)
		{
			'=' => FilterOperator::Equal,
			'!=' => FilterOperator::NotEqual,
			'>' => FilterOperator::Greater,
			'>=' => FilterOperator::GreaterOrEqual,
			'<' => FilterOperator::Less,
			'<=' => FilterOperator::LessOrEqual,
			'in' => FilterOperator::In,
			'like' => FilterOperator::Like,
			'between' => throw new FieldNotSupportedException($fieldName),
			default => throw new UnknownFilterOperatorException($operator),
		};
	}

	private static function normalizeValue(DtoField $field, FilterOperator $operator, mixed $value): mixed
	{
		if ($operator === FilterOperator::In && !is_array($value))
		{
			throw new InvalidFilterException('Operator "in" requires an array value.');
		}

		if ($operator !== FilterOperator::In && is_array($value))
		{
			throw new InvalidFilterException(sprintf(
				'Operator "%s" cannot be used with array values.',
				$operator->value,
			));
		}

		$values = is_array($value) ? $value : [$value];
		foreach ($values as $key => $item)
		{
			$normalized = $field->getPropertyName() === 'tags'
				? $item
				: FieldsConverter::convertValueByDtoField($field, $item);

			$isValid = $field->getPropertyName() === 'tags'
				? is_string($normalized)
				: FieldsValidator::validateDtoFieldValue($field, $normalized);

			if (!$isValid)
			{
				throw new InvalidRequestFieldTypeException(
					$field->getPropertyName(),
					$field->getPropertyName() === 'tags' ? 'string' : $field->getPropertyType(),
				);
			}

			$values[$key] = $normalized;
		}

		return is_array($value) ? $values : $values[0];
	}

	private static function resolveFieldName(mixed $filter): string
	{
		if (!is_array($filter))
		{
			return 'filter';
		}

		if (isset($filter['conditions']))
		{
			return self::resolveFieldName($filter['conditions']);
		}

		if (array_is_list($filter) && isset($filter[0]) && is_string($filter[0]))
		{
			return $filter[0];
		}

		foreach ($filter as $value)
		{
			if (is_array($value))
			{
				$field = self::resolveFieldName($value);
				if ($field !== 'filter')
				{
					return $field;
				}
			}
		}

		return 'filter';
	}
}
