<?php

namespace Bitrix\UI\DataGrid;

enum QuickActionTarget: string
{
	/** Opens the editor of the cell. */
	case Editor = 'editor';
	/** Goes to the data source as a cell action, {@see CellActionDataSource}. */
	case Server = 'server';
	/** Left to the client module of the cell type. */
	case Handler = 'handler';
}
