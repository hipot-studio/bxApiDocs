<?php

namespace Bitrix\UI\DataGrid;

/**
 * A source whose rows the user creates in the grid: the composer gives the text of a field, the group and the parent.
 */
interface CreatableDataSource extends DataSource
{
	/**
	 * Creates the row, checking the rights of the user, and tells where it belongs ({@see AddResult::setPlacement()}).
	 */
	public function create(Draft $draft): AddResult;
}
