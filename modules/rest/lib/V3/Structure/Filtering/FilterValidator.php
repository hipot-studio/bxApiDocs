<?php

namespace Bitrix\Rest\V3\Structure\Filtering;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DynamicEnum\DynamicEnumRegistry;
use Bitrix\Rest\V3\Dto\Meta\FieldMetaInterface;
use Bitrix\Rest\V3\Dto\TypeHelper;
use Bitrix\Rest\V3\Exception\InvalidFilterException;
use Bitrix\Rest\V3\Exception\UnknownDtoPropertyException;
use Bitrix\Rest\V3\Exception\UnknownFilterOperatorException;
use Bitrix\Rest\V3\Exception\Validation\DtoFieldRequiredAttributeException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Structure\FieldsValidator;
use Bitrix\Rest\V3\Structure\Filtering\Expressions\ColumnExpression;
use Bitrix\Rest\V3\Structure\Filtering\Expressions\Expression;

class FilterValidator
{
	private const ORDERING_OPERATORS = [
		Operator::Greater,
		Operator::GreaterOrEqual,
		Operator::Less,
		Operator::LessOrEqual,
	];

	/**
	 * Resolves "like" only with $allowLike. A module with its own filter parser passes it
	 * explicitly and then checks the like flag of the field itself.
	 *
	 * @throws InvalidFilterException
	 * @throws UnknownFilterOperatorException
	 */
	public static function validateOperator(?string $operator, bool $allowLike = false): Operator
	{
		if ($operator === null)
		{
			throw new InvalidFilterException('Filter operator can not be null.');
		}

		$validOperator = Operator::tryFrom($operator);
		if (!$validOperator || ($validOperator === Operator::Like && !$allowLike))
		{
			throw new UnknownFilterOperatorException($operator);
		}

		return $validOperator;
	}

	/**
	 * @throws DtoFieldRequiredAttributeException
	 * @throws UnknownDtoPropertyException
	 * @throws \ReflectionException
	 * @throws InvalidFilterException|InvalidRequestFieldTypeException
	 */
	public static function validateOperands(Condition $condition, Dto $dto): void
	{
		if ($condition->getLeftOperand() === null)
		{
			throw new InvalidFilterException('Left operand is required.');
		}

		$field = null;
		if (!$condition->getLeftOperand() instanceof Expression)
		{
			$field = $dto->getFields()->getMeta($condition->getLeftOperand());
			if ($field === null)
			{
				throw new UnknownDtoPropertyException($dto->getShortName(), $condition->getLeftOperand());
			}
			if (!$field->isFilterable())
			{
				throw new DtoFieldRequiredAttributeException($dto->getShortName(), $condition->getLeftOperand(), Filterable::class);
			}
		}

		foreach ($condition->getOperands() as $operand)
		{
			if ($operand instanceof Expression)
			{
				$operandField = $dto->getFields()->getMeta($operand->getProperty());
				if ($operandField === null)
				{
					throw new UnknownDtoPropertyException($dto->getShortName(), $operand->getProperty());
				}
				if (!$operandField->isFilterable())
				{
					throw new DtoFieldRequiredAttributeException($dto->getShortName(), $operand->getProperty(), Filterable::class);
				}
			}
		}

		self::assertLikeAllowed($condition, $field);
		self::assertOrderingAllowedForType($condition, $dto);
		self::assertNoEmptyStringBound($condition);

		if ($field !== null && !$condition->getRightOperand() instanceof Expression)
		{
			self::validateSimpleCondition($condition, $dto);

			$dynamicEnumProvider = $field->getDynamicEnumProvider();
			$dynamicEnumDefinition = $dynamicEnumProvider !== null
				? DynamicEnumRegistry::resolve($dynamicEnumProvider)
				: null;

			$rightOperands = is_array($condition->getRightOperand())
				? $condition->getRightOperand()
				: [$condition->getRightOperand()];

			foreach ($rightOperands as $rightOperand)
			{
				$isValid = $dynamicEnumDefinition !== null
					? FieldsValidator::validateDynamicEnumValue($dynamicEnumDefinition, $rightOperand)
					: FieldsValidator::validateFieldMetaValue($field, $rightOperand);
				if (!$isValid)
				{
					throw new InvalidRequestFieldTypeException($field->getPropertyName(), self::getTypeLabel($field));
				}
			}
		}
	}

	/**
	 * @throws InvalidFilterException
	 */
	private static function assertLikeAllowed(Condition $condition, ?FieldMetaInterface $field): void
	{
		if ($condition->getOperator() !== Operator::Like)
		{
			return;
		}

		$leftOperand = $condition->getLeftOperand();
		if ($leftOperand instanceof Expression)
		{
			throw new InvalidFilterException(sprintf(
				'Operator "like" cannot be used with an expression for dto field "%s".',
				$leftOperand->getProperty(),
			));
		}

		if (
			$field === null
			|| !$field->isLikeFilterable()
			|| $field->getPropertyType() !== 'string'
			|| $field->getDynamicEnumProvider() !== null
		)
		{
			throw new InvalidFilterException(sprintf(
				'Operator "like" is not enabled for dto field "%s".',
				$leftOperand,
			));
		}

		$pattern = $condition->getRightOperand();
		if (!is_string($pattern) || $pattern === '')
		{
			throw new InvalidFilterException(sprintf(
				'Operator "like" requires a non-empty string pattern for dto field "%s".',
				$leftOperand,
			));
		}

		$maxLength = $field->getLikeMaxLength();
		if (mb_strlen($pattern) > $maxLength)
		{
			throw new InvalidFilterException(sprintf(
				'Operator "like" pattern for dto field "%s" is longer than %d characters.',
				$leftOperand,
				$maxLength,
			));
		}

		// PostgreSQL fails on a pattern ending with the escape character, MySQL takes it literally
		$trailingBackslashes = strlen($pattern) - strlen(rtrim($pattern, '\\'));
		if ($trailingBackslashes % 2 === 1)
		{
			throw new InvalidFilterException(sprintf(
				'Operator "like" pattern for dto field "%s" must not end with an unpaired escape character.',
				$leftOperand,
			));
		}
	}

	/**
	 * @throws InvalidFilterException
	 * @throws \ReflectionException
	 */
	private static function assertOrderingAllowedForType(Condition $condition, Dto $dto): void
	{
		$leftOperand = $condition->getLeftOperand();
		if (
			!self::isOrderingOperator($condition->getOperator())
			|| ($leftOperand instanceof Expression && !$leftOperand instanceof ColumnExpression)
		)
		{
			return;
		}

		$fieldName = $leftOperand instanceof ColumnExpression ? $leftOperand->getProperty() : $leftOperand;
		$field = $dto->getFields()->getMeta($fieldName);
		if ($field !== null && self::isStringOrdered($field))
		{
			throw new InvalidFilterException(sprintf(
				'Operator "%s" cannot be used for dto field "%s" with type %s.',
				$condition->getOperator()->value,
				$fieldName,
				self::getTypeLabel($field),
			));
		}
	}

	/**
	 * @throws InvalidFilterException
	 */
	private static function assertNoEmptyStringBound(Condition $condition): void
	{
		$operator = $condition->getOperator();
		$rightOperand = $condition->getRightOperand();

		$bounds = match (true)
		{
			$operator === Operator::Between => is_array($rightOperand) ? $rightOperand : [$rightOperand],
			self::isOrderingOperator($operator) => [$rightOperand],
			default => [],
		};

		if (in_array('', $bounds, true))
		{
			$leftOperand = $condition->getLeftOperand();

			throw new InvalidFilterException(sprintf(
				'Operator "%s" cannot be used with an empty string for dto field "%s".',
				$operator->value,
				$leftOperand instanceof Expression ? $leftOperand->getProperty() : $leftOperand,
			));
		}
	}

	private static function isOrderingOperator(Operator $operator): bool
	{
		return in_array($operator, self::ORDERING_OPERATORS, true);
	}

	/**
	 * @throws \ReflectionException
	 */
	private static function isStringOrdered(FieldMetaInterface $field): bool
	{
		$type = $field->getPropertyType();
		if ($type === 'string')
		{
			return true;
		}

		if (!TypeHelper::isBackedEnum($type))
		{
			return false;
		}

		return (new \ReflectionEnum($type))->getBackingType()?->getName() === 'string';
	}

	/**
	 * @throws \ReflectionException
	 */
	private static function getTypeLabel(FieldMetaInterface $field): string
	{
		$type = $field->getDynamicEnumProvider() ?? $field->getPropertyType();

		return TypeHelper::classExists($type) ? (new \ReflectionClass($type))->getShortName() : $type;
	}

	/**
	 * @throws InvalidFilterException
	 */
	private static function validateSimpleCondition(Condition $condition, Dto $dto): void
	{
		switch ($condition->getOperator())
		{
			case Operator::In:
				self::validateInCondition($condition->getOperator(), $condition->getRightOperand());

				break;
			case Operator::Between:
				self::validateBetweenCondition($condition, $dto);

				break;
			case Operator::Equal:
			case Operator::NotEqual:
			case Operator::Greater:
			case Operator::Less:
			case Operator::GreaterOrEqual:
			case Operator::LessOrEqual:
				if (is_array($condition->getRightOperand()))
				{
					$operatorValue = $condition->getOperator()->value;
					throw new InvalidFilterException("Operator \"$operatorValue\" cannot be used with array values.");
				}

				break;
		}
	}

	/**
	 * @throws InvalidFilterException
	 */
	private static function validateInCondition(Operator $operator, mixed $value): void
	{
		self::validateArrayValue($operator, $value);
		foreach ($value as $valueItem)
		{
			if ($valueItem !== null && !is_scalar($valueItem) && !$valueItem instanceof \BackedEnum)
			{
				throw new InvalidFilterException("Operator \"$operator->value\" requires an array with scalar or null items.");
			}
		}
	}

	/**
	 * @throws InvalidFilterException
	 */
	private static function validateBetweenCondition(Condition $condition, Dto $dto): void
	{
		$operator = $condition->getOperator();
		$value = $condition->getRightOperand();
		self::validateArrayValue($operator, $value);
		if ($operator === Operator::Between && count($value) !== 2)
		{
			throw new InvalidFilterException("Operator \"$operator->value\" requires an array only with 2 items.");
		}

		$operandType = $dto->getFields()->getMeta($condition->getLeftOperand())->getPropertyType();
		$field = $condition->getLeftOperand();

		if (!in_array($operandType, [DateTime::class, Date::class, 'int', 'float'], true))
		{
			throw new InvalidFilterException("You are can not use operator \"$operator->value\" for dto field \"$field\" with type $operandType.");
		}

		foreach ($value as $valueItem)
		{
			if (empty($valueItem))
			{
				throw new InvalidFilterException("Operator \"$operator->value\" should be used with compatible types for this field \"$field\" (int, float, Date, DateTime).");
			}
			if (preg_match('/^-?\d+(\.\d+)?$/', $valueItem)) // is_numeric
			{
				if (in_array($operandType, [Date::class, DateTime::class], true))
				{
					throw new InvalidFilterException("Operator \"$operator->value\" should be used with compatible types for this field \"$field\" (Date or DateTime).");
				}
			}
			else // Date or DateTime
			{
				if (in_array($operandType, ['int', 'float'], true))
				{
					throw new InvalidFilterException("Operator \"$operator->value\" should be used with compatible types for this field \"$field\" (int or float).");
				}

				if ($operandType === DateTime::class && !$valueItem instanceof DateTime)
				{
					throw new InvalidFilterException("Use correct DateTime format DATE_ATOM");
				}

				if ($operandType === Date::class && !$valueItem instanceof Date)
				{
					throw new InvalidFilterException("Use correct Date format YYYY-MM-DD");
				}
			}
		}
	}

	/**
	 * @throws InvalidFilterException
	 */
	private static function validateArrayValue(Operator $operator, mixed $value): void
	{
		if (!is_array($value))
		{
			throw new InvalidFilterException("Operator \"$operator->value\" requires an array value.");
		}
	}
}
