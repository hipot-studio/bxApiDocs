<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\MatchStrictness;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RuleCondition;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\SearchRule;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\ValuePair;

final class PairMatcher
{
	/**
	 * @param array<string, ValuePair[]> $leftValues
	 * @param array<string, ValuePair[]> $rightValues
	 */
	public static function matches(
		array $leftValues,
		array $rightValues,
		SearchRule $rule,
	): bool
	{
		return self::findMatch($leftValues, $rightValues, $rule) !== null;
	}

	/**
	 * Returns every condition of the AND-group the pair actually agrees on, each with the value
	 * it agreed on, so the caller can show the user what exactly matched. Conditions of OR-groups
	 * that did not agree are not returned. Null means the pair does not satisfy the rule.
	 *
	 * @param array<string, ValuePair[]> $leftValues
	 * @param array<string, ValuePair[]> $rightValues
	 * @return list<array{fieldId: string, value: string, normalizedValue: string, matchStrictness: string, matchedValue?: string}>|null
	 */
	public static function findMatch(
		array $leftValues,
		array $rightValues,
		SearchRule $rule,
	): ?array
	{
		$match = self::findMatchPair($leftValues, $rightValues, $rule);

		return $match === null ? null : $match['left'];
	}

	/**
	 * Returns each record's own values for the conditions that matched the pair.
	 *
	 * @param array<string, ValuePair[]> $leftValues
	 * @param array<string, ValuePair[]> $rightValues
	 * @return array{left: list<array{fieldId: string, value: string, normalizedValue: string, matchStrictness: string, matchedValue?: string}>, right: list<array{fieldId: string, value: string, normalizedValue: string, matchStrictness: string, matchedValue?: string}>}|null
	 */
	public static function findMatchPair(
		array $leftValues,
		array $rightValues,
		SearchRule $rule,
	): ?array
	{
		foreach ($rule->getGroups() as $group)
		{
			$matched = self::matchGroupPair($leftValues, $rightValues, $group);
			if ($matched !== null)
			{
				return $matched;
			}
		}

		return null;
	}

	/**
	 * @param array<string, ValuePair[]> $leftValues
	 * @param array<string, ValuePair[]> $rightValues
	 * @param RuleCondition[] $group
	 * @return array{left: list<array{fieldId: string, value: string, normalizedValue: string, matchStrictness: string, matchedValue?: string}>, right: list<array{fieldId: string, value: string, normalizedValue: string, matchStrictness: string, matchedValue?: string}>}|null
	 */
	private static function matchGroupPair(
		array $leftValues,
		array $rightValues,
		array $group,
	): ?array
	{
		$leftMatches = [];
		$rightMatches = [];
		foreach ($group as $condition)
		{
			$pair = self::matchConditionPair(
				$leftValues[$condition->fieldId] ?? [],
				$rightValues[$condition->fieldId] ?? [],
				$condition->strictness,
			);
			if ($pair === null)
			{
				return null;
			}

			$description = self::describeMatchPair($condition->fieldId, $pair['left'], $pair['right'], $condition->strictness);
			$leftMatches[] = $description['left'];
			$rightMatches[] = $description['right'];
		}

		return ['left' => $leftMatches, 'right' => $rightMatches];
	}

	/** Describes an already matched pair without losing the condition that matched it. */
	public static function describeMatchPair(
		string $fieldId,
		ValuePair $left,
		ValuePair $right,
		MatchStrictness $strictness,
	): array
	{
		$shared = ['matchStrictness' => $strictness->value];
		if ($strictness === MatchStrictness::PARTIAL)
		{
			$shared['matchedValue'] = str_starts_with($left->normalized, $right->normalized)
				? $right->normalized
				: $left->normalized;
		}

		return [
			'left' => ['fieldId' => $fieldId, 'value' => $left->original, 'normalizedValue' => $left->normalized] + $shared,
			'right' => ['fieldId' => $fieldId, 'value' => $right->original, 'normalizedValue' => $right->normalized] + $shared,
		];
	}

	/**
	 * Any value on the left against any value on the right: a card with three phone numbers is
	 * a duplicate as soon as one of them is shared. Returns the left pair of the agreeing pair of
	 * values — carrying both forms lets the caller show the match in the original text while
	 * explaining it with the normalized one, whichever form the condition itself compared by.
	 *
	 * @param ValuePair[] $left
	 * @param ValuePair[] $right
	 */
	private static function matchConditionPair(
		array $left,
		array $right,
		MatchStrictness $strictness,
	): ?array
	{
		if ($strictness === MatchStrictness::EXACT || $strictness === MatchStrictness::NORMALIZED)
		{
			return self::matchEqualValues($left, $right, $strictness);
		}

		foreach ($left as $leftPair)
		{
			$leftValue = $strictness->valueToCompare($leftPair);
			if ($leftValue === '')
			{
				continue;
			}

			foreach ($right as $rightPair)
			{
				$rightValue = $strictness->valueToCompare($rightPair);
				if ($rightValue !== '' && self::matchesValue($leftValue, $rightValue, $strictness))
				{
					return ['left' => $leftPair, 'right' => $rightPair];
				}
			}
		}

		return null;
	}

	/**
	 * @param ValuePair[] $left
	 * @param ValuePair[] $right
	 * @return array{left: ValuePair, right: ValuePair}|null
	 */
	private static function matchEqualValues(
		array $left,
		array $right,
		MatchStrictness $strictness,
	): ?array
	{
		$rightByValue = [];
		foreach ($right as $rightPair)
		{
			$rightValue = $strictness->valueToCompare($rightPair);
			if ($rightValue === '')
			{
				continue;
			}

			$key = "\0" . $rightValue;
			if (!isset($rightByValue[$key]))
			{
				$rightByValue[$key] = $rightPair;
			}
		}

		foreach ($left as $leftPair)
		{
			$leftValue = $strictness->valueToCompare($leftPair);
			if ($leftValue === '')
			{
				continue;
			}

			$rightPair = $rightByValue["\0" . $leftValue] ?? null;
			if ($rightPair !== null)
			{
				return ['left' => $leftPair, 'right' => $rightPair];
			}
		}

		return null;
	}

	// Both `exact` and `normalized` compare by equality; they differ only in which form of the
	// value {@see MatchStrictness::valueToCompare()} resolved before this method ever sees it.
	public static function matchesValue(
		string $left,
		string $right,
		MatchStrictness $strictness,
	): bool
	{
		return match ($strictness)
		{
			MatchStrictness::EXACT, MatchStrictness::NORMALIZED => $left === $right,
			MatchStrictness::PARTIAL => self::matchesByPrefix($left, $right),
			MatchStrictness::TYPO => throw new \InvalidArgumentException('Unsupported match strictness'),
		};
	}

	// A value shorter than the blocking prefix never shares a bucket with its own extension,
	// so for such values "by part of the value" can only mean equality. Keeping the matcher
	// wider than the bucket would promise pairs the second phase can never produce.
	private static function matchesByPrefix(string $left, string $right): bool
	{
		if (
			mb_strlen($left) < BlockingKeyBuilder::PREFIX_LENGTH
			|| mb_strlen($right) < BlockingKeyBuilder::PREFIX_LENGTH
		)
		{
			return $left === $right;
		}

		return str_starts_with($left, $right) || str_starts_with($right, $left);
	}
}

