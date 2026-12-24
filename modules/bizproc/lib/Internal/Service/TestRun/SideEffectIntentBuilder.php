<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\DocumentField\FieldValueFormatter;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Json;

/**
 * What a node of a protected test run would have done: the targets of its SIDE_EFFECT declaration and the fields of
 * its properties map, computed on the live activity as the system, under the rule of {@see IntentSanitizer}.
 * A map field with 'Sensitive' => true is listed only as set when filled, its value is never formatted.
 */
final class SideEffectIntentBuilder
{
	private const PRINTABLE_BASE_TYPES = [
		FieldType::STRING, FieldType::TEXT, FieldType::INT, FieldType::DOUBLE, FieldType::BOOL, FieldType::SELECT,
		FieldType::DATE, FieldType::DATETIME, FieldType::USER, FieldType::FILE,
	];
	private const MAP_TYPES = [FieldType::JSON, FieldType::CUSTOM];
	private const JSON_OPTIONS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
	private const USER_CODE = '/^(user_\d+|group_[a-z0-9_]+)$/i';
	private const PHONE = '/^\+?[\d\s().-]{7,}$/';
	private const URL = '#^[a-z][a-z0-9+.-]*://\S+$#i';
	private const CODE_ID = '/^([A-Z][A-Z0-9]*_)?\d+$/';

	private readonly \Closure $describeNode;

	public function __construct(
		?\Closure $describeNode = null,
		private readonly SafetyPolicy $safetyPolicy = new SafetyPolicy(),
	)
	{
		$this->describeNode = $describeNode
			?? static fn(string $code): ?array => \CBPRuntime::getRuntime()->getActivityDescription($code);
	}

	public function build(\CBPActivity $activity): ?array
	{
		try
		{
			$description = ($this->describeNode)($activity->getType()) ?? [];
			$declaration = $description['SIDE_EFFECT'] ?? null;
			$targets = is_array($declaration) && $this->safetyPolicy->isValidDeclaration($declaration)
				? $declaration['targets']
				: [];
			$documentType = $activity->getDocumentType();

			return IntentSanitizer::sanitize([
				'targets' => $this->targetsOf($activity, $targets, $documentType),
				'fields' => $this->fieldsOf($activity, $targets, $description, $documentType),
			]);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function targetsOf(\CBPActivity $activity, array $targets, array $documentType): array
	{
		$result = [];
		foreach ($targets as $target)
		{
			if (!isset($target['sameAs']))
			{
				$result[] = ['id' => $target['id']] + $this->targetValueOf($activity, $target, $documentType);
			}
		}

		return $result;
	}

	private function targetValueOf(\CBPActivity $activity, array $target, array $documentType): array
	{
		try
		{
			$name = $target['path'][0];
			$raw = $this->safetyPolicy->valueAt([$name => $activity->getRawPropertyValue($name)], $target['path']);
			$value = $this->parsedValueOf($activity, $raw);
			if (\CBPHelper::isEmptyValue($value))
			{
				return ['class' => \CBPHelper::isEmptyValue($raw) ? 'empty' : 'not_computed', 'values' => []];
			}

			$values = $this->scalarsOf($value);
			if (($target['valueType'] ?? null) === 'users' || $this->allMatch($values, self::USER_CODE))
			{
				return $this->itemOf(
					'users',
					$values,
					static fn(mixed $user): string => (string)\CBPHelper::usersArrayToString(
						[$user],
						null,
						$documentType,
					),
				);
			}

			$contacts = count($values) === 1 && is_string($values[0])
				? preg_split('/\s*[,;]\s*/', trim($values[0]))
				: $values;
			if ($this->isContactList($contacts))
			{
				return $this->itemOf('contact', $contacts, $this->textOf(...));
			}

			$classes = array_unique(array_map($this->classOf(...), $values));

			return $this->itemOf(count($classes) === 1 ? $classes[0] : 'text', $values, $this->textOf(...));
		}
		catch (\Throwable)
		{
			return ['class' => 'not_computed', 'values' => []];
		}
	}

	private function fieldsOf(\CBPActivity $activity, array $targets, array $description, array $documentType): array
	{
		$skipped = array_merge(
			array_column(array_column($targets, 'path'), 0),
			array_keys(is_array($description['RETURN'] ?? null) ? $description['RETURN'] : []),
		);
		$targetFields = array_column($targets, 'field');
		$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		$labels = [];
		$fields = [];
		foreach ($this->propertiesMapOf($activity, $documentType) as $name => $property)
		{
			$label = is_array($property) ? ($property['Name'] ?? null) : null;
			if (
				!is_string($label)
				|| ($property['Hidden'] ?? false) === true
				|| isset($labels[$label])
				|| in_array((string)$name, $skipped, true)
				|| in_array($property['FieldName'] ?? null, $targetFields, true)
			)
			{
				continue;
			}

			try
			{
				$value = $this->parsedValueOf($activity, $activity->getRawPropertyValue($name));
				if (\CBPHelper::isEmptyValue($value))
				{
					continue;
				}

				$fields[] = ['label' => $label] + (
					($property['Sensitive'] ?? false) === true
						? ['kind' => 'set', 'values' => []]
						: $this->fieldValueOf($property, $value, $documentType, $documentService)
				);
				$labels[$label] = true;
			}
			catch (\Throwable)
			{
				continue;
			}
		}

		return $fields;
	}

	/** Keys of a map are dropped on the way to the printed values, so a secret under a sensitive key is masked first. */
	private function parsedValueOf(\CBPActivity $activity, mixed $raw): mixed
	{
		$value = $activity->parseValue($raw);

		return is_array($value) ? IntentSanitizer::maskTree($value) : $value;
	}

	private function propertiesMapOf(\CBPActivity $activity, array $documentType): array
	{
		try
		{
			$properties = [];
			foreach ($activity->getRawPropertyNames() as $name)
			{
				$properties[$name] = $activity->getRawPropertyValue($name);
			}

			return \CBPActivity::createConfigurator($activity->getType(), $properties, $documentType)
				->getPropertiesMap()
			;
		}
		catch (\Throwable)
		{
			return [];
		}
	}

	private function fieldValueOf(
		array $property,
		mixed $value,
		array $documentType,
		\CBPDocumentService $documentService,
	): array
	{
		$property = FieldType::normalizeProperty($property);
		$type = mb_strtolower((string)$property['Type']);
		if (in_array($type, self::MAP_TYPES, true))
		{
			return $this->mapValueOf($value);
		}

		$typeObject = FieldType::isBaseType($type) && !in_array($type, self::PRINTABLE_BASE_TYPES, true)
			? null
			: $documentService->getFieldTypeObject($documentType, $property);
		if ($typeObject === null)
		{
			return ['kind' => 'set', 'values' => []];
		}

		$format = $type === FieldType::FILE ? 'name' : 'printable';
		$item = $this->itemOf(
			$type === FieldType::FILE ? 'files' : 'text',
			is_array($value) ? array_values($value) : [$value],
			fn(mixed $item): string => $this->textOf($typeObject->formatValue($item, $format)),
		);
		$item['kind'] = $item['class'];
		unset($item['class']);

		return $item;
	}

	private function mapValueOf(mixed $value): array
	{
		if (is_string($value))
		{
			try
			{
				$value = Json::decode($value);
			}
			catch (ArgumentException)
			{
			}
		}

		if (!is_array($value))
		{
			return ['kind' => 'text', 'values' => [['text' => $this->textOf($value)]]];
		}

		if (array_filter($value, is_array(...)) !== [])
		{
			return [
				'kind' => 'json',
				'values' => [['text' => Json::encode(IntentSanitizer::maskTree($value), self::JSON_OPTIONS)]],
			];
		}

		$pairs = [];
		foreach ($value as $key => $item)
		{
			$pairs[] = ['text' => $this->textOf($item), 'key' => (string)$key];
		}

		return ['kind' => 'pairs', 'values' => $pairs];
	}

	/** Values past the budget are counted, not formatted: printing a thousand users would cost a thousand reads. */
	private function itemOf(string $class, array $values, callable $format): array
	{
		$shownValues = array_slice($values, 0, IntentSanitizer::MAX_VALUES_PER_ITEM);
		FieldValueFormatter::prefetchUsers($shownValues);
		$item = [
			'class' => $class,
			'values' => array_map(
				static fn(mixed $value): array => ['text' => $format($value)],
				$shownValues,
			),
		];
		$more = count($values) - IntentSanitizer::MAX_VALUES_PER_ITEM;
		if ($more > 0)
		{
			$item['more'] = $more;
		}

		return $item;
	}

	private function classOf(mixed $value): string
	{
		$text = $this->textOf($value);

		return match (true)
		{
			is_int($value), preg_match(self::CODE_ID, $text) === 1 => 'id',
			preg_match(self::URL, $text) === 1 => 'url',
			default => 'text',
		};
	}

	private function isContactList(array $values): bool
	{
		foreach ($values as $value)
		{
			if (!is_string($value))
			{
				return false;
			}

			$isPhone = preg_match(self::PHONE, $value) === 1 && preg_match_all('/\d/', $value) >= 7;
			if (filter_var($value, FILTER_VALIDATE_EMAIL) === false && !$isPhone)
			{
				return false;
			}
		}

		return $values !== [];
	}

	private function allMatch(array $values, string $pattern): bool
	{
		foreach ($values as $value)
		{
			if (!is_string($value) || preg_match($pattern, $value) !== 1)
			{
				return false;
			}
		}

		return true;
	}

	private function scalarsOf(mixed $value): array
	{
		return array_values(array_filter(
			\CBPHelper::makeArrayFlat($value),
			static fn(mixed $item): bool => !\CBPHelper::isEmptyValue($item),
		));
	}

	private function textOf(mixed $value): string
	{
		return match (true)
		{
			is_bool($value) => $value ? 'true' : 'false',
			is_scalar($value), $value instanceof \Stringable => (string)$value,
			is_array($value) => Json::encode(IntentSanitizer::maskTree($value), self::JSON_OPTIONS),
			default => '',
		};
	}
}
