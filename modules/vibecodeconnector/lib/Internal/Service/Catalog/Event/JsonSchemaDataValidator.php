<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Event;

final class JsonSchemaDataValidator
{
	private const SUPPORTED_KEYWORDS = ['type', 'properties', 'required', 'items', 'enum', 'title', 'description'];

	public function isValid(mixed $data, array $schema): bool
	{
		if (isset($schema['type']) && !$this->matchesType($data, $schema['type']))
		{
			return false;
		}

		$enum = $schema['enum'] ?? null;
		if (is_array($enum) && !array_filter($enum, fn($value) => $this->isSameJsonValue($data, $value)))
		{
			return false;
		}

		if ($this->isObject($data))
		{
			return $this->hasRequiredFields($data, $schema) && $this->arePropertiesValid($data, $schema);
		}

		if (is_array($data) && is_array($schema['items'] ?? null))
		{
			foreach ($data as $item)
			{
				if (!$this->isValid($item, $schema['items']))
				{
					return false;
				}
			}
		}

		return true;
	}

	public function findUnsupportedKeywords(array $schema): array
	{
		$unsupported = array_diff(array_map('strval', array_keys($schema)), self::SUPPORTED_KEYWORDS);

		$subSchemas = is_array($schema['properties'] ?? null) ? array_values($schema['properties']) : [];
		$subSchemas[] = $schema['items'] ?? null;
		foreach ($subSchemas as $subSchema)
		{
			if (is_array($subSchema))
			{
				$unsupported = [...$unsupported, ...$this->findUnsupportedKeywords($subSchema)];
			}
		}

		return array_values(array_unique($unsupported));
	}

	public function hasValidRequiredLists(array $schema): bool
	{
		$required = $schema['required'] ?? [];
		if (
			!is_array($required)
			|| !array_is_list($required)
			|| array_filter($required, static fn($name) => !is_string($name))
		)
		{
			return false;
		}

		$subSchemas = is_array($schema['properties'] ?? null) ? array_values($schema['properties']) : [];
		$subSchemas[] = $schema['items'] ?? null;
		foreach ($subSchemas as $subSchema)
		{
			if (is_array($subSchema) && !$this->hasValidRequiredLists($subSchema))
			{
				return false;
			}
		}

		return true;
	}

	private function matchesType(mixed $data, mixed $type): bool
	{
		foreach ((array)$type as $typeName)
		{
			$matches = match ($typeName)
			{
				'object' => $this->isObject($data),
				'array' => is_array($data) && array_is_list($data),
				'string' => is_string($data),
				'integer' => is_int($data) || (is_float($data) && floor($data) === $data),
				'number' => is_int($data) || is_float($data),
				'boolean' => is_bool($data),
				'null' => $data === null,
				default => false,
			};

			if ($matches)
			{
				return true;
			}
		}

		return false;
	}

	private function isSameJsonValue(mixed $left, mixed $right): bool
	{
		if (is_array($left) && is_array($right))
		{
			if (count($left) !== count($right) || array_is_list($left) !== array_is_list($right))
			{
				return false;
			}

			foreach ($left as $key => $value)
			{
				if (!array_key_exists($key, $right) || !$this->isSameJsonValue($value, $right[$key]))
				{
					return false;
				}
			}

			return true;
		}

		if ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right)))
		{
			return $left == $right;
		}

		return $left === $right;
	}

	private function isObject(mixed $data): bool
	{
		return is_array($data) && ($data === [] || !array_is_list($data));
	}

	private function hasRequiredFields(array $data, array $schema): bool
	{
		$required = is_array($schema['required'] ?? null) ? array_filter($schema['required'], 'is_string') : [];
		foreach ($required as $name)
		{
			if (!array_key_exists($name, $data))
			{
				return false;
			}
		}

		return true;
	}

	private function arePropertiesValid(array $data, array $schema): bool
	{
		foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $name => $propertySchema)
		{
			if (
				array_key_exists($name, $data)
				&& is_array($propertySchema)
				&& !$this->isValid($data[$name], $propertySchema)
			)
			{
				return false;
			}
		}

		return true;
	}
}
