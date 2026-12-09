<?php

namespace Bitrix\UI\DataGrid;

/**
 * Looks of a percent column: the number alone, or a ring of the share before it, painted in the
 * tone the value gives (Value::percent()).
 */
enum PercentView: string
{
	case Text = 'text';
	case Ring = 'ring';
}
