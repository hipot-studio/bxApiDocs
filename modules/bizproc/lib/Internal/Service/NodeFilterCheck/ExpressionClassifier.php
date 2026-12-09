<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\NodeFilterCheck;

use Bitrix\Bizproc\Workflow\Type\GlobalConst;
use Bitrix\Bizproc\Workflow\Type\GlobalVar;

final class ExpressionClassifier
{
	private const PRINTABLE_SUFFIX = '_printable';
	private const ALWAYS_EVALUABLE_OBJECTS = ['Constant', 'System'];
	private const GLOBAL_OBJECTS = ['GlobalConst' => GlobalConst::class, 'GlobalVar' => GlobalVar::class];
	private const PARAMETER_OBJECTS = ['Template', 'Parameter'];
	private const RUNTIME_OBJECTS = [
		'Workflow',
		'User',
		'System',
		'Template',
		'Parameter',
		'Variable',
		'Constant',
		'GlobalConst',
		'GlobalVar',
		'Document',
		'Input',
	];

	/**
	 * @param array $parameters Template parameters, key => property with optional 'Default'.
	 * @param array<string, string> $pairedVariables Variable key => key of the parameter that starts it.
	 * @param array $templateDocumentType Globals are evaluable only when visible for it.
	 * @param \CBPActivity|null $node Evaluates the elements of a list value the way the runtime does before it reads
	 *     a list of two strings as an object and a field; without it the elements are taken literally.
	 */
	public function __construct(
		private readonly array $parameters,
		private readonly array $pairedVariables,
		private readonly array $templateDocumentType = [],
		private readonly ?\CBPActivity $node = null,
	)
	{
	}

	/**
	 * @return list<array{condition: int, expressions: list<array{expression: string, evaluable: bool}>}>
	 */
	public function classify(array $conditions): array
	{
		$result = [];
		foreach ($this->getConditionValues($conditions) as $index => $value)
		{
			$expressions = [];
			foreach ($this->findTokens($value) as $match)
			{
				$expressions[$match[0]] ??= [
					'expression' => $match[0],
					'evaluable' => $this->isEvaluable($match['object'], $match['field']),
				];
			}

			$pair = $this->findPair($this->blankTokens($value));
			$pairExpression = $pair ? $this->toExpression(...$pair) : null;
			if ($pairExpression !== null)
			{
				$expressions[$pairExpression] ??= [
					'expression' => $pairExpression,
					'evaluable' => $this->isEvaluable(...$pair),
				];
			}

			if ($expressions)
			{
				$result[] = ['condition' => $index, 'expressions' => array_values($expressions)];
			}
		}

		return $result;
	}

	public function blank(array $conditions): array
	{
		foreach ($this->getConditionValues($conditions) as $index => $value)
		{
			$blanked = $this->blankTokens($value);
			$pair = $this->findPair($blanked);

			$conditions['items'][$index][0]['value'] = $pair && !$this->isEvaluable(...$pair) ? '' : $blanked;
		}

		return $conditions;
	}

	/**
	 * Conditions with every value evaluated once on the node and handed over as a literal the selection reads
	 * as is. A formula can build a reference no token showed, so a value that reaches a source the editor may
	 * not evaluate, or still carries an expression after the evaluation, is emptied.
	 */
	public function evaluate(array $conditions): array
	{
		$blanked = $this->blank($conditions);
		if ($this->node === null)
		{
			return $blanked;
		}

		foreach ($this->getConditionValues($blanked) as $index => $value)
		{
			$denied = false;
			$evaluated = $this->parseGuarded($value, $denied);

			$blanked['items'][$index][0]['value'] = $denied || !$this->isLiteral($evaluated) ? '' : $evaluated;
		}

		return $blanked;
	}

	/**
	 * @return array<int, mixed>
	 */
	private function getConditionValues(array $conditions): array
	{
		$values = [];
		foreach ((array)($conditions['items'] ?? []) as $index => $item)
		{
			if (is_array($item) && is_array($item[0] ?? null) && array_key_exists('value', $item[0]))
			{
				$values[$index] = $item[0]['value'];
			}
		}

		return $values;
	}

	private function findTokens(mixed $value): array
	{
		$matches = [];
		foreach ((array)$value as $single)
		{
			if (is_string($single) && preg_match_all(\CBPActivity::ValueInlinePattern, $single, $found, PREG_SET_ORDER))
			{
				array_push($matches, ...$found);
			}
		}

		return $matches;
	}

	private function blankTokens(mixed $value): mixed
	{
		return is_array($value)
			? array_map(fn(mixed $item) => is_array($item) ? '' : $this->blankString($item), $value)
			: $this->blankString($value)
		;
	}

	/**
	 * Object and field the runtime reads a list value as: its elements, evaluated and merged, are two strings
	 * and the first names a source the runtime resolves.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private function findPair(mixed $value): ?array
	{
		if (!is_array($value) || !array_is_list($value))
		{
			return null;
		}

		$resolved = [];
		foreach ($value as $item)
		{
			$item = is_string($item) && $this->node ? $this->parseGuarded($item) : $item;
			if (is_array($item))
			{
				$resolved = array_merge($resolved, $item);
			}
			else
			{
				$resolved[] = $item;
			}
		}

		if (
			count($resolved) !== 2
			|| !array_is_list($resolved)
			|| !is_string($resolved[0])
			|| !is_string($resolved[1])
			|| !$this->isRuntimeObject($resolved[0])
		)
		{
			return null;
		}

		return $resolved;
	}

	private function parseGuarded(mixed $value, bool &$denied = false): mixed
	{
		return $this->node->parseValue(
			$value,
			null,
			function (string $object, string $field, mixed $property, mixed $result) use (&$denied): mixed {
				if ($this->isEvaluable($object, $field))
				{
					return $result;
				}

				$denied = true;

				return '';
			},
		);
	}

	private function isRuntimeObject(string $object): bool
	{
		if (in_array($object, self::RUNTIME_OBJECTS, true))
		{
			return true;
		}

		return $object !== '' && $object !== '0' && $this->node?->workflow?->getActivityByName($object) !== null;
	}

	private function toExpression(string $object, string $field): ?string
	{
		$expression = '{=' . $object . ':' . $field . '}';
		$parsed = \CBPActivity::parseExpression($expression);

		return $parsed && $parsed['object'] === $object && $parsed['field'] === $field ? $expression : null;
	}

	private function blankString(mixed $value): mixed
	{
		if (!is_string($value))
		{
			return $value;
		}

		// blanking one token can glue its neighbours into a new one, so it repeats until nothing changes
		do
		{
			$previous = $value;
			$value = preg_replace_callback(
				\CBPActivity::ValueInlinePattern,
				fn(array $match) => $this->isEvaluable($match['object'], $match['field']) ? $match[0] : '',
				$previous,
			);
		}
		while (is_string($value) && $value !== $previous);

		return $value;
	}

	private function isEvaluable(string $object, string $field): bool
	{
		$field = $this->stripPrintableSuffix($field);

		if (in_array($object, self::ALWAYS_EVALUABLE_OBJECTS, true))
		{
			return true;
		}

		if (isset(self::GLOBAL_OBJECTS[$object]))
		{
			return self::GLOBAL_OBJECTS[$object]::getVisibleById($field, $this->templateDocumentType) !== null;
		}

		if (in_array($object, self::PARAMETER_OBJECTS, true))
		{
			return $this->hasLiteralParameterDefault($field);
		}

		if ($object === 'Variable')
		{
			$parameter = $this->pairedVariables[$field] ?? null;

			return $parameter === null || $this->hasLiteralParameterDefault((string)$parameter);
		}

		return false;
	}

	/**
	 * The runtime evaluates the default of a parameter when it reads it, so a default with expressions
	 * would bypass the classification.
	 */
	private function hasLiteralParameterDefault(string $key): bool
	{
		$default = $this->parameters[$key]['Default'] ?? null;

		return !\CBPHelper::isEmptyValue($default) && $this->isLiteral($default);
	}

	private function isLiteral(mixed $value): bool
	{
		if (is_string($value))
		{
			return !\CBPActivity::isExpression($value)
				&& !preg_match(\CBPActivity::ValueInlinePattern, $value)
				&& !preg_match(\CBPActivity::CalcInlinePattern, $value)
			;
		}

		if (!is_array($value))
		{
			return true;
		}

		foreach ($value as $item)
		{
			if (!$this->isLiteral($item))
			{
				return false;
			}
		}

		return $this->findPair($value) === null;
	}

	private function stripPrintableSuffix(string $field): string
	{
		return str_ends_with($field, self::PRINTABLE_SUFFIX)
			? substr($field, 0, -strlen(self::PRINTABLE_SUFFIX))
			: $field
		;
	}
}
