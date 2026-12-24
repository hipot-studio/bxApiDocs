<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * The `RequiredWhen` declaration of an activity setting: the setting is required while the condition is met.
 */
final readonly class SettingRequiredWhen
{
	/**
	 * @param array<string, SettingInput> $inputs
	 */
	private function __construct(
		public array $inputs,
		public SettingCondition $when,
	) {}

	/**
	 * Builds the declaration `{Inputs, When}`; other keys are ignored.
	 *
	 * @param array $requiredWhen
	 * @return self|null Null when the declaration cannot be built.
	 */
	public static function fromArray(array $requiredWhen): ?self
	{
		$inputs = SettingInput::fromInputs($requiredWhen['Inputs'] ?? null);
		$when = $requiredWhen['When'] ?? null;
		if ($inputs === null || !is_array($when))
		{
			return null;
		}

		$condition = SettingCondition::fromArray($when, $inputs);

		return $condition === null ? null : new self($inputs, $condition);
	}
}
