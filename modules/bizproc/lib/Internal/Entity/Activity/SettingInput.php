<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * An input of a visibility or depends declaration: the setting whose value the condition reads.
 */
final readonly class SettingInput
{
	private function __construct(
		public SettingInputKind $kind,
		public string $fieldName,
		public bool $hasDefault,
		public mixed $default,
		public array $allowed,
	) {}

	/**
	 * Builds the inputs of a declaration keyed as in `Inputs`.
	 *
	 * @param mixed $inputs The `Inputs` value of the declaration.
	 * @return array<string, self>|null Null when any input cannot be built.
	 */
	public static function fromInputs(mixed $inputs): ?array
	{
		if (!is_array($inputs))
		{
			return null;
		}

		$result = [];
		foreach ($inputs as $key => $input)
		{
			$result[$key] = is_array($input) ? self::fromArray($input) : null;
			if ($result[$key] === null)
			{
				return null;
			}
		}

		return $result;
	}

	/**
	 * Whether a value of an input is held by an expression of the activity: the value itself or any item of its list,
	 * as {@see \CBPActivity::isExpression()} tells it. The state such a value gives is unknown.
	 */
	public static function holdsExpression(mixed $value): bool
	{
		foreach (is_array($value) ? $value : [$value] as $item)
		{
			if (\CBPActivity::isExpression($item))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the empty string is a value of the input: an enum takes it only when `Allowed` lists it, an input
	 * without `Allowed` always takes it.
	 */
	public function allowsEmptyString(): bool
	{
		return $this->kind !== SettingInputKind::Enum || in_array('', $this->allowed, true);
	}

	/**
	 * The value of the input as the evaluator takes it: an empty string the enum does not allow is no value,
	 * so the evaluator falls back to `Default`.
	 */
	public function readValue(mixed $value): mixed
	{
		if ($value === '' && !$this->allowsEmptyString())
		{
			return null;
		}

		return $value;
	}

	/**
	 * Builds an input from its declaration `{Kind, FieldName, Default?, Allowed?}`.
	 *
	 * @param array $input
	 * @return self|null Null when the input cannot be built.
	 */
	public static function fromArray(array $input): ?self
	{
		$kind = is_string($input['Kind'] ?? null) ? SettingInputKind::tryFrom($input['Kind']) : null;
		$fieldName = $input['FieldName'] ?? null;
		$allowed = $input['Allowed'] ?? null;
		if ($kind === null || !is_string($fieldName) || ($kind === SettingInputKind::Enum && !is_array($allowed)))
		{
			return null;
		}

		return new self(
			$kind,
			$fieldName,
			array_key_exists('Default', $input),
			$input['Default'] ?? null,
			$kind === SettingInputKind::Enum ? $allowed : [],
		);
	}
}
