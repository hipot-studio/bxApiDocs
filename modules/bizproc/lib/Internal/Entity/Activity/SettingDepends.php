<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * The `Depends` declaration of an activity setting: the caption and options it offers while the condition is met.
 */
final readonly class SettingDepends
{
	/**
	 * @param array<string, SettingInput> $inputs
	 * @param array|null $options Options offered while the condition is met; null keeps the options of the setting.
	 * @param string|null $name Caption shown while the condition is met.
	 * @param bool $hasDefault Whether the declaration holds `Default`, even a null one.
	 * @param mixed $default Value the `default` policy sets while the condition is met.
	 */
	private function __construct(
		public array $inputs,
		public SettingCondition $when,
		public ?array $options,
		public ?string $name,
		public SettingInvalidValuePolicy $onInvalid,
		public bool $hasDefault,
		public mixed $default,
	) {}

	/**
	 * Builds the declaration `{Inputs, When, Options?, Name?, Default?, OnInvalid?}`; other keys are ignored.
	 * `Default` is kept as it came: whether it fits the options is decided by the save.
	 *
	 * @param array $depends
	 * @return self|null Null when the declaration cannot be built.
	 */
	public static function fromArray(array $depends): ?self
	{
		$inputs = SettingInput::fromInputs($depends['Inputs'] ?? null);
		$when = $depends['When'] ?? null;
		$options = $depends['Options'] ?? null;
		$name = $depends['Name'] ?? null;
		if (
			$inputs === null
			|| !is_array($when)
			|| (array_key_exists('Options', $depends) && !is_array($options))
			|| (array_key_exists('Name', $depends) && (!is_string($name) || $name === ''))
		)
		{
			return null;
		}

		$condition = SettingCondition::fromArray($when, $inputs);

		if ($condition === null)
		{
			return null;
		}

		return new self(
			$inputs,
			$condition,
			$options,
			$name,
			SettingInvalidValuePolicy::fromDeclaration($depends['OnInvalid'] ?? null),
			array_key_exists('Default', $depends),
			$depends['Default'] ?? null,
		);
	}
}
