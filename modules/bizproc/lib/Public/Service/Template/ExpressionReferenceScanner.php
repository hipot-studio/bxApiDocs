<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Template;

use Bitrix\Bizproc\Workflow\Template\SourceType;

/**
 * A reference to a data element is text and is found as text: nothing is instantiated, so a property of an
 * activity whose class the portal no longer has - an application deleted, a module turned off - answers about
 * its references exactly as a property of a living one. An inline reference stands both on its own and inside
 * a calculated expression, so one parse covers `{=Source:Key}` and `{{=...}}`. Both the values and the keys of
 * an array are read: a property addressing its target by the key of a row holds the element it names. Text
 * carrying neither the opening of an expression nor the key itself is left to the cheap check and never
 * reaches the parse.
 */
final class ExpressionReferenceScanner
{
	private const EXPRESSION_OPENING = '{=';

	/**
	 * Finds executable references within a known template container.
	 *
	 * @param mixed $value
	 * @param string[] $sourceTypes
	 * @param string $key
	 * @param string $context
	 * @return bool
	 */
	public static function hasReferenceInContext(
		mixed $value,
		array $sourceTypes,
		string $key,
		string $context,
	): bool
	{
		$path = match ($context)
		{
			'wire' => ['templateBlocks', null, 'description'],
			'template' => [0, 'Properties', 'TemplateBlocks', null, 'Description'],
			'template-data' => ['TEMPLATE', 0, 'Properties', 'TemplateBlocks', null, 'Description'],
			'activity-properties' => ['TemplateBlocks', null, 'Description'],
			default => [],
		};
		if ($path === [] || !is_array($value))
		{
			return self::hasReference($value, $sourceTypes, $key);
		}
		$template = $context === 'template-data' ? ($value['TEMPLATE'] ?? null) : $value;
		if (
			in_array($context, ['template', 'template-data'], true)
			&& (
				!is_array($template)
				|| !is_array($template[0] ?? null)
				|| ($template[0]['Type'] ?? null) !== 'NodeWorkflowActivity'
			)
		)
		{
			return self::hasReference($value, $sourceTypes, $key);
		}
		$hasDeferredReference = false;
		if (self::hasReferenceOutsideLiteralMetadata($value, $sourceTypes, $key, $path, $hasDeferredReference))
		{
			return true;
		}

		// Only literal candidates need a validated metadata boundary for the entire collection.
		return $hasDeferredReference && self::hasReference(
			TemplateBlockMetadataPolicy::withoutLiteralMetadata($value, $context),
			$sourceTypes,
			$key,
		);
	}

	private static function hasReferenceOutsideLiteralMetadata(
		mixed $value,
		array $sourceTypes,
		string $key,
		array $path,
		bool &$hasDeferredReference,
	): bool
	{
		if ($path === [])
		{
			$hasDeferredReference = $hasDeferredReference || self::hasReference($value, $sourceTypes, $key);

			return false;
		}
		if (!is_array($value))
		{
			return self::hasReference($value, $sourceTypes, $key);
		}
		$boundary = array_shift($path);
		foreach ($value as $itemKey => $item)
		{
			if (self::hasReference((string)$itemKey, $sourceTypes, $key))
			{
				return true;
			}
			if ($path === [] && in_array($boundary, ['Description', 'description'], true)
				&& $itemKey === ($boundary === 'description' ? 'contract' : 'Contract'))
			{
				$found = self::hasReferenceOutsideLiteralMetadata(
					$item, $sourceTypes, $key, ['Outputs', null, 'Source'], $hasDeferredReference,
				);
			}
			else
			{
				$found = $boundary === null || $itemKey === $boundary
					? self::hasReferenceOutsideLiteralMetadata($item, $sourceTypes, $key, $path, $hasDeferredReference)
					: self::hasReferenceOutsideCatalogSources($item, $sourceTypes, $key, $hasDeferredReference);
			}
			if ($found)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * A block usage carries a copy of the output catalog, and its sources run only for ports without an explicit
	 * rule. Whether they run is decided by the validated full pass, so here they are only candidates.
	 */
	private static function hasReferenceOutsideCatalogSources(
		mixed $value,
		array $sourceTypes,
		string $key,
		bool &$hasDeferredReference,
	): bool
	{
		if (!is_array($value))
		{
			return self::hasReference($value, $sourceTypes, $key);
		}
		$isUsage = ($value['Type'] ?? null) === 'NodeSubWorkflowActivity'
			&& is_array($value['Properties']['Outputs'] ?? null);
		foreach ($value as $itemKey => $item)
		{
			if (self::hasReference((string)$itemKey, $sourceTypes, $key))
			{
				return true;
			}
			$found = $isUsage && $itemKey === 'Properties'
				? self::hasReferenceOutsideUsageCatalogSources($item, $sourceTypes, $key, $hasDeferredReference)
				: self::hasReferenceOutsideCatalogSources($item, $sourceTypes, $key, $hasDeferredReference);
			if ($found)
			{
				return true;
			}
		}

		return false;
	}

	private static function hasReferenceOutsideUsageCatalogSources(
		array $properties,
		array $sourceTypes,
		string $key,
		bool &$hasDeferredReference,
	): bool
	{
		foreach ($properties as $name => $property)
		{
			if (self::hasReference((string)$name, $sourceTypes, $key))
			{
				return true;
			}
			if ($name !== 'Outputs')
			{
				if (self::hasReference($property, $sourceTypes, $key))
				{
					return true;
				}

				continue;
			}
			foreach ($property as $field => $descriptor)
			{
				if (self::hasReference((string)$field, $sourceTypes, $key))
				{
					return true;
				}
				if (!is_array($descriptor))
				{
					if (self::hasReference($descriptor, $sourceTypes, $key))
					{
						return true;
					}

					continue;
				}
				foreach ($descriptor as $descriptorKey => $item)
				{
					if ($descriptorKey === 'Source')
					{
						$hasDeferredReference = $hasDeferredReference || self::hasReference($item, $sourceTypes, $key);
					}
					elseif (self::hasReference([$descriptorKey => $item], $sourceTypes, $key))
					{
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * @param string[] $sourceTypes
	 */
	public static function hasReference(mixed $value, array $sourceTypes, string $key): bool
	{
		if (is_array($value))
		{
			foreach ($value as $itemKey => $item)
			{
				// The key of a row carries a reference as its value does: `SetGlobalVariableActivity` keeps the
				// value it writes under the expression of its target.
				if (
					self::hasReference((string)$itemKey, $sourceTypes, $key)
					|| self::hasReference($item, $sourceTypes, $key)
				)
				{
					return true;
				}
			}

			return false;
		}

		if (!is_string($value) || !self::looksLikeReference($value, $key))
		{
			return false;
		}

		foreach (\CBPActivity::findExpressions($value) as $expression)
		{
			$source = SourceType::getObjectSourceType((string)$expression['object'], (string)$expression['field']);

			if (
				$source !== null
				&& in_array($source[0], $sourceTypes, true)
				&& mb_strtolower((string)($source[1] ?? '')) === mb_strtolower($key)
			)
			{
				return true;
			}
		}

		return false;
	}

	public static function hasExactReference(mixed $value, string $object, string $field): bool
	{
		if (is_array($value))
		{
			if (array_is_list($value) && count($value) === 2
				&& is_string($value[0]) && is_string($value[1])
				&& strcasecmp($value[0], $object) === 0 && self::matchesField($value[1], $field))
			{
				return true;
			}
			if (is_string($value['object'] ?? null)
				&& is_string($value['fieldId'] ?? $value['field'] ?? null)
				&& strcasecmp($value['object'], $object) === 0
				&& self::matchesField($value['fieldId'] ?? $value['field'], $field))
			{
				return true;
			}
			foreach ($value as $key => $item)
			{
				if (self::hasExactReference((string)$key, $object, $field)
					|| self::hasExactReference($item, $object, $field))
				{
					return true;
				}
			}
		}
		elseif (is_string($value))
		{
			foreach (\CBPActivity::findExpressions($value) as $expression)
			{
				if (strcasecmp((string)$expression['object'], $object) === 0
					&& self::matchesField((string)$expression['field'], $field))
				{
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Base.Field reads the field through the base property, see ActivityRuntimePropertyGetter, so it refers to Base.
	 */
	/**
	 * Every reference of a value in the forms hasExactReference() matches, collected in one pass.
	 *
	 * @return list<array{0: string, 1: string}> Object and field of each reference, as written.
	 */
	public static function collectReferences(mixed $value): array
	{
		$references = [];
		self::collectInto($value, $references);

		return $references;
	}

	private static function collectInto(mixed $value, array &$references): void
	{
		if (is_array($value))
		{
			if (array_is_list($value) && count($value) === 2 && is_string($value[0]) && is_string($value[1]))
			{
				$references[] = [$value[0], $value[1]];
			}
			$field = $value['fieldId'] ?? $value['field'] ?? null;
			if (is_string($value['object'] ?? null) && is_string($field))
			{
				$references[] = [$value['object'], $field];
			}
			foreach ($value as $key => $item)
			{
				self::collectInto((string)$key, $references);
				self::collectInto($item, $references);
			}
		}
		elseif (is_string($value))
		{
			foreach (\CBPActivity::findExpressions($value) as $expression)
			{
				$references[] = [(string)$expression['object'], (string)$expression['field']];
			}
		}
	}

	public static function matchesField(string $reference, string $field): bool
	{
		if (str_ends_with($reference, '_printable'))
		{
			$reference = substr($reference, 0, -10);
		}

		return strcasecmp($reference, $field) === 0
			|| strncasecmp($reference, $field . '.', strlen($field) + 1) === 0;
	}

	private static function looksLikeReference(string $value, string $key): bool
	{
		return str_contains($value, self::EXPRESSION_OPENING) && stripos($value, $key) !== false;
	}
}
