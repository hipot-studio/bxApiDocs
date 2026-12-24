<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * The `Visibility` declaration of an activity setting: when the setting is shown, depending on other settings.
 */
final readonly class SettingVisibility
{
	/**
	 * @param array<string, SettingInput> $inputs
	 * @param string[]|null $valueKeys Keys of the stored values the setting owns, when they differ from its own key.
	 * @param SettingHiddenValuePolicy $onHidden What the save does with the value while the setting is hidden.
	 */
	private function __construct(
		public array $inputs,
		public SettingCondition $when,
		public ?array $valueKeys,
		public SettingHiddenValuePolicy $onHidden,
	) {}

	/**
	 * Builds the declaration `{Inputs, When, ValueKeys?, OnHidden?}`; other keys are ignored.
	 * A missing `OnHidden` clears the hidden value; any value but `clear` keeps it, so no data is lost.
	 *
	 * @param array $visibility
	 * @return self|null Null when the declaration cannot be built.
	 */
	public static function fromArray(array $visibility): ?self
	{
		$inputs = SettingInput::fromInputs($visibility['Inputs'] ?? null);
		$when = $visibility['When'] ?? null;
		$valueKeys = $visibility['ValueKeys'] ?? null;
		if (
			$inputs === null
			|| !is_array($when)
			|| (array_key_exists('ValueKeys', $visibility) && !self::isKeyList($valueKeys))
		)
		{
			return null;
		}

		$condition = SettingCondition::fromArray($when, $inputs);

		if ($condition === null)
		{
			return null;
		}

		$onHidden = !array_key_exists('OnHidden', $visibility)
			|| $visibility['OnHidden'] === SettingHiddenValuePolicy::Clear->value
			? SettingHiddenValuePolicy::Clear
			: SettingHiddenValuePolicy::Preserve
		;

		return new self($inputs, $condition, $valueKeys, $onHidden);
	}

	private static function isKeyList(mixed $keys): bool
	{
		if (!is_array($keys))
		{
			return false;
		}

		foreach ($keys as $key)
		{
			if (!is_string($key))
			{
				return false;
			}
		}

		return true;
	}
}
