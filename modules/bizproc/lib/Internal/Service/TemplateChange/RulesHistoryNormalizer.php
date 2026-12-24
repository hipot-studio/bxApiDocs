<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

/**
 * The rules of a composite node as a person set them up: the designer rewrites the rest on every save - under
 * the interface language it is opened in, from the catalog of the moment - and a save without edits must not
 * read as a change.
 */
final class RulesHistoryNormalizer
{
	private const ACTIVITY_SERVICE_KEYS = ['ReturnProperties', 'ContentBlock'];

	private const PORT_RULE_SERVICE_KEYS = ['isFilled'];

	/**
	 * The metadata of a document field the field selector copies into a condition beside the field it names.
	 */
	private const CONDITION_FIELD_SNAPSHOT_KEYS = ['type', 'multiple', 'options', 'settings'];

	public static function normalize(mixed $rules): mixed
	{
		if (!is_array($rules))
		{
			return $rules;
		}

		$serviceKeys = array_flip(self::serviceKeysOf($rules));
		$normalized = [];
		foreach ($rules as $key => $value)
		{
			if (!isset($serviceKeys[$key]))
			{
				$normalized[$key] = self::normalize($value);
			}
		}

		return $normalized;
	}

	/**
	 * A key empty on both sides is dropped from both, so an empty value equals an absent one; a key empty on one
	 * side only stays, and the journal keeps the empty value it was changed from or to.
	 *
	 * @return array{0: mixed, 1: mixed}
	 */
	public static function withoutSharedEmptyValues(mixed $previous, mixed $next): array
	{
		if (!is_array($previous) || !is_array($next))
		{
			return [$previous, $next];
		}

		$isList = array_is_list($previous) && array_is_list($next);
		foreach (array_keys($previous + $next) as $key)
		{
			$prevValue = $previous[$key] ?? null;
			$nextValue = $next[$key] ?? null;
			$isSharedEmpty = !$isList
				&& TemplateChangeDiffBuilder::isEmptyHistoryValue($prevValue)
				&& TemplateChangeDiffBuilder::isEmptyHistoryValue($nextValue)
			;
			if ($isSharedEmpty)
			{
				unset($previous[$key], $next[$key]);

				continue;
			}

			if (is_array($prevValue) && is_array($nextValue))
			{
				[$previous[$key], $next[$key]] = self::withoutSharedEmptyValues($prevValue, $nextValue);
			}
		}

		return [$previous, $next];
	}

	/**
	 * @return string[]
	 */
	private static function serviceKeysOf(array $value): array
	{
		if (array_key_exists('ruleCards', $value))
		{
			return self::PORT_RULE_SERVICE_KEYS;
		}

		if (array_key_exists('fieldId', $value))
		{
			return self::CONDITION_FIELD_SNAPSHOT_KEYS;
		}

		if (is_string($value['Type'] ?? null) && array_key_exists('Properties', $value))
		{
			return self::ACTIVITY_SERVICE_KEYS;
		}

		return [];
	}
}
