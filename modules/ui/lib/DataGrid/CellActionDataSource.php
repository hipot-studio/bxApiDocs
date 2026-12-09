<?php

namespace Bitrix\UI\DataGrid;

/**
 * A data source the cell actions of which (pin, mute and the like) change something;
 * it answers with the row as it is after the action. The quick action of a column with
 * the server target comes here as well, under its own id.
 */
interface CellActionDataSource extends DataSource
{
	/**
	 * @param bool|null $active the state a toggle such as pin should reach, so a repeated or stale request
	 *   does not turn it back; null for an action without a state, or a client that does not send it
	 */
	public function runCellAction(int|string $id, string $columnId, string $actionId, ?bool $active = null): UpdateResult;
}
