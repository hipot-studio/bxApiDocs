<?php

namespace Bitrix\UI\DataGrid;

/**
 * The side of the neighbour a moved row takes ({@see RowMove::$targetId}).
 */
enum RowMovePosition: string
{
	case Before = 'before';
	case After = 'after';
}
