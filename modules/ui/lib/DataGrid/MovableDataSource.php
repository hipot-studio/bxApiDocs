<?php

namespace Bitrix\UI\DataGrid;

/**
 * A data source whose rows can be moved to another place of the list, one row or a block of them. The move comes
 * already checked for its form; the source checks the rights, that the neighbour and the parent belong to the same
 * list and that a row does not go under its own descendant, and keeps the order. The rows that change with the move
 * come back by {@see RowMoveResult::addRow()}; the ones that do not may stay out.
 * - The options changeGroup and changeParent of the client guard nothing on the server: the source decides
 *   whether a row may change its group and its parent.
 * - A move to another group writes the value of the column the rows are grouped by: each row of the block needs
 *   the right to change it, and the key of the group is checked as a value of that column.
 * - A block moves whole or not at all.
 */
interface MovableDataSource extends DataSource
{
	public function move(RowMove $move): RowMoveResult;
}
