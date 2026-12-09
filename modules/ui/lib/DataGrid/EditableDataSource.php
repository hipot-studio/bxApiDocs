<?php

namespace Bitrix\UI\DataGrid;

/**
 * A data source a cell of which can be changed in place. The value comes already
 * checked against the type of the field; the source checks the rights and the business rules,
 * so a cell its row marks read-only or an option the row does not offer is refused here as well.
 */
interface EditableDataSource extends DataSource
{
	public function update(int|string $id, Field $field, mixed $value): UpdateResult;
}
