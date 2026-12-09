<?php

namespace Bitrix\UI\DataGrid;

/**
 * A data source that gives a single row, the way the list shows it, for a row the client
 * asks for once more after an action outside the grid.
 */
interface RowDataSource extends DataSource
{
	/**
	 * @return Row|null null for a row that is gone or not readable by the current user
	 */
	public function fetchRow(int|string $id): ?Row;
}
