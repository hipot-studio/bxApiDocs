<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\Result;

/**
 * A grouped source whose groups can be put in another order. The move comes already checked for its form;
 * the source decides what the order means, such as the order of the options of the field or one of the user
 * alone, and checks the rights to change it.
 * - The key and the neighbour come as the client sent them: the source checks that they are groups of the field
 *   and refuses an unknown one, so that an order it keeps as a list of keys gets no arbitrary strings.
 */
interface MovableGroupsDataSource extends GroupedDataSource
{
	public function moveGroup(GroupMove $move): Result;
}
