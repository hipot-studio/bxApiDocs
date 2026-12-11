<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

/**
 * Whether a rule can run on a type, with its two distinguishable reasons kept apart rather than
 * folded into one bool: a field the rule names that the type does not have
 * ({@see $missingFieldIds}), and a level a condition asks for that its field does not allow
 * ({@see $strictnessViolations}). Built only by
 * {@see \Bitrix\Crm\V2\Internal\Service\Duplicate\FieldCatalog::checkRule()} — the one place this
 * question is answered for the whole tool.
 */
final readonly class RuleApplicability
{
	/**
	 * @param string[] $missingFieldIds fields the rule refers to that the type does not have, in rule order
	 * @param StrictnessViolation[] $strictnessViolations one entry per condition naming a field the type has, at a level the field does not allow, in rule order
	 */
	public function __construct(
		public array $missingFieldIds,
		public array $strictnessViolations,
	)
	{
	}

	public function isApplicable(): bool
	{
		return $this->missingFieldIds === [] && $this->strictnessViolations === [];
	}

	public function firstStrictnessViolation(): ?StrictnessViolation
	{
		return $this->strictnessViolations[0] ?? null;
	}

	/** @return string[] unique field ids from {@see $strictnessViolations}, in first-seen order */
	public function strictnessViolationFieldIds(): array
	{
		return array_values(array_unique(array_map(
			static fn(StrictnessViolation $violation): string => $violation->fieldId,
			$this->strictnessViolations,
		)));
	}
}

