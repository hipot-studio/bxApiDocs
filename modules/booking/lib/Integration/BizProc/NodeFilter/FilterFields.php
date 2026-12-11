<?php

declare(strict_types=1);

namespace Bitrix\Booking\Integration\BizProc\NodeFilter;

use Bitrix\Bizproc\Automation\Helper;
use Bitrix\Bizproc\FieldType;
use Bitrix\Booking\Internals\Model\BookingTable;

/**
 * Document fields the node filter may query. A field is offered only when the booking table carries a
 * scalar column of the same name: the filter is translated into an ORM filter keyed by the document
 * field id, so a field without such a column (RESOURCES, CLIENTS, IS_CANCELED_BY_CLIENT) would break
 * the query instead of narrowing it.
 */
final class FilterFields
{
	private const SUPPORTED_TYPES = [
		FieldType::INT,
		FieldType::STRING,
		FieldType::TEXT,
		FieldType::BOOL,
		FieldType::DATETIME,
		FieldType::SELECT,
	];

	/** @return list<array> */
	public static function forDocumentType(array $documentType): array
	{
		$columns = self::getColumnNames();

		$fields = [];
		foreach (Helper::getDocumentFields($documentType) as $fieldId => $field)
		{
			if (isset($columns[$fieldId]) && in_array($field['Type'], self::SUPPORTED_TYPES, true))
			{
				$fields[] = $field;
			}
		}

		return $fields;
	}

	/** @return array<string, true> */
	private static function getColumnNames(): array
	{
		static $columns = null;

		if ($columns === null)
		{
			$columns = [];
			foreach (BookingTable::getEntity()->getScalarFields() as $field)
			{
				$columns[$field->getName()] = true;
			}
		}

		return $columns;
	}
}
