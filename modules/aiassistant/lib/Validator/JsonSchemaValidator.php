<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Validator;

use Bitrix\AiAssistant\Exceptions\InvalidArgumentException;

class JsonSchemaValidator
{
	public function validate($data, array $schema, string $path = ''): void
	{
		if (isset($schema['enum']) && is_array($schema['enum']))
		{
			if (!in_array($data, $schema['enum'], true))
			{
				$allowedValues = json_encode($schema['enum'], JSON_UNESCAPED_SLASHES);
				throw new InvalidArgumentException(
					"$path must be one of: $allowedValues, got " . json_encode($data),
				);
			}
		}

		// Check type
		if (isset($schema['type']))
		{
			$this->validateType($data, $schema['type'], $path);
		}

		// Check required (only for objects)
		if (isset($schema['required']) && is_array($schema['required']))
		{
			if (!is_array($data) && !is_object($data))
			{
				throw new InvalidArgumentException("$path must be an object (required fields check)");
			}
			$objectData = $this->getObjectData($data);
			foreach ($schema['required'] as $field)
			{
				if (!isset($objectData[$field]))
				{
					throw new InvalidArgumentException($this->composePath($path, (string)$field) . " is required");
				}
			}
		}

		// Check properties (nested fields)
		if (isset($schema['properties']) && is_array($schema['properties']))
		{
			if (!is_array($data) && !is_object($data))
			{
				throw new InvalidArgumentException("$path must be an object (properties check)");
			}
			$objectData = $this->getObjectData($data);
			foreach ($schema['properties'] as $field => $fieldSchema)
			{
				if (array_key_exists($field, $objectData))
				{
					$this->validate($objectData[$field], $fieldSchema, $this->composePath($path, (string)$field));
				}
			}
		}

		// Check additionalProperties
		if (isset($schema['additionalProperties']) && $schema['additionalProperties'] === false)
		{
			if (!is_array($data) && !is_object($data))
			{
				throw new InvalidArgumentException("$path must be an object (additionalProperties check)");
			}
			$objectData = $this->getObjectData($data);
			$allowedFields = array_keys((array)$schema['properties'] ?? []);
			foreach ($objectData as $field => $value)
			{
				if (!in_array($field, $allowedFields))
				{
					throw new InvalidArgumentException( $this->composePath($path, (string)$field). " is not allowed");
				}
			}
		}

		// Array items validation
		if (isset($schema['items']) && is_array($data))
		{
			foreach ($data as $index => $item)
			{
				$this->validate($item, $schema['items'], $this->composePath($path, (string)$index));
			}
		}
	}

	private function validateType(mixed $value, mixed $type, string $path): void
	{
		$types = is_array($type) ? $type : [$type];
		if (count($types) < 1)
		{
			throw new InvalidArgumentException("$path schema type should not be empty array");
		}

		if ($this->isValueOneOfAllowedTypes($value, $types, $path))
		{
			return;
		}

		$message = is_array($type)
			? "$path must be one of types " . implode(', ', $types) . ". Got " . gettype($value)
			: "$path must be of type $type. Got " . gettype($value)
		;

		throw new InvalidArgumentException($message);
	}

	private function isValueOneOfAllowedTypes(mixed $value, array $types, string $path): bool
	{
		foreach ($types as $type)
		{
			if ($this->isValueAllowedType($value, $type, $path))
			{
				return true;
			}
		}

		return false;
	}

	private function isValueAllowedType(mixed $value, mixed $type, string $path): bool
	{
		return match ($type)
		{
			'string' => is_string($value),
			'number' => is_float($value) || is_int($value),
			'integer' => is_int($value),
			'boolean' => is_bool($value),
			'array' => is_array($value),
			'object' => is_array($value) || is_object($value),
			'null' => $value === null,
			default => throw new InvalidArgumentException("Unsupported type '$type' in schema at $path"),
		};
	}

	private function composePath(string $path, string $key): string
	{
		return $path === '' ? $key : "{$path}.{$key}";
	}

	private function getObjectData(array|object $data): array
	{
		return is_array($data) ? $data : get_object_vars($data);
	}
}
