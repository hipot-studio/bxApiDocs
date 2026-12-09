<?php

namespace Bitrix\UI\DataGrid;

/**
 * Finds a column of a schema by its id.
 */
interface FieldLookup
{
	public function getField(string $id): ?Field;
}
