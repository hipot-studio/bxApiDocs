<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

/**
 * Which fields of a table description a condition on the rows can be applied to.
 *
 * The one rule for the compiler and for the fields a row rule is offered and saved on, so a rule that is saved
 * is a rule that can be applied.
 */
final class RlsFieldSupport
{
	public const DEFAULT_TYPE = 'string';

	private const SUPPORTED_TYPES = ['int', 'double', 'string', 'date', 'datetime'];
	/** A field of a list of values aggregated over the joined rows: a value of a row is not the value compared. */
	private const MULTI_VALUED_KEYS = ['GROUP_KEY', 'GROUP_CONCAT', 'GROUP_COUNT'];

	public static function getType(array $field): string
	{
		return (string)($field['FIELD_TYPE_EX'] ?? $field['FIELD_TYPE'] ?? self::DEFAULT_TYPE);
	}

	/**
	 * @param array $field Description of the field.
	 * @param list<string> $groupKeys GROUP of the table description.
	 *
	 * @return bool
	 */
	public static function isApplicable(array $field, array $groupKeys = []): bool
	{
		if (!in_array(self::getType($field), self::SUPPORTED_TYPES, true))
		{
			return false;
		}

		foreach (self::MULTI_VALUED_KEYS as $key)
		{
			if (isset($field[$key]))
			{
				return false;
			}
		}

		return $groupKeys === [] || in_array($field['FIELD_NAME'] ?? null, $groupKeys, true);
	}
}
