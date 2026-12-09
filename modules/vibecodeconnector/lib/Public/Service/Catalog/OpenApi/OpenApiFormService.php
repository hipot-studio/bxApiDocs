<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Service\Catalog\OpenApi;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Helper\JsonHelper;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Context;
use Bitrix\Main\Web\Json;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\Event\JsonSchemaDataValidator;
use Bitrix\Vibecodeconnector\Internal\Service\Catalog\OpenApi\OpenApiValueConverter;

final class OpenApiFormService
{
	private const FIELD_NAME_PATTERN = '/^[A-Za-z0-9_]+$/D';
	private const INPUT_FIELD_NAME_PREFIX = 'vcc_input_';
	private const YES_NO_OF_STORED = ['true' => 'Y', 'false' => 'N', '1' => 'Y', '0' => 'N'];
	private const USER_CODE_PREFIX = 'user_';

	public function __construct(
		private readonly OpenApiValueConverter $converter = new OpenApiValueConverter(),
		private readonly JsonSchemaDataValidator $schemaValidator = new JsonSchemaDataValidator(),
	)
	{
	}

	public function decodeSchema(string $rawSchema): ?array
	{
		try
		{
			$schema = Json::decode($rawSchema);
		}
		catch (ArgumentException)
		{
			return null;
		}

		return is_array($schema) ? $schema : null;
	}

	public function buildSchemaFields(array $schema, string $prefix = ''): array
	{
		if (!is_array($schema['properties'] ?? null))
		{
			return [];
		}

		$fields = [];
		$jsonSchema = Json::encode($this->dropUnnamedProperties($schema));
		foreach (JsonHelper::buildJsonPath($jsonSchema) ?? [] as $path => $field)
		{
			$field['Id'] = $prefix . $path;
			$fields[$field['Id']] = $field;
		}

		return $fields;
	}

	private function dropUnnamedProperties(array $schema): array
	{
		if (!is_array($schema['properties'] ?? null))
		{
			return $schema;
		}

		$properties = [];
		foreach ($schema['properties'] as $name => $property)
		{
			if (preg_match(self::FIELD_NAME_PATTERN, (string)$name))
			{
				$properties[$name] = is_array($property) ? $this->dropUnnamedProperties($property) : $property;
			}
		}
		$schema['properties'] = $properties;

		return $schema;
	}

	public function buildInputFields(array $parametersSchema): array
	{
		$properties = $parametersSchema['properties'] ?? null;
		if (!is_array($properties))
		{
			return [];
		}

		$language = Context::getCurrent()->getLanguage();
		$fields = [];
		foreach (array_filter($properties, 'is_array') as $name => $property)
		{
			$caption = $property['x-vibe-titles'][$language] ?? null;
			if (!is_string($caption))
			{
				$caption = is_string($property['title'] ?? null) ? $property['title'] : (string)$name;
			}
			$field = [
				'FieldName' => self::INPUT_FIELD_NAME_PREFIX . count($fields),
				'Name' => $caption,
				'Type' => $this->getInputFieldType($property),
				'AllowSelection' => true,
			];
			if ($field['Type'] === FieldType::SELECT)
			{
				$field['Options'] = $this->getOptions($property);
			}
			elseif ($field['Type'] === FieldType::USER && $this->converter->getType($property) === 'array')
			{
				$field['Multiple'] = true;
			}
			$fields[] = ['name' => (string)$name, 'property' => $field];
		}

		return $fields;
	}

	public function prepareInputForDisplay(array $parametersSchema, array $input): array
	{
		$dates = $this->converter->fromResponse($parametersSchema, $input);
		foreach ($this->buildInputFields($parametersSchema) as ['name' => $name, 'property' => $property])
		{
			$value = $input[$name] ?? null;
			if ($property['Type'] === FieldType::BOOL)
			{
				$stored = is_bool($value) ? ($value ? 'true' : 'false') : $value;
				if (is_string($stored) || is_int($stored))
				{
					$input[$name] = self::YES_NO_OF_STORED[$stored] ?? $value;
				}
			}
			elseif (is_string($value) && in_array($property['Type'], [FieldType::DATE, FieldType::DATETIME], true))
			{
				$input[$name] = isset($dates[$name]) ? $dates[$name] . ' [0]' : $value;
			}
			elseif ($property['Type'] === FieldType::USER && $value !== null)
			{
				$input[$name] = $this->prepareUserForDisplay($value);
			}
		}

		return $input;
	}

	public function convertResponse(array $responseSchema, mixed $body): array
	{
		return $this->converter->fromResponse($responseSchema, $body);
	}

	public function findUnsupportedSchemaKeywords(array $schema): array
	{
		return $this->schemaValidator->findUnsupportedKeywords($schema);
	}

	public function hasValidRequiredLists(array $schema): bool
	{
		return $this->schemaValidator->hasValidRequiredLists($schema);
	}

	public function matchesEventSchema(mixed $data, array $schema): bool
	{
		return $this->schemaValidator->isValid($data, $schema);
	}

	private function getInputFieldType(array $property): string
	{
		$type = $this->converter->getType($property);
		if ($this->getOptions($property) !== null)
		{
			return FieldType::SELECT;
		}

		return match ($type)
		{
			'string' => match ($property['format'] ?? null)
			{
				'date' => FieldType::DATE,
				'date-time' => FieldType::DATETIME,
				default => FieldType::STRING,
			},
			'integer' => $this->converter->isUser($property) ? FieldType::USER : FieldType::INT,
			'number' => FieldType::DOUBLE,
			'boolean' => FieldType::BOOL,
			'array' => is_array($property['items'] ?? null) && $this->converter->isUser($property['items'])
				? FieldType::USER
				: FieldType::TEXT,
			default => FieldType::TEXT,
		};
	}

	private function getOptions(array $property): ?array
	{
		$type = $this->converter->getType($property);
		if (is_array($property['enum'] ?? null) && ($type === 'string' || $type === 'integer'))
		{
			$values = array_filter($property['enum'], static fn(mixed $value) => is_string($value) || is_int($value));

			return $values ? array_combine($values, $values) : null;
		}

		if (!is_array($property['oneOf'] ?? null) || $type !== 'string' || !$property['oneOf'])
		{
			return null;
		}

		$options = [];
		foreach ($property['oneOf'] as $variant)
		{
			$value = is_array($variant) ? ($variant['const'] ?? null) : null;
			if (!is_string($value))
			{
				return null;
			}
			$options[$value] = is_string($variant['title'] ?? null) ? $variant['title'] : $value;
		}

		return $options;
	}

	private function prepareUserForDisplay(mixed $value): mixed
	{
		if (is_string($value) && str_starts_with($value, '['))
		{
			try
			{
				$value = Json::decode($value);
			}
			catch (ArgumentException)
			{
				return $value;
			}
		}

		if (is_array($value))
		{
			return array_is_list($value) ? array_map($this->prepareUserCodeForDisplay(...), $value) : $value;
		}

		return $this->prepareUserCodeForDisplay($value);
	}

	private function prepareUserCodeForDisplay(mixed $value): mixed
	{
		$isNumber = is_int($value) || (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1);

		return $isNumber ? self::USER_CODE_PREFIX . $value : $value;
	}
}
