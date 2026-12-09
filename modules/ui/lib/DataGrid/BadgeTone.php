<?php

namespace Bitrix\UI\DataGrid;

/**
 * How the icon of a badge is painted: the quiet colour of the marks of a name, or the gradient of
 * a warning, as the fire of an important task.
 */
enum BadgeTone: string
{
	case Default = 'default';
	case Warning = 'warning';
}
