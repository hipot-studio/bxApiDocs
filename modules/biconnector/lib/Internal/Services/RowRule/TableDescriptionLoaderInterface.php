<?php

namespace Bitrix\BIConnector\Internal\Services\RowRule;

/**
 * Source of table descriptions for FieldDescriptorReader.
 */
interface TableDescriptionLoaderInterface
{
	/**
	 * @param string $tableCode
	 *
	 * @return array{NAME?: string, FIELDS: array, GROUP?: list<string>, FILTER_FIELDS?: array, UNIONS?: array}|null
	 * Description of the table, null when there is no such table. FILTER_FIELDS are the fields the table is only
	 * filtered by; non-empty UNIONS mean the table is built of several queries.
	 */
	public function load(string $tableCode): ?array;
}
