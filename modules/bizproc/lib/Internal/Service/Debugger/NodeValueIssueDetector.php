<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Debugger;

/**
 * Where the computed values of a node diverge from what was expected of them. The list of codes is closed:
 * a required property left empty after the computation and a value that still carries a template of an
 * expression - nothing else is a discrepancy for the journal.
 *
 * The properties map comes from outside and the detector never fetches it: on a map that declares no
 * `Required` it reports unresolved expressions alone. The values are the computed ones, taken before any
 * normalization, so a value cut for the journal neither hides a leftover template nor invents one.
 */
final class NodeValueIssueDetector
{
	public const CODE_REQUIRED_EMPTY = 'required_empty';
	public const CODE_UNRESOLVED_EXPRESSION = 'unresolved_expression';

	private const MAX_ARRAY_DEPTH = 512;
	private const MAX_ARRAY_ITEMS = 65536;

	/**
	 * @param array<string, mixed> $values computed values, keyed by property name
	 * @param array<string, array> $propertiesMap settings form map of the activity, keyed by property name
	 * @param array<string, bool> $failedCalculations unchanged expressions rejected by the engine's calculator
	 *
	 * @return list<array{code: string, property: string}>
	 */
	public function check(array $values, array $propertiesMap, array $failedCalculations = []): array
	{
		$issues = [];
		foreach ($values as $name => $value)
		{
			$property = (string)$name;

			if (
				\CBPHelper::getBool($propertiesMap[$property]['Required'] ?? null)
				&& $this->isEmptyValue($value)
			)
			{
				$issues[] = ['code' => self::CODE_REQUIRED_EMPTY, 'property' => $property];
			}

			$remainingItems = self::MAX_ARRAY_ITEMS;
			if (
				($failedCalculations[$property] ?? false) === true
				|| $this->hasUnresolvedExpression($value, 1, [], $remainingItems)
			)
			{
				$issues[] = ['code' => self::CODE_UNRESOLVED_EXPRESSION, 'property' => $property];
			}
		}

		return $issues;
	}

	private function isEmptyValue(mixed $value): bool
	{
		if (is_array($value))
		{
			foreach ($value as $item)
			{
				if ($item !== null && $item !== '' && $item !== false)
				{
					return false;
				}
			}

			return true;
		}

		return $value === null || $value === '' || $value === false;
	}

	/**
	 * A template left inside a value is not an expression the whole value consists of, so the inline patterns
	 * answer here and {@see \CBPActivity::isExpression()} does not: the `CalcPattern` behind it takes any
	 * string with a leading `=`, and resolved text like `=== Result ===` carries no template at all. These
	 * are the very patterns `\CBPActivity::parseValue()` substitutes by, so what they still match is what the
	 * computation left unresolved. A list reports its property once within the supported traversal bounds.
	 */
	private function hasUnresolvedExpression(
		mixed $value,
		int $depth,
		array $referencePath,
		int &$remainingItems,
	): bool
	{
		if (is_array($value))
		{
			if ($depth > self::MAX_ARRAY_DEPTH)
			{
				return false;
			}

			foreach ($value as $key => $item)
			{
				if ($remainingItems-- <= 0)
				{
					return false;
				}

				$childPath = $referencePath;
				if (is_array($item))
				{
					$referenceId = \ReflectionReference::fromArrayElement($value, $key)?->getId();
					if ($referenceId !== null)
					{
						if (isset($childPath[$referenceId]))
						{
							continue;
						}

						$childPath[$referenceId] = true;
					}
				}

				if ($this->hasUnresolvedExpression($item, $depth + 1, $childPath, $remainingItems))
				{
					return true;
				}
			}

			return false;
		}

		if (!is_string($value))
		{
			return false;
		}

		return preg_match(\CBPActivity::ValueInlinePattern, $value) === 1
			|| preg_match(\CBPActivity::CalcInlinePattern, $value) === 1;
	}
}
