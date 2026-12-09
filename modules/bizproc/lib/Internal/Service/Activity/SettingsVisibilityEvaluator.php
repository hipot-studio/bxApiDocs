<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Activity;

final class SettingsVisibilityEvaluator
{
	private const MAX_SAFE_ID = 9007199254740991;

	public function evaluate(array $visibility, array $values): string
	{
		if (!$this->hasFields($visibility, ['Version', 'Inputs', 'When', 'History'], ['ValueKeys'])
			|| $visibility['Version'] !== 1 || !is_bool($visibility['History'])
			|| !is_array($visibility['Inputs']) || $visibility['Inputs'] === []
			|| count($visibility['Inputs']) > 32)
		{
			return 'unknown';
		}
		if (array_key_exists('ValueKeys', $visibility))
		{
			$keys = $visibility['ValueKeys'];
			if (!is_array($keys) || !array_is_list($keys) || $keys === [] || count($keys) > 32)
			{
				return 'unknown';
			}
			$seen = [];
			foreach ($keys as $key)
			{
				if (!$this->isKey($key) || isset($seen[$key]))
				{
					return 'unknown';
				}
				$seen[$key] = true;
			}
		}
		$normalized = [];
		foreach ($visibility['Inputs'] as $key => $input)
		{
			if (!$this->isKey($key) || !is_array($input)
				|| !$this->hasFields($input, ['Kind', 'FieldName'], ['Default', 'Allowed'])
				|| !in_array($input['Kind'], ['enum', 'id', 'string'], true)
				|| !is_string($input['FieldName']) || $input['FieldName'] === '')
			{
				return 'unknown';
			}
			if ($input['Kind'] === 'enum')
			{
				$allowed = $input['Allowed'] ?? null;
				if (!is_array($allowed) || !array_is_list($allowed) || $allowed === [])
				{
					return 'unknown';
				}
				$seen = [];
				foreach ($allowed as $value)
				{
					if (!is_string($value) || $this->isExpression($value) || in_array($value, $seen, true))
					{
						return 'unknown';
					}
					$seen[] = $value;
				}
			}
			elseif (array_key_exists('Allowed', $input))
			{
				return 'unknown';
			}
			if (array_key_exists('Default', $input) && $this->normalize($input['Default'], $input) === null)
			{
				return 'unknown';
			}
			$value = $values[$key] ?? ($input['Default'] ?? null);
			if ($value === null && $input['Kind'] !== 'id')
			{
				return 'unknown';
			}
			if ($value === null && !array_key_exists('Default', $input))
			{
				return 'unknown';
			}
			$normalized[$key] = $this->normalize($value, $input);
			if ($normalized[$key] === null)
			{
				return 'unknown';
			}
		}
		$nodes = 0;
		$result = $this->condition($visibility['When'], $visibility['Inputs'], $normalized, 1, $nodes);

		return $result === null ? 'unknown' : ($result ? 'visible' : 'hidden');
	}

	private function condition(mixed $when, array $inputs, array $values, int $depth, int &$nodes): ?bool
	{
		if (!is_array($when) || $depth > 8 || ++$nodes > 64)
		{
			return null;
		}
		foreach (['all', 'any'] as $group)
		{
			if (array_key_exists($group, $when))
			{
				if (!$this->hasFields($when, [$group]) || !is_array($when[$group])
					|| !array_is_list($when[$group]) || $when[$group] === [])
				{
					return null;
				}
				$results = [];
				foreach ($when[$group] as $child)
				{
					$result = $this->condition($child, $inputs, $values, $depth + 1, $nodes);
					if ($result === null)
					{
						return null;
					}
					$results[] = $result;
				}

				return $group === 'all' ? !in_array(false, $results, true) : in_array(true, $results, true);
			}
		}
		$property = $when['Property'] ?? null;
		$op = $when['Op'] ?? null;
		if (!$this->isKey($property) || !isset($inputs[$property]))
		{
			return null;
		}
		$input = $inputs[$property];
		if ($op === 'selected')
		{
			return $this->hasFields($when, ['Property', 'Op']) && $input['Kind'] !== 'enum'
				? $values[$property] !== '' : null;
		}
		if ($op === 'eq' && $this->hasFields($when, ['Property', 'Op', 'Value']))
		{
			$expected = $this->normalize($when['Value'], $input);

			return $expected === null ? null : $values[$property] === $expected;
		}
		if ($op !== 'in' || !$this->hasFields($when, ['Property', 'Op', 'Values'])
			|| !is_array($when['Values']) || !array_is_list($when['Values']) || $when['Values'] === [])
		{
			return null;
		}
		$expectedValues = [];
		foreach ($when['Values'] as $value)
		{
			$expected = $this->normalize($value, $input);
			if ($expected === null)
			{
				return null;
			}
			$expectedValues[] = $expected;
		}

		return in_array($values[$property], $expectedValues, true);
	}

	private function normalize(mixed $value, array $input): ?string
	{
		if (is_string($value) && $this->isExpression($value))
		{
			return null;
		}
		if ($input['Kind'] === 'enum')
		{
			return is_string($value) && in_array($value, $input['Allowed'], true) ? $value : null;
		}
		if ($input['Kind'] === 'string')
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

	private function isExpression(string $value): bool
	{
		return str_starts_with($value, '{=') || str_starts_with($value, '{{');
	}

	private function isKey(mixed $key): bool
	{
		return is_string($key) && $key !== '' && !str_contains($key, '.') && !str_contains($key, '/')
			&& !in_array($key, ['__proto__', 'constructor', 'prototype'], true);
	}

	private function hasFields(array $value, array $required, array $optional = []): bool
	{
		return array_diff($required, array_keys($value)) === []
			&& array_diff(array_keys($value), array_merge($required, $optional)) === [];
	}
}
