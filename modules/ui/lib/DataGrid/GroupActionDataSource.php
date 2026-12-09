<?php

namespace Bitrix\UI\DataGrid;

/**
 * A data source that runs the group actions of its schema ({@see Schema::withGroupActions()})
 * on the selected rows, a portion per step. The value comes already checked against the control
 * of the action; the source checks the rights for every row and goes on with the rest when a row fails.
 * A selection of all the rows takes the rows of the filter of the page the way the list does, with the
 * values the filter had on the first step ({@see GroupActionBatch::getSnapshot()}).
 */
interface GroupActionDataSource extends DataSource
{
	/**
	 * @throws InvalidValueException for a value the source rejects as a whole, such as a user that does not exist
	 */
	public function runGroupAction(string $actionId, GroupActionBatch $batch, string|int|null $value): GroupActionStep;
}
