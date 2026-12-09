<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

use Bitrix\Bizproc\BaseType\Value;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Workflow\Template\SourceType;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Type;
use Closure;
use Throwable;

Loc::loadMessages(__FILE__);

final class EffectiveValueResolver
{
	private const FLAGS = [true, false, 'Y', 'N', 1, 0, '1', '0'];
	private const STATIC_TYPES = ['string', 'text', 'int', 'double', 'bool', 'select', 'date', 'datetime'];

	public function __construct(
		private readonly ?Closure $resolveSource = null,
		private readonly array $documentType = [],
	)
	{
	}

	public function resolve(array $descriptor, array $values, string $id, ?Closure $evaluate = null): Result
	{
		$sources = [];
		$result = new Result();
		$present = array_key_exists($id, $values);
		$hasDefault = self::hasDefaultValue($descriptor);
		$defaultKey = array_key_exists('ValueDefault', $descriptor) ? 'ValueDefault' : 'Default';
		$default = $hasDefault ? $descriptor[$defaultKey] : null;
		$source = $present ? 'present' : ($hasDefault ? 'default' : 'unset');
		$value = $present ? $values[$id] : $default;
		$isDynamic = $this->isDynamic($value, $sources);
		$result->setData([
			'value' => $value,
			'source' => $source,
			'isEmpty' => !$isDynamic && $this->isEmpty($value),
			'isDynamic' => $isDynamic,
		]);

		if (!$this->isDescriptorValid($descriptor))
		{
			return $this->withIssue($result, 'TemplateBlockType', 'TYPE', $id, $source);
		}

		try
		{
			if ($hasDefault && !$this->isCarrierValid($default, $descriptor, $sources))
			{
				return $this->withIssue($result, 'TemplateBlockType', 'DEFAULT', $id, 'default');
			}
			if (!$this->isCarrierValid($value, $descriptor, $sources))
			{
				$key = $isDynamic ? 'BINDING' : 'TYPE';

				return $this->withIssue($result, 'TemplateBlockType', $key, $id, $source);
			}
			if ($isDynamic && $evaluate !== null)
			{
				$value = $evaluate($value);
				$result->setData(array_merge($result->getData(), [
					'value' => $value,
					'isEmpty' => $this->isEmpty($value),
				]));
				if (!$this->isCarrierValid($value, $descriptor, $sources, false))
				{
					return $this->withIssue($result, 'TemplateBlockType', 'RESULT', $id, $source);
				}
			}
		}
		catch (Throwable)
		{
			return $this->withIssue($result, 'TemplateBlockType', $isDynamic ? 'BINDING' : 'TYPE', $id, $source);
		}

		if (
			\CBPHelper::getBool($descriptor['Required'] ?? false)
			&& (!$isDynamic || $evaluate !== null)
			&& $this->isEmpty($value)
		)
		{
			return $this->withIssue($result, 'TemplateBlockRequired', 'REQUIRED', $id, $source);
		}

		return $result;
	}

	// The check accepts a text as the property dialog reads it, e.g. 1,5 for a double; activities read what it stores.
	public function normalize(mixed $value, array $descriptor): mixed
	{
		if (!in_array($descriptor['Type'], [FieldType::BOOL, FieldType::INT, FieldType::DOUBLE], true))
		{
			return $value;
		}
		if (is_array($value))
		{
			$single = array_replace($descriptor, ['Multiple' => false]);

			return array_map(fn(mixed $item): mixed => $this->normalize($item, $single), $value);
		}
		if (!is_string($value) || $value === '')
		{
			return $value;
		}
		$errors = [];
		$normalized = $this->getFieldType($descriptor)
			?->extractValue(['Field' => 'value'], ['value' => $value], $errors)
		;

		return $errors === [] && $normalized !== null ? $normalized : $value;
	}

	// A document descriptor holds its document type in Default, see ManualStartDocumentTrait.
	private static function hasDefaultValue(array $descriptor): bool
	{
		return array_key_exists('ValueDefault', $descriptor)
			|| (array_key_exists('Default', $descriptor) && ($descriptor['Type'] ?? null) !== FieldType::DOCUMENT);
	}

	private function isDescriptorValid(array $descriptor): bool
	{
		if (!is_string($descriptor['Type'] ?? null) || $descriptor['Type'] === '')
		{
			return false;
		}
		if (
			!FieldType::isBaseType($descriptor['Type'])
			&& !in_array($descriptor['Type'], [FieldType::DOCUMENT, FieldType::CUSTOM], true)
		)
		{
			try
			{
				if ($this->documentType === [] || $this->getFieldType($descriptor) === null)
				{
					return false;
				}
			}
			catch (Throwable)
			{
				return false;
			}
		}
		foreach (['Multiple', 'Required'] as $flag)
		{
			if (array_key_exists($flag, $descriptor) && !in_array($descriptor[$flag], self::FLAGS, true))
			{
				return false;
			}
		}

		return $descriptor['Type'] !== FieldType::SELECT || is_array($descriptor['Options'] ?? null);
	}

	private function isCarrierValid(
		mixed $value,
		array $descriptor,
		array &$sources,
		bool $allowBindings = true,
	): bool
	{
		$expression = $allowBindings ? $this->getExpression($value, $sources) : null;
		if ($expression !== null)
		{
			return $this->isBindingValid($expression, $descriptor, $sources);
		}
		if (!$allowBindings && $descriptor['Type'] === FieldType::DOCUMENT && is_array($value) && $value !== [])
		{
			return $this->isComputedDocumentValid($value, $descriptor);
		}
		if (is_array($value) && !\CBPHelper::getBool($descriptor['Multiple'] ?? false))
		{
			return $value === [] || (array_is_list($value) && count($value) === 1
				&& !is_array($value[0]) && $this->isCarrierValid($value[0], $descriptor, $sources, $allowBindings));
		}
		if ($value === null || $value === '' || $value === [])
		{
			return true;
		}
		if ($allowBindings && is_string($value) && $this->isDynamic($value, $sources))
		{
			foreach (\CBPActivity::findExpressions($value) as $reference)
			{
				if (!$this->isBindingValid($reference, null, $sources))
				{
					return false;
				}
			}

			return preg_match(\CBPActivity::CalcPattern, $value) === 1
				|| (!\CBPHelper::getBool($descriptor['Multiple'] ?? false)
					&& in_array($descriptor['Type'], [FieldType::STRING, FieldType::TEXT], true));
		}
		if (is_array($value))
		{
			if (!\CBPHelper::getBool($descriptor['Multiple'] ?? false) || !array_is_list($value))
			{
				return false;
			}
			$single = array_replace($descriptor, ['Multiple' => false]);
			foreach ($value as $item)
			{
				if (is_array($item) || !$this->isCarrierValid($item, $single, $sources, $allowBindings))
				{
					return false;
				}
			}

			return true;
		}
		if (\CBPHelper::getBool($descriptor['Multiple'] ?? false))
		{
			return false;
		}
		if (!$allowBindings && !in_array($descriptor['Type'], self::STATIC_TYPES, true))
		{
			return $this->isComputedValueValid($value, $descriptor);
		}

		return $this->isStaticValueValid($value, $descriptor);
	}

	// A computed value of a type without a literal form is checked the way the type itself normalizes it.
	private function isComputedValueValid(mixed $value, array $descriptor): bool
	{
		if (!is_scalar($value) || ($this->documentType === [] && !FieldType::isBaseType($descriptor['Type'])))
		{
			return false;
		}
		$fieldType = $this->getFieldType($descriptor);
		if ($fieldType === null)
		{
			return false;
		}
		$fieldType->setValue($value);

		return $fieldType->getValue() !== null;
	}

	private function isComputedDocumentValid(array $value, array $descriptor): bool
	{
		// A document value is a complex document ID, so its own list is not a multiple carrier.
		$documents = \CBPHelper::getBool($descriptor['Multiple'] ?? false) ? $value : [$value];
		if (!array_is_list($documents))
		{
			return false;
		}
		foreach ($documents as $document)
		{
			if (!is_array($document) || \CBPHelper::normalizeComplexDocumentId($document) === null)
			{
				return false;
			}
		}

		return true;
	}

	private function isStaticValueValid(mixed $value, array $descriptor): bool
	{
		$type = $descriptor['Type'];
		if (!in_array($type, self::STATIC_TYPES, true))
		{
			return false;
		}
		if ($type === FieldType::BOOL && !is_bool($value) && !is_string($value))
		{
			return false;
		}
		if (in_array($type, [FieldType::INT, FieldType::DOUBLE], true))
		{
			if (!is_int($value) && !is_float($value) && !is_string($value))
			{
				return false;
			}
			if (is_float($value) && ($type === FieldType::INT || !is_finite($value)))
			{
				return false;
			}
			if ($type === FieldType::INT && is_string($value) && preg_match('/^-?[0-9]+$/D', $value) !== 1)
			{
				return false;
			}
			if (is_int($value) || is_float($value))
			{
				return true;
			}
		}
		if (in_array($type, [FieldType::STRING, FieldType::TEXT], true))
		{
			return is_string($value);
		}
		if ($type === FieldType::SELECT)
		{
			if ((!is_string($value) && !is_int($value)) || !array_key_exists($value, $descriptor['Options']))
			{
				return false;
			}
		}
		if (in_array($type, [FieldType::DATE, FieldType::DATETIME], true))
		{
			if ($value instanceof Type\Date || $value instanceof Value\Date)
			{
				if ($value instanceof Value\Date && $value->getTimestamp() === null)
				{
					return false;
				}
				$isDateTime = $value instanceof Type\DateTime || $value instanceof Value\DateTime;

				return ($type === FieldType::DATETIME) === $isDateTime;
			}
			if (!is_string($value))
			{
				return false;
			}
			if (Value\Date::isSerialized($value))
			{
				$date = $type === FieldType::DATE ? new Value\Date($value) : new Value\DateTime($value);

				return $date->getTimestamp() !== null;
			}
		}

		$fieldType = $this->getFieldType($descriptor);
		if ($fieldType === null)
		{
			return false;
		}
		$errors = [];
		$validated = $fieldType->extractValue(['Field' => 'value'], ['value' => $value], $errors);
		if ($type === FieldType::INT && is_string($value) && is_int($validated))
		{
			$digits = ltrim(ltrim($value, '-'), '0');
			$canonical = $digits === '' ? '0' : (str_starts_with($value, '-') ? '-' : '') . $digits;
			if ((string)$validated !== $canonical)
			{
				return false;
			}
		}

		return $errors === [] && $validated !== null && (!is_float($validated) || is_finite($validated));
	}

	private function getFieldType(array $descriptor): ?FieldType
	{
		if ($this->documentType !== [])
		{
			$documentService = \CBPRuntime::getRuntime()->getService('DocumentService');

			return $documentService->getFieldTypeObject($this->documentType, $descriptor);
		}

		return new FieldType($descriptor, [], FieldType::getBaseTypesMap()[$descriptor['Type']]);
	}

	private function isBindingValid(array $expression, ?array $descriptor, array &$sources): bool
	{
		if (preg_match('/^[a-z0-9_.]+$/iD', $expression['field']) !== 1)
		{
			return false;
		}
		$source = $this->getNativeSource($expression['object'], $expression['field']);
		$sourceDescriptor = $source !== null ? $this->lookupBindingSource($source, $sources) : null;
		if ($sourceDescriptor === true)
		{
			return true;
		}
		if (!is_array($sourceDescriptor) || !$this->isDescriptorValid($sourceDescriptor))
		{
			return false;
		}
		$modifiers = $expression['modifiers'];
		if (str_ends_with($expression['field'], '_printable') && !in_array('printable', $modifiers, true))
		{
			array_unshift($modifiers, 'printable');
		}
		$modifiers = array_slice($modifiers, 0, 2);
		$typesMap = $modifiers !== [] ? $this->getTypesMap() : [];
		$type = null;
		$format = null;
		foreach ($modifiers as $modifier)
		{
			$modifier = mb_strtolower($modifier);
			if (isset($typesMap[$modifier]))
			{
				$type ??= $modifier;
			}
			else
			{
				$format = $modifier;
			}
		}
		$formatFirst = $format !== null && array_search($format, $modifiers, true) === 0;
		// A conversion before the format switches the type class the engine formats by.
		$formatType = !$formatFirst && $type !== null ? $type : $sourceDescriptor['Type'];
		if ($format !== null && $format !== 'printable' && !$this->hasFormat($formatType, $format, $typesMap))
		{
			return false;
		}
		if ($format !== null && $formatFirst)
		{
			$sourceDescriptor = ['Type' => FieldType::STRING];
		}
		if ($type !== null && !($type === FieldType::STRING && $format === 'printable'))
		{
			if (
				($type === FieldType::SELECT && $sourceDescriptor['Type'] !== FieldType::SELECT)
				|| !$this->canConvert($sourceDescriptor['Type'], $type, $typesMap)
			)
			{
				return false;
			}
			if ($sourceDescriptor['Type'] !== $type)
			{
				unset($sourceDescriptor['Options']);
			}
			$sourceDescriptor['Type'] = $type;
		}
		if ($format !== null && !$formatFirst)
		{
			$sourceDescriptor = ['Type' => FieldType::STRING];
		}
		if ($descriptor === null)
		{
			return true;
		}
		if (
			$sourceDescriptor['Type'] !== $descriptor['Type']
			|| \CBPHelper::getBool($sourceDescriptor['Multiple'] ?? false)
				!== \CBPHelper::getBool($descriptor['Multiple'] ?? false)
		)
		{
			return false;
		}
		if ($descriptor['Type'] === FieldType::SELECT)
		{
			if (array_diff_key($sourceDescriptor['Options'], $descriptor['Options']) !== [])
			{
				return false;
			}
		}
		elseif (($sourceDescriptor['Options'] ?? null) !== ($descriptor['Options'] ?? null))
		{
			return false;
		}
		foreach (['Subtype', 'SubType', 'DocumentType'] as $key)
		{
			if (($sourceDescriptor[$key] ?? null) !== ($descriptor[$key] ?? null))
			{
				return false;
			}
		}

		return true;
	}

	private function getTypesMap(): array
	{
		if ($this->documentType !== [])
		{
			return \CBPRuntime::getRuntime()->getService('DocumentService')->getTypesMap($this->documentType);
		}

		return FieldType::getBaseTypesMap();
	}

	// The engine formats by the source type class and keeps the value as is for a format the class does not declare.
	private function hasFormat(string $type, string $format, array $typesMap): bool
	{
		$typeClass = $typesMap[mb_strtolower($type)] ?? null;

		return $typeClass !== null && class_exists($typeClass) && isset($typeClass::getFormats()[$format]['callable']);
	}

	// The engine keeps the source value as is when its type declares no conversion to the modifier type.
	private function canConvert(string $from, string $to, array $typesMap): bool
	{
		if ($from === $to)
		{
			return true;
		}
		$fromClass = $typesMap[mb_strtolower($from)] ?? null;
		$toClass = $typesMap[$to] ?? null;

		return ($fromClass !== null && in_array($to, $fromClass::getConversionMap()[0] ?? [], true))
			|| ($toClass !== null && in_array(mb_strtolower($from), $toClass::getConversionMap()[1] ?? [], true));
	}

	private function isDynamic(mixed $value, array &$sources): bool
	{
		if ($this->getExpression($value, $sources) !== null)
		{
			return true;
		}
		if (is_array($value))
		{
			foreach ($value as $item)
			{
				if ($this->isDynamic($item, $sources))
				{
					return true;
				}
			}

			return false;
		}

		return is_string($value) && (\CBPActivity::isExpression($value)
			|| \CBPActivity::findExpressions($value) !== []
			|| preg_match(\CBPActivity::CalcInlinePattern, $value) === 1);
	}

	private function getExpression(mixed $value, array &$sources): ?array
	{
		if (is_string($value))
		{
			return \CBPActivity::parseExpression($value);
		}
		if (
			!is_array($value) || !array_is_list($value) || count($value) !== 2
			|| !is_string($value[0]) || !is_string($value[1])
		)
		{
			return null;
		}
		$source = $this->getNativeSource($value[0], $value[1]);
		$isNativeObject = SourceType::isType($value[0]) || in_array($value[0], ['Template', 'Workflow', 'User'], true);
		if (!$isNativeObject)
		{
			$isNativeObject = $source !== null && $this->lookupSource($source, $sources) !== null;
		}

		return $isNativeObject ? ['object' => $value[0], 'field' => $value[1], 'modifiers' => []] : null;
	}

	private function getNativeSource(string $object, string $field): ?array
	{
		$source = SourceType::getObjectSourceType($object, $field);
		if ($source !== null && !str_ends_with($field, '_printable'))
		{
			$source[array_key_last($source)] = $field;
		}

		return $source;
	}

	/**
	 * True is an activity document field whose type only the document read at runtime gives.
	 * See ActivityRuntimePropertyGetter::getRuntimeActivityField().
	 */
	private function lookupBindingSource(array $source, array &$sources): array|bool|null
	{
		$descriptor = $this->lookupSource($source, $sources);
		if ($descriptor !== false || $source[0] !== SourceType::Activity || !str_contains($source[2], '.'))
		{
			return $descriptor;
		}
		[$base, $field] = explode('.', $source[2], 2);
		$descriptor = $this->lookupSource([$source[0], $source[1], $base], $sources);
		if (
			!is_array($descriptor)
			|| ($descriptor['Type'] ?? null) !== FieldType::DOCUMENT
			|| \CBPHelper::getBool($descriptor['Multiple'] ?? false)
		)
		{
			// The engine gives the value and type of the base property when it holds no single document.
			return is_array($descriptor) ? $descriptor : false;
		}
		$documentType = is_array($descriptor['Default'] ?? null)
			? \CBPHelper::normalizeComplexDocumentId($descriptor['Default'])
			: null;
		try
		{
			$fields = $documentType !== null
				? \CBPRuntime::getRuntime()->getService('DocumentService')->getDocumentFields($documentType)
				: null;
		}
		catch (Throwable)
		{
			$fields = null;
		}
		if (!is_array($fields) || $fields === [])
		{
			return true;
		}

		return is_array($fields[$field] ?? null) ? $fields[$field] : false;
	}

	private function lookupSource(array $source, array &$sources): array|false|null
	{
		$key = serialize($source);
		if (!array_key_exists($key, $sources))
		{
			try
			{
				$sources[$key] = $this->resolveSource !== null ? ($this->resolveSource)($source) : false;
				if ($sources[$key] !== null && !is_array($sources[$key]))
				{
					$sources[$key] = false;
				}
			}
			catch (Throwable)
			{
				$sources[$key] = false;
			}
		}

		return $sources[$key];
	}

	private function isEmpty(mixed $value): bool
	{
		if (!is_array($value))
		{
			return $value === null || $value === '';
		}
		foreach ($value as $item)
		{
			if (!$this->isEmpty($item))
			{
				return false;
			}
		}

		return true;
	}

	private function withIssue(Result $result, string $code, string $key, string $id, string $source): Result
	{
		$result->addError(new Error(
			Loc::getMessage('BIZPROC_TEMPLATE_BLOCK_VALUE_' . $key, ['#INPUT#' => $id]),
			$code,
			// No parameter here: the caller addresses the issue, an input value or an output source alike.
			[
				'portId' => $id,
				'source' => $source,
			],
		));

		return $result;
	}
}
