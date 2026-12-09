<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Condition;

use Bitrix\Bizproc\BaseType\Value;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\Document\DocumentComplexType;
use Bitrix\Bizproc\Internal\Exception\Approval\ConditionFailedException;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Condition;

/**
 * Whether one condition of a rule holds for the document of the task.
 *
 * The same field is read in two ways. A number is compared as it is stored, so an amount, an id and the
 * option of a list meet the value the rule was written with. A text is compared as the employee sees it
 * in the card, so a date, a user and the caption of a list option mean in the rule what they mean on the
 * screen.
 *
 * A field holding several values matches when any of them matches; the two negative operators are the
 * exception, because "does not contain" means none of the values contains it.
 *
 * Nothing here decides "matched" on a doubt: a field the document does not carry, a pair that cannot be
 * compared and a regular expression that does not compile all mean "did not match". A check that fails
 * on the data of the document - a regular expression the value broke, an error on the way to the
 * printable value - has no answer at all and is reported by {@see ConditionFailedException}: read as "did
 * not match", it would let the author of the document switch a rule off and send the run on to the next
 * one.
 */
class ConditionEvaluator
{
	/** delimiters tried for the expression the employee wrote, the first one it does not contain wins */
	private const REGEXP_DELIMITERS = ['~', '#', '%', '!', '@'];

	/** base types whose values are equated and ordered as moments and not as the text they print as */
	private const MOMENT_TYPES = [FieldType::DATE, FieldType::DATETIME, FieldType::TIME];

	/** @var array<string, array<string, FieldType|null>> field type by document type key and field name */
	private array $fieldTypes = [];

	/** @var array<string, bool> whether a pattern compiles, by the pattern */
	private array $compiledPatterns = [];

	/**
	 * @throws ConditionFailedException when the condition has no answer for this document
	 */
	public function match(Condition $condition, array $document, DocumentComplexType $documentType): bool
	{
		try
		{
			return $this->evaluate($condition, $document, $documentType);
		}
		catch (ConditionFailedException $failure)
		{
			throw $failure;
		}
		catch (\Throwable $error)
		{
			throw new ConditionFailedException('The condition could not be evaluated: ' . $error->getMessage(), $error);
		}
	}

	private function evaluate(Condition $condition, array $document, DocumentComplexType $documentType): bool
	{
		if ($condition->isAi() || !array_key_exists($condition->field, $document))
		{
			return false;
		}

		$raw = $document[$condition->field];

		if ($condition->operator === Condition::OPERATOR_EMPTY)
		{
			return \CBPHelper::isEmptyValue($raw);
		}

		if ($condition->operator === Condition::OPERATOR_NOT_EMPTY)
		{
			return !\CBPHelper::isEmptyValue($raw);
		}

		$values = $this->valuesOf($raw);
		if (!$values)
		{
			return false;
		}

		$fieldType = $this->fieldTypeOf($condition->field, $documentType);

		// equality and ordering are answered over the comparable form of the two sides, and the text
		// operators below over the values themselves: only the former have a meaning for a moment
		$expected = $this->comparable($condition->value, $fieldType);

		return match ($condition->operator) {
			Condition::OPERATOR_EQUAL => $this->anyValue(
				$values,
				fn(mixed $value): bool => $this->equals($this->comparable($value, $fieldType), $expected) === true,
			),
			Condition::OPERATOR_NOT_EQUAL => $this->everyValue(
				$values,
				fn(mixed $value): bool => $this->equals($this->comparable($value, $fieldType), $expected) === false,
			),
			Condition::OPERATOR_GREATER => $this->anyValue(
				$values,
				fn(mixed $value): bool => $this->isOrdered($this->comparable($value, $fieldType), $expected, [1]),
			),
			Condition::OPERATOR_GREATER_OR_EQUAL => $this->anyValue(
				$values,
				fn(mixed $value): bool => $this->isOrdered($this->comparable($value, $fieldType), $expected, [0, 1]),
			),
			Condition::OPERATOR_LESS => $this->anyValue(
				$values,
				fn(mixed $value): bool => $this->isOrdered($this->comparable($value, $fieldType), $expected, [-1]),
			),
			Condition::OPERATOR_LESS_OR_EQUAL => $this->anyValue(
				$values,
				fn(mixed $value): bool => $this->isOrdered($this->comparable($value, $fieldType), $expected, [-1, 0]),
			),
			Condition::OPERATOR_CONTAINS => $this->anyValue(
				$values,
				fn(mixed $value): bool => $this->contains($value, $fieldType, $condition->value) === true,
			),
			Condition::OPERATOR_NOT_CONTAINS => $this->everyValue(
				$values,
				fn(mixed $value): bool => $this->contains($value, $fieldType, $condition->value) === false,
			),
			Condition::OPERATOR_REGEXP => $this->anyValue(
				$values,
				fn(mixed $value): bool => $this->matchesRegexp($value, $fieldType, $condition->value),
			),
			default => false,
		};
	}

	/**
	 * The values of the field as a plain list. A list of options arrives keyed by the option, and the
	 * option - not its caption - is what the rule was written with.
	 *
	 * @return array<int, mixed>
	 */
	private function valuesOf(mixed $raw): array
	{
		if (!is_array($raw))
		{
			return [$raw];
		}

		return \CBPHelper::isAssociativeArray($raw) ? array_keys($raw) : array_values($raw);
	}

	/**
	 * @param array<int, mixed> $values
	 */
	private function anyValue(array $values, callable $holds): bool
	{
		foreach ($values as $value)
		{
			if ($holds($value))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<int, mixed> $values
	 */
	private function everyValue(array $values, callable $holds): bool
	{
		foreach ($values as $value)
		{
			if (!$holds($value))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * The form equality and ordering are answered over. A moment is answered over its timestamp: the
	 * employee writing a date means the day and not the letters it is spelled with, and the server
	 * offers them equality and ordering for such a field
	 * {@see \Bitrix\Bizproc\Controller\ApprovalRules::operatorsOfBaseType()}. Everything else is
	 * answered over itself, as it always was.
	 *
	 * @return mixed the timestamp of a moment, null for a moment nothing can be made of, the value
	 *         itself for a field of any other type
	 */
	private function comparable(mixed $value, ?FieldType $fieldType): mixed
	{
		if ($fieldType === null || !in_array($fieldType->getBaseType(), self::MOMENT_TYPES, true))
		{
			return $value;
		}

		$singleValueType = clone $fieldType;
		$singleValueType->setMultiple(false);

		// the field itself knows every form its value arrives in - the object of the document, the
		// serialized string with the offset of its author, the date the employee typed into the rule
		$internal = $singleValueType->internalizeValue('Document', $value);

		$timestamp = match (true)
		{
			$internal instanceof Value\Date, $internal instanceof Value\Time => $internal->getTimestamp(),
			$internal instanceof \Bitrix\Main\Type\Date => $internal->getTimestamp(),
			default => null,
		};

		return is_int($timestamp) ? $timestamp : null;
	}

	/**
	 * @return bool|null null when the two sides cannot be brought to a common form
	 */
	private function equals(mixed $value, mixed $expected): ?bool
	{
		if (is_numeric($value) && is_numeric($expected))
		{
			return (float)$value === (float)$expected;
		}

		if (is_scalar($value) && is_scalar($expected))
		{
			return (string)$value === (string)$expected;
		}

		return null;
	}

	/**
	 * Ordering is answered for numbers only - a moment reaches here as its timestamp {@see self::comparable()},
	 * while "greater" over a text says nothing the employee meant, and a comparison without an answer is
	 * not a match.
	 *
	 * @param array<int, int> $accepted the results of the comparison the operator counts as a match
	 */
	private function isOrdered(mixed $value, mixed $expected, array $accepted): bool
	{
		if (!is_numeric($value) || !is_numeric($expected))
		{
			return false;
		}

		return in_array((float)$value <=> (float)$expected, $accepted, true);
	}

	/**
	 * @return bool|null null when either side has no printable form
	 */
	private function contains(mixed $value, ?FieldType $fieldType, mixed $needle): ?bool
	{
		$printable = $this->printable($value, $fieldType);
		if ($printable === null || !is_scalar($needle) || (string)$needle === '')
		{
			return null;
		}

		return mb_stripos($printable, (string)$needle) !== false;
	}

	private function matchesRegexp(mixed $value, ?FieldType $fieldType, mixed $expression): bool
	{
		$printable = $this->printable($value, $fieldType);
		if ($printable === null || !is_scalar($expression) || (string)$expression === '')
		{
			return false;
		}

		$pattern = $this->toPattern((string)$expression);
		if ($pattern === null || !$this->compiles($pattern))
		{
			return false;
		}

		$matched = @preg_match($pattern, $printable);
		if ($matched === false)
		{
			throw new ConditionFailedException('The regular expression could not be matched: ' . preg_last_error_msg());
		}

		return $matched === 1;
	}

	/**
	 * A pattern that does not compile is a defect of the rule and does not depend on the document, unlike
	 * a failure of a pattern that does compile.
	 */
	private function compiles(string $pattern): bool
	{
		return $this->compiledPatterns[$pattern] ??= (@preg_match($pattern, '') !== false);
	}

	/**
	 * The employee writes the expression itself, without the delimiters PCRE wants around it, so they
	 * are put around it here. An expression that uses every delimiter offered is left unanswered.
	 */
	private function toPattern(string $expression): ?string
	{
		foreach (self::REGEXP_DELIMITERS as $delimiter)
		{
			if (!str_contains($expression, $delimiter))
			{
				return $delimiter . $expression . $delimiter . 'iu';
			}
		}

		return null;
	}

	/**
	 * The value as the employee reads it in the card. A field whose type the document does not declare
	 * prints as itself, and a value that has no printable form at all is left unanswered.
	 */
	private function printable(mixed $value, ?FieldType $fieldType): ?string
	{
		if ($fieldType !== null)
		{
			$singleValueType = clone $fieldType;
			$singleValueType->setMultiple(false);

			$formatted = $singleValueType->formatValue($value);
			if (is_scalar($formatted))
			{
				return (string)$formatted;
			}
		}

		return is_scalar($value) ? (string)$value : null;
	}

	private function fieldTypeOf(string $field, DocumentComplexType $documentType): ?FieldType
	{
		$key = $documentType->getKey();
		if (!array_key_exists($field, $this->fieldTypes[$key] ?? []))
		{
			$documentService = \CBPRuntime::getRuntime()->getDocumentService();
			$documentFields = $documentService->getDocumentFields($documentType->toArray());
			$property = is_array($documentFields) ? ($documentFields[$field] ?? null) : null;

			$this->fieldTypes[$key][$field] = is_array($property)
				? $documentService->getFieldTypeObject($documentType->toArray(), $property)
				: null;
		}

		return $this->fieldTypes[$key][$field];
	}
}
