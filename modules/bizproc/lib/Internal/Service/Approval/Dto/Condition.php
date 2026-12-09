<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Dto;

/**
 * One condition of a group: a field of the document, an operator and the value the employee wrote the
 * rule with. A condition of kind AI asks the model instead of the fields, and its question is the value.
 *
 * The list of operators is closed and belongs here: it is the same list the rule builder offers, the
 * controller accepts and the engine knows how to answer. An operator outside it never matches.
 *
 * What an AI condition adds over a field one - the question, the scope it sends and the fields the
 * narrow scope lists - are properties of their own rather than a bag inside the value: the engine, the
 * controller and the storage all read the same three names.
 */
final class Condition
{
	public const KIND_FIELD = 'FIELD';
	public const KIND_AI = 'AI';

	public const OPERATOR_EQUAL = 'eq';
	public const OPERATOR_NOT_EQUAL = 'ne';
	public const OPERATOR_GREATER = 'gt';
	public const OPERATOR_GREATER_OR_EQUAL = 'gte';
	public const OPERATOR_LESS = 'lt';
	public const OPERATOR_LESS_OR_EQUAL = 'lte';
	public const OPERATOR_CONTAINS = 'contains';
	public const OPERATOR_NOT_CONTAINS = 'not_contains';
	public const OPERATOR_REGEXP = 'regexp';
	public const OPERATOR_EMPTY = 'empty';
	public const OPERATOR_NOT_EMPTY = 'not_empty';

	public const OPERATORS = [
		self::OPERATOR_EQUAL,
		self::OPERATOR_NOT_EQUAL,
		self::OPERATOR_GREATER,
		self::OPERATOR_GREATER_OR_EQUAL,
		self::OPERATOR_LESS,
		self::OPERATOR_LESS_OR_EQUAL,
		self::OPERATOR_CONTAINS,
		self::OPERATOR_NOT_CONTAINS,
		self::OPERATOR_REGEXP,
		self::OPERATOR_EMPTY,
		self::OPERATOR_NOT_EMPTY,
	];

	/**
	 * @param string[] $fields fields an AI condition of the narrow scope sends; empty for every other
	 */
	public function __construct(
		public readonly string $field,
		public readonly string $operator,
		public readonly mixed $value = null,
		public readonly string $kind = self::KIND_FIELD,
		public readonly AiScope $scope = AiScope::DEFAULT,
		public readonly array $fields = [],
	)
	{
	}

	/**
	 * Restores a condition from the group of a stored rule. The input is what the employee once sent,
	 * kept as json ever since, so nothing in it is trusted: a shape the condition cannot be built from
	 * becomes a condition that matches nothing.
	 */
	public static function fromArray(array $condition): self
	{
		return new self(
			field: self::asString($condition['field'] ?? null),
			operator: self::asString($condition['operator'] ?? null),
			value: $condition['value'] ?? null,
			kind: ($condition['kind'] ?? null) === self::KIND_AI ? self::KIND_AI : self::KIND_FIELD,
			scope: AiScope::fromString($condition['scope'] ?? null),
			fields: self::asFieldList($condition['fields'] ?? null),
		);
	}

	public function toArray(): array
	{
		$condition = [
			'kind' => $this->kind,
			'field' => $this->field,
			'operator' => $this->operator,
			'value' => $this->value,
		];

		if ($this->isAi())
		{
			$condition['scope'] = $this->scope->value;
			$condition['fields'] = $this->fields;
		}

		return $condition;
	}

	public function isAi(): bool
	{
		return $this->kind === self::KIND_AI;
	}

	/**
	 * What the model is asked. An AI condition carries the question of the employee in place of the
	 * value a field condition compares with.
	 */
	public function getQuestion(): string
	{
		return $this->isAi() ? trim(self::asString($this->value)) : '';
	}

	private static function asString(mixed $value): string
	{
		return is_scalar($value) ? (string)$value : '';
	}

	/**
	 * @return string[]
	 */
	private static function asFieldList(mixed $fields): array
	{
		if (!is_array($fields))
		{
			return [];
		}

		$read = [];
		foreach ($fields as $field)
		{
			$name = self::asString($field);
			if ($name !== '')
			{
				$read[] = $name;
			}
		}

		return $read;
	}
}
