<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\Activity\ActivityPropertyAccessors;
use Bitrix\Bizproc\Internal\Service\Activity\ActivityPropertyPassports;

final class TestFieldCatalog
{
	/** @var array<string, array{fields: list<array>, accessors: ActivityPropertyAccessors}> by the types */
	private array $entriesByType = [];
	/** @var array<string, list<array{name: string, title: string, property: array}>> by the types */
	private array $fieldsByType = [];

	private readonly \Closure $readPassports;

	/**
	 * @param \Closure(string, array, callable(mixed): array): array|null $readPassports
	 *        {@see ActivityPropertyPassports::read()}
	 */
	public function __construct(?\Closure $readPassports = null)
	{
		$this->readPassports = $readPassports ?? ActivityPropertyPassports::read(...);
	}

	/**
	 * Only the fields of a document field type are test data: a custom field, such as the buttons of a task that
	 * build its ports, has no literal check and stays as in the template. A field the activity cannot be given back
	 * from its form, {@see ActivityPropertyAccessors::isWritable()}, stays as in the template as well.
	 *
	 * @return list<array{name: string, title: string, property: array, value: mixed}> `value` is the value of the
	 *         field in the template as its settings show it, an expression included; null for an empty one
	 */
	public function fieldsOf(string $type, array $node, array $documentType): array
	{
		$key = self::keyOf($type, $documentType);
		$entry = $this->entryOf($type, $documentType);
		$this->fieldsByType[$key] ??= self::withBaseTypes($entry['fields'], $documentType);

		return array_map(
			static function (array $field) use ($entry, $node): array {
				$value = $entry['accessors']->formValueOf($field['name'], $node);

				return [...$field, 'value' => \CBPHelper::isEmptyValue($value) ? null : $value];
			},
			$this->fieldsByType[$key],
		);
	}

	/**
	 * @param array<string, mixed> $values the test values by the names of the fields
	 * @return array<string, mixed> the properties of the node the values are written to,
	 *         {@see ActivityPropertyAccessors::propertiesOf()}
	 */
	public function propertiesOf(string $type, array $node, array $documentType, array $values): array
	{
		return $this->entryOf($type, $documentType)['accessors']->propertiesOf($values, $node);
	}

	/** @return array{fields: list<array>, accessors: ActivityPropertyAccessors} */
	private function entryOf(string $type, array $documentType): array
	{
		$key = self::keyOf($type, $documentType);
		if (!isset($this->entriesByType[$key]))
		{
			$map = [];
			$fields = ($this->readPassports)(
				$type,
				$documentType,
				static function (mixed $candidate) use (&$map): array {
					$fields = self::readFields($candidate);
					$map = $fields === [] ? $map : $candidate;

					return $fields;
				},
			);
			$accessors = new ActivityPropertyAccessors($map);
			$this->entriesByType[$key] = [
				'fields' => array_values(array_filter(
					$fields,
					static fn(array $field): bool => $accessors->isWritable($field['name']),
				)),
				'accessors' => $accessors,
			];
		}

		return $this->entriesByType[$key];
	}

	private static function keyOf(string $type, array $documentType): string
	{
		return mb_strtolower($type) . '|' . implode('|', $documentType);
	}

	/**
	 * @param list<array{name: string, title: string, property: array}> $fields
	 * @return list<array{name: string, title: string, property: array}>
	 */
	private static function withBaseTypes(array $fields, array $documentType): array
	{
		$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		$typed = [];
		foreach ($fields as $field)
		{
			$fieldType = $documentService->getFieldTypeObject($documentType, $field['property']);
			if ($fieldType !== null)
			{
				$field['property']['BaseType'] = $fieldType->getBaseType();
				$typed[] = $field;
			}
		}

		return $typed;
	}

	private static function readFields(mixed $map): array
	{
		$map = is_array($map) ? $map : [];
		$fields = [];
		foreach ($map as $name => $property)
		{
			$propertyType = is_array($property) ? ($property['Type'] ?? null) : null;
			if (
				!is_string($name)
				|| !is_string($propertyType)
				|| $propertyType === ''
				|| self::isService($property, $map)
			)
			{
				continue;
			}

			$title = $property['Name'] ?? null;
			$fields[] = [
				'name' => $name,
				'title' => is_string($title) && $title !== '' ? $title : $name,
				'property' => FieldType::normalizeProperty(['Id' => $name, ...$property]),
			];
		}

		return $fields;
	}

	/**
	 * A field the settings of the node do not show: a hidden one, and one captioned by a key of the map, such as
	 * the flag of an encoded text. A field without a caption stays: its phrase may be missing in the language.
	 */
	private static function isService(array $property, array $map): bool
	{
		$title = $property['Name'] ?? null;

		return ($property['Hidden'] ?? null) === true
			|| ($property['Settings']['Hidden'] ?? null) === true
			|| (is_string($title) && $title !== '' && array_key_exists($title, $map))
		;
	}
}
