<?php

namespace Bitrix\UI\DataGrid;

enum DeadlineState: string
{
	case Overdue = 'overdue';
	case Today = 'today';
	case Soon = 'soon';
	case None = 'none';
	case Done = 'done';
}
