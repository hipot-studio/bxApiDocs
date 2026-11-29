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
	 * @return array{NAME?: string, FIELDS: array}|null Description of the table, null when there is no such table.
	 */
	public function load(string $tableCode): ?array;
}
