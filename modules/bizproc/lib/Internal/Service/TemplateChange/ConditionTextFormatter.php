<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Activity\Condition;
use Bitrix\Bizproc\Activity\Dto\ExpressionLabelDictionary;
use Bitrix\Bizproc\Activity\ReadableExpressionResolver;
use Bitrix\Main\Localization\Loc;

/**
 * A condition as a person reads it: "Stage equals New and Amount greater than 5". Takes the conditions of a
 * node, one construction of the rules, a list of them, a whole rules container, an automation condition group
 * or the positional conditions a field condition keeps.
 */
final class ConditionTextFormatter
{
	private const OR_JOINERS = ['1', 'OR', 'condition:or'];
	private const VALUE_SEPARATOR = ', ';
	private const DOCUMENT_OBJECT = 'Document';

	/** @var array<string, string>|null */
	private ?array $operators = null;

	/** @var array<string, string>|null */
	private static ?array $knownOperators = null;

	private ?self $previous = null;

	/** @var array<string, ReadableExpressionResolver> */
	private array $referenceResolvers = [];

	/**
	 * @param ExpressionLabelDictionary|null $references labels of the template a condition on its variables,
	 *     parameters or outputs of its nodes names them by
	 */
	public function __construct(
		private readonly DocumentFieldSettings $documentFields,
		private readonly HistoryValueFormatter $values,
		private readonly ?ExpressionLabelDictionary $references = null,
	) {}

	/**
	 * The formatter of the conditions of the previous side of a comparison,
	 * see {@see HistoryValueFormatter::previous()}.
	 */
	public function previous(): self
	{
		$previousValues = $this->values->previous();
		if ($previousValues === $this->values)
		{
			return $this;
		}

		return $this->previous ??= new self($this->documentFields, $previousValues, $this->references);
	}

	/**
	 * A setting holding conditions of its own, the way the condition of a branch keeps them.
	 */
	public static function isCondition(mixed $value): bool
	{
		if (!is_array($value) || $value === [] || !array_is_list($value))
		{
			return false;
		}

		foreach ($value as $item)
		{
			$isNamed = is_array($item) && array_key_exists('field', $item) && array_key_exists('operator', $item);
			if (!$isNamed && !self::isPositionalCondition($item))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * A condition the way the field and variable conditions keep it: field, operator, value and joiner.
	 */
	private static function isPositionalCondition(mixed $item): bool
	{
		return is_array($item)
			&& array_is_list($item)
			&& in_array(count($item), [3, 4], true)
			&& is_string($item[0])
			&& $item[0] !== ''
			&& is_string($item[1])
			&& array_key_exists($item[1], self::$knownOperators ??= Condition::getOperatorList())
		;
	}

	public function format(mixed $condition, array $documentType): ?string
	{
		$fields = $this->documentFields->documentFields($documentType);
		$values = $this->values->forDocumentType($documentType);

		$text = '';
		foreach (self::readConditions($condition) as [$joiner, $field, $operator, $value, $object])
		{
			if ($text !== '')
			{
				$text .= ' ' . $this->joinerText($joiner) . ' ';
			}
			$text .= $object === null
				? $this->conditionText($values, $fields, $field, $operator, $value)
				: $this->referenceConditionText($values, $documentType, $object, $field, $operator, $value);
		}

		return $text === '' ? null : $text;
	}

	/**
	 * @return \Generator<array{0: mixed, 1: string, 2: string, 3: mixed, 4: ?string}> joiner, field, operator,
	 *     value and the object of the field other than the document
	 */
	private static function readConditions(mixed $condition): \Generator
	{
		if (!is_array($condition))
		{
			return;
		}

		if (is_string($condition['type'] ?? null) && is_array($condition['expression'] ?? null))
		{
			$expression = $condition['expression'];
			if (array_key_exists('field', $expression))
			{
				yield self::readCondition($condition['type'], $expression);

				return;
			}

			yield from self::readConditions($expression);

			return;
		}

		if (array_key_exists('field', $condition) && array_key_exists('operator', $condition))
		{
			yield self::readCondition($condition['joiner'] ?? null, $condition);

			return;
		}

		if (self::isPositionalCondition($condition))
		{
			yield [$condition[3] ?? null, $condition[0], $condition[1], $condition[2], null];

			return;
		}

		if (self::isJoinedItems($condition['items'] ?? null))
		{
			yield from self::readJoinedItems($condition['items']);

			return;
		}

		foreach (['ruleCards', 'constructions', 'conditions'] as $key)
		{
			if (is_array($condition[$key] ?? null))
			{
				yield from self::readConditions($condition[$key]);

				return;
			}
		}

		foreach ($condition as $item)
		{
			yield from self::readConditions($item);
		}
	}

	/**
	 * Items of an automation condition group: pairs of a condition and the joiner that links it to the next one.
	 */
	private static function isJoinedItems(mixed $items): bool
	{
		if (!is_array($items) || $items === [] || !array_is_list($items))
		{
			return false;
		}

		foreach ($items as $item)
		{
			if (!is_array($item) || !array_is_list($item) || count($item) !== 2 || !is_array($item[0]))
			{
				return false;
			}
		}

		return true;
	}

	private static function readJoinedItems(array $items): \Generator
	{
		$joiner = null;
		foreach ($items as [$item, $nextJoiner])
		{
			$isFirst = true;
			foreach (self::readConditions($item) as $condition)
			{
				if ($isFirst)
				{
					$condition[0] = $joiner;
					$isFirst = false;
				}

				yield $condition;
			}

			$joiner = $nextJoiner;
		}
	}

	private static function readCondition(mixed $joiner, array $expression): array
	{
		$field = $expression['field'];
		$fieldId = is_array($field) ? ($field['fieldId'] ?? '') : $field;
		$object = $expression['object'] ?? null;

		return [
			$joiner,
			is_scalar($fieldId) ? (string)$fieldId : '',
			(string)($expression['operator'] ?? ''),
			$expression['value'] ?? null,
			is_string($object) && $object !== '' && $object !== self::DOCUMENT_OBJECT ? $object : null,
		];
	}

	private function referenceConditionText(
		HistoryValueFormatter $values,
		array $documentType,
		string $object,
		string $field,
		string $operator,
		mixed $value,
	): string
	{
		return $this->joinParts(
			$this->referenceLabel($documentType, $object, $field) ?? $field,
			$operator,
			$values->format($value, null),
		);
	}

	private function referenceLabel(array $documentType, string $object, string $field): ?string
	{
		if ($this->references === null)
		{
			return null;
		}

		$resolver = $this->referenceResolvers[serialize($documentType)]
			??= new ReadableExpressionResolver($documentType, $this->references);
		$result = $resolver->resolve('{=' . $object . ':' . $field . '}');

		return $result->isFullyResolved ? mb_substr($result->text, 1, -1) : null;
	}

	private function conditionText(
		HistoryValueFormatter $values,
		array $fields,
		string $field,
		string $operator,
		mixed $value,
	): string
	{
		$fieldTitle = $fields[$field]['Name'] ?? null;
		$descriptor = [
			'type' => $fields[$field]['Type'] ?? null,
			'options' => $fields[$field]['Options'] ?? null,
		];

		return $this->joinParts(
			is_string($fieldTitle) && !\CBPHelper::isEmptyValue($fieldTitle) ? $fieldTitle : $field,
			$operator,
			$values->format($value, $descriptor),
		);
	}

	/**
	 * @param array<string, string> $values
	 */
	private function joinParts(string $fieldTitle, string $operator, array $values): string
	{
		return implode(' ', array_filter(
			[$fieldTitle, $this->operatorTitle($operator), implode(self::VALUE_SEPARATOR, $values)],
			static fn(string $part): bool => $part !== '',
		));
	}

	private function operatorTitle(string $operator): string
	{
		$this->operators ??= Condition::getOperatorList();
		$title = $this->operators[$operator] ?? null;

		return is_string($title) && $title !== '' ? $title : $operator;
	}

	private function joinerText(mixed $joiner): string
	{
		$isOr = in_array((string)$joiner, self::OR_JOINERS, true);

		return (string)(Loc::getMessage(
			$isOr ? 'BIZPROC_TEMPLATE_CHANGE_CONDITION_JOINER_OR' : 'BIZPROC_TEMPLATE_CHANGE_CONDITION_JOINER_AND',
		) ?? '');
	}
}
