<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Label;

/**
 * Answers whether an auto-label rule holds for a message. Conditions join with AND, and every
 * condition is checked by the registry, so the matcher knows nothing about condition types and
 * needs no change when a new one appears.
 *
 * Pure by contract: the caller prepares the whole message context, nothing is read here.
 *
 * @phpstan-import-type MessageContext from RuleConditionRegistry
 */
class RuleMatcher
{
	private RuleConditionRegistry $registry;

	public function __construct(?RuleConditionRegistry $registry = null)
	{
		$this->registry = $registry ?? new RuleConditionRegistry();
	}

	/**
	 * A rule without conditions never holds: an empty rule would label every incoming message.
	 * A condition of an unknown type never holds either: dropping it would widen the rule beyond
	 * what its author asked for.
	 *
	 * @param array<int, array{TYPE: string, VALUE: string}> $conditions Rows of b_mail_user_label_rule_cond.
	 * @param MessageContext $message
	 */
	public function matches(array $conditions, array $message): bool
	{
		if ($conditions === [])
		{
			return false;
		}

		foreach ($conditions as $condition)
		{
			$type = RuleConditionType::tryFrom((string)($condition['TYPE'] ?? ''));
			$value = (string)($condition['VALUE'] ?? '');

			if ($type === null || !$this->registry->matchesCondition($type, $value, $message))
			{
				return false;
			}
		}

		return true;
	}
}
