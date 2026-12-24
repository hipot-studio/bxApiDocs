<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\ProcessData\Service;

use Bitrix\Bizproc\Public\Service\Template\TemplateBlockMetadataPolicy;
use Bitrix\Bizproc\Workflow\Template\SourceType;

final class ProcessDataReferenceRewriter
{
	private const BLOCKS = ['PARAMETERS', 'VARIABLES', 'CONSTANTS'];

	/** The historic name of a parameter reference: the engine reads it as {@see SourceType::Parameter}. */
	private const PARAMETER_REFERENCE_SYNONYM = 'Template';

	private const PRINTABLE_FIELD_SUFFIX = '_printable';

	/**
	 * @param string|null $newKey null removes the references along with the key.
	 */
	public function rewrite(array $templateActivities, string $sourceType, string $key, ?string $newKey): array
	{
		return $this->rewriteActivities($templateActivities, $this->referenceObjects($sourceType), $key, $newKey);
	}

	/**
	 * Names a reference to the element may carry. A pair answers to both halves, and a parameter also to
	 * the historic name of its source.
	 *
	 * @return string[] Lower cased names.
	 */
	public function referenceObjects(string $sourceType, bool $acceptsStartValue = false): array
	{
		$objects = [$sourceType];

		if ($acceptsStartValue || $sourceType === SourceType::Parameter)
		{
			$objects[] = SourceType::Parameter;
			$objects[] = self::PARAMETER_REFERENCE_SYNONYM;
		}

		return array_values(array_unique(array_map('mb_strtolower', $objects)));
	}

	/**
	 * @param array $fields TEMPLATE, PARAMETERS, VARIABLES, CONSTANTS
	 * @param string[] $objects Lower cased names of the source the reference is written with.
	 * @param string|null $targetObject The source a moved element answers to now; null keeps the name as
	 *     written, so both halves of a pair survive a rename.
	 */
	public function rewriteFields(
		array $fields,
		array $objects,
		string $key,
		?string $targetKey,
		?string $targetObject = null,
	): array
	{
		$templateActivities = is_array($fields['TEMPLATE'] ?? null) ? $fields['TEMPLATE'] : [];
		$fields['TEMPLATE'] = $this->rewriteActivities($templateActivities, $objects, $key, $targetKey, $targetObject);

		foreach (self::BLOCKS as $block)
		{
			$properties = is_array($fields[$block] ?? null) ? $fields[$block] : [];
			foreach ($properties as $elementKey => $property)
			{
				if (is_array($property) && array_key_exists('Default', $property))
				{
					$fields[$block][$elementKey]['Default'] = $this->rewriteValue(
						$property['Default'],
						$objects,
						$key,
						$targetKey,
						$targetObject,
					);
				}
			}
		}

		return $fields;
	}

	private function rewriteActivities(
		array $templateActivities,
		array $objects,
		string $key,
		?string $targetKey,
		?string $targetObject = null,
	): array
	{
		return TemplateBlockMetadataPolicy::mapExecutableValues(
			$templateActivities,
			'template',
			fn(mixed $value): mixed => $this->rewriteValue($value, $objects, $key, $targetKey, $targetObject),
		);
	}

	private function rewriteValue(
		mixed $value,
		array $objects,
		string $key,
		?string $targetKey,
		?string $targetObject,
	): mixed
	{
		if (is_array($value))
		{
			foreach ($value as $index => $item)
			{
				$value[$index] = $this->rewriteValue($item, $objects, $key, $targetKey, $targetObject);
			}

			return $value;
		}

		if (!is_string($value))
		{
			return $value;
		}

		return preg_replace_callback(
			\CBPActivity::ValueInlinePattern,
			fn(array $matches): string => $this->rewriteReference($matches, $objects, $key, $targetKey, $targetObject),
			$value,
		);
	}

	/**
	 * An inline reference stands both on its own and inside a calculated expression, so the same rewrite
	 * covers `{=Source:Key}` and `{{=...}}`. Modifiers and the printable suffix are kept.
	 */
	private function rewriteReference(
		array $matches,
		array $objects,
		string $key,
		?string $targetKey,
		?string $targetObject,
	): string
	{
		$object = (string)$matches['object'];
		$field = (string)$matches['field'];
		$suffix = '';

		if ($this->isPrintableField($field))
		{
			$suffix = mb_substr($field, -mb_strlen(self::PRINTABLE_FIELD_SUFFIX));
			$field = mb_substr($field, 0, -mb_strlen(self::PRINTABLE_FIELD_SUFFIX));
		}

		if (!in_array(mb_strtolower($object), $objects, true) || mb_strtolower($field) !== mb_strtolower($key))
		{
			return (string)$matches[0];
		}

		if ($targetKey === null)
		{
			return '';
		}

		$modifier = '';
		if (($matches['mod1'] ?? '') !== '')
		{
			$modifier = ' > ' . $matches['mod1'];

			if (($matches['mod2'] ?? '') !== '')
			{
				$modifier .= ', ' . $matches['mod2'];
			}
		}

		return '{=' . ($targetObject ?? $object) . ':' . $targetKey . $suffix . $modifier . '}';
	}

	private function isPrintableField(string $field): bool
	{
		$suffixLength = mb_strlen(self::PRINTABLE_FIELD_SUFFIX);

		return mb_strlen($field) > $suffixLength
			&& mb_strtolower(mb_substr($field, -$suffixLength)) === self::PRINTABLE_FIELD_SUFFIX
		;
	}
}
