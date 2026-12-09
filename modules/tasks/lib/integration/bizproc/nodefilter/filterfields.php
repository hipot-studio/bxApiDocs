<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Integration\BizProc\NodeFilter;

use Bitrix\Bizproc\Automation\Helper;
use Bitrix\Bizproc\FieldType;
use Bitrix\Tasks\Internals\TaskTable;

final class FilterFields
{
	private const SUPPORTED_FIELD_TYPES = [
		FieldType::INT,
		FieldType::DOUBLE,
		FieldType::STRING,
		FieldType::TEXT,
		FieldType::BOOL,
		FieldType::DATE,
		FieldType::DATETIME,
		FieldType::SELECT,
		FieldType::USER,
	];

	public static function forDocumentType(array $documentType): array
	{
		$fields = [];
		foreach (Helper::getDocumentFields($documentType) as $fieldId => $field)
		{
			if (self::isFilterableField((string)$fieldId, $field))
			{
				$fields[] = $field;
			}
		}

		return $fields;
	}

	private static function isFilterableField(string $fieldId, array $field): bool
	{
		if (!in_array($field['Type'], self::SUPPORTED_FIELD_TYPES, true))
		{
			return false;
		}

		return self::isOrmField($fieldId);
	}

	private static function isOrmField(string $fieldId): bool
	{
		if (str_starts_with($fieldId, 'UF_'))
		{
			return true;
		}

		return isset(self::getOrmFieldIds()[$fieldId]);
	}

	/** @return array<string, true> */
	private static function getOrmFieldIds(): array
	{
		static $ormFieldIds = null;

		if ($ormFieldIds === null)
		{
			$ormFieldIds = [];
			foreach (TaskTable::getEntity()->getScalarFields() as $field)
			{
				$ormFieldIds[$field->getName()] = true;
			}
		}

		return $ormFieldIds;
	}
}
