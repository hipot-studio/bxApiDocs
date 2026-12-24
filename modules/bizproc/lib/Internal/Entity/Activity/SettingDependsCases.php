<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * The `Depends` declaration with `Cases`: the first case whose condition is met gives the caption and options.
 * Each case is built as {@see SettingDepends} over the shared `Inputs`.
 */
final readonly class SettingDependsCases
{
	/**
	 * @param array<string, SettingInput> $inputs
	 * @param list<SettingDepends> $cases Cases sharing the `OnInvalid` of the declaration.
	 */
	private function __construct(
		public array $inputs,
		public array $cases,
		public SettingInvalidValuePolicy $onInvalid,
	) {}

	/**
	 * Builds the declaration `{Inputs, OnInvalid?, Cases: [{When, Name?, Options?, Default?}, ...]}`; inputs,
	 * `OnInvalid` and other keys of a case are ignored.
	 *
	 * @param array $depends
	 * @return self|null Null when the declaration cannot be built or holds `When`, which is the single form.
	 */
	public static function fromArray(array $depends): ?self
	{
		if (
			array_key_exists('When', $depends)
			|| array_key_exists('Name', $depends)
			|| array_key_exists('Options', $depends)
		)
		{
			return null;
		}

		$inputs = SettingInput::fromInputs($depends['Inputs'] ?? null);
		$cases = $depends['Cases'] ?? null;
		if ($inputs === null || !is_array($cases) || !$cases || !array_is_list($cases))
		{
			return null;
		}

		$onInvalid = SettingInvalidValuePolicy::fromDeclaration($depends['OnInvalid'] ?? null);
		$shared = ['Inputs' => $depends['Inputs'], 'OnInvalid' => $onInvalid->value];
		$result = [];
		foreach ($cases as $case)
		{
			$built = is_array($case) ? SettingDepends::fromArray($shared + $case) : null;
			if ($built === null)
			{
				return null;
			}
			$result[] = $built;
		}

		return new self($inputs, $result, $onInvalid);
	}
}
