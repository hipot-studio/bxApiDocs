<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Activity;

use Bitrix\Bizproc\Internal\Entity\Activity\SettingCondition;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingConditionOperator;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingDepends;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingInput;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingInputKind;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingRequiredWhen;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingVisibility;
use Bitrix\Bizproc\Internal\Entity\Activity\SettingVisibilityState;

final class SettingsVisibilityEvaluator
{
	private const MAX_SAFE_ID = 9007199254740991;

	/**
	 * The state is unknown while any input is held by an expression ({@see SettingInput::holdsExpression()}).
	 *
	 * @param array $values Values of the inputs, keyed by the keys of `Inputs`.
	 */
	public function evaluate(
		SettingVisibility|SettingDepends|SettingRequiredWhen $declaration,
		array $values,
	): SettingVisibilityState
	{
		$normalized = [];
		foreach ($declaration->inputs as $key => $input)
		{
			$value = $values[$key] ?? $input->default;
			if (SettingInput::holdsExpression($value))
			{
				return SettingVisibilityState::Unknown;
			}
			if ($value === null && ($input->kind !== SettingInputKind::Id || !$input->hasDefault))
			{
				return SettingVisibilityState::Unknown;
			}
			$normalized[$key] = $this->normalizeInput($value, $input);
			if ($normalized[$key] === null)
			{
				return SettingVisibilityState::Unknown;
			}
		}

		return match ($this->condition($declaration->when, $declaration->inputs, $normalized))
		{
			null => SettingVisibilityState::Unknown,
			true => SettingVisibilityState::Visible,
			false => SettingVisibilityState::Hidden,
		};
	}

	/**
	 * @param array<string, SettingInput> $inputs
	 * @param array<string, string|string[]> $values Normalized values of the inputs: a scalar or a list.
	 */
	private function condition(SettingCondition $when, array $inputs, array $values): ?bool
	{
		if ($when->operator === SettingConditionOperator::All || $when->operator === SettingConditionOperator::Any)
		{
			$results = [];
			foreach ($when->children as $child)
			{
				$result = $this->condition($child, $inputs, $values);
				if ($result === null)
				{
					return null;
				}
				$results[] = $result;
			}

			return $when->operator === SettingConditionOperator::All
				? !in_array(false, $results, true)
				: in_array(true, $results, true)
			;
		}

		$actual = $values[$when->property];
		if ($when->operator === SettingConditionOperator::Selected)
		{
			return $actual !== '' && $actual !== [];
		}
		if ($when->operator === SettingConditionOperator::Contains)
		{
			$expected = $this->normalize($when->values[0], $inputs[$when->property]);
			if ($expected === null || $expected === '')
			{
				return null;
			}

			return in_array($expected, is_array($actual) ? $actual : [$actual], true);
		}
		if (is_array($actual))
		{
			return null;
		}

		$expectedValues = [];
		foreach ($when->values as $value)
		{
			$expected = $this->normalize($value, $inputs[$when->property]);
			if ($expected === null)
			{
				return null;
			}
			$expectedValues[] = $expected;
		}

		return in_array($actual, $expectedValues, true);
	}

	/**
	 * Normalizes the value of an input: a scalar to a string, a list to a list of non-empty strings.
	 *
	 * @return string|string[]|null Null when the value or any of its items cannot be normalized.
	 */
	private function normalizeInput(mixed $value, SettingInput $input): string|array|null
	{
		if (!is_array($value))
		{
			return $this->normalize($value, $input);
		}
		if (!array_is_list($value))
		{
			return null;
		}

		$items = [];
		foreach ($value as $item)
		{
			if ($item === null || $item === '')
			{
				continue;
			}
			$normalized = $this->normalize($item, $input);
			if ($normalized === null)
			{
				return null;
			}
			if ($normalized !== '')
			{
				$items[] = $normalized;
			}
		}

		return $items;
	}

	private function normalize(mixed $value, SettingInput $input): ?string
	{
		if ($input->kind === SettingInputKind::Enum)
		{
			return is_string($value) && in_array($value, $input->allowed, true) ? $value : null;
		}
		if ($input->kind === SettingInputKind::String)
		{
			return is_string($value) ? $value : null;
		}
		if ($value === null || $value === '')
		{
			return '';
		}
		if (is_int($value) || is_float($value))
		{
			if (!is_finite((float)$value) || $value < 0 || $value > self::MAX_SAFE_ID || floor($value) !== (float)$value)
			{
				return null;
			}
			$value = (string)(int)$value;
		}
		if (!is_string($value) || preg_match('/^[0-9]+$/D', $value) !== 1)
		{
			return null;
		}

		return ltrim($value, '0');
	}
}
