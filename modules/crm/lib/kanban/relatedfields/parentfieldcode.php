<?php

namespace Bitrix\Crm\Kanban\RelatedFields;

/**
 * Code of a field of a parent element in the set of the kanban card: RELATED_<entityTypeId>_<FIELD>.
 */
final class ParentFieldCode
{
	public const PREFIX = 'RELATED_';

	public static function build(int $parentEntityTypeId, string $fieldName): string
	{
		return self::PREFIX . $parentEntityTypeId . '_' . $fieldName;
	}

	/**
	 * @return array{entityTypeId: int, fieldName: string}|null Null when the code is not a code of a parent field.
	 */
	public static function parse(string $code): ?array
	{
		if (!preg_match('/^' . self::PREFIX . '([1-9]\d*)_([A-Z][A-Z0-9_]*)$/', $code, $matches))
		{
			return null;
		}

		return [
			'entityTypeId' => (int)$matches[1],
			'fieldName' => $matches[2],
		];
	}
}
