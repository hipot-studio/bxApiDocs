<?php

namespace Bitrix\UI\DataGrid;

/**
 * A data source that finds a column or a group action of its schema without building all of it.
 * The controller checks the columns, the sort, the changed field and the group action of a request
 * through it, so a list, a row, a change of a cell and every step of a group action need only the
 * parts of the schema they name; the whole schema is built for the schema request. A field or an
 * action found here has to be the one the schema gives.
 */
interface SchemaLookupDataSource extends DataSource, FieldLookup
{
	public function getGroupAction(string $id): ?GroupAction;
}
