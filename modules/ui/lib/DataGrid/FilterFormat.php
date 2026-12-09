<?php

namespace Bitrix\UI\DataGrid;

/**
 * How the client puts a cell value into the page filter: the shape main.ui.filter keeps
 * for the field the value narrows the list by.
 */
enum FilterFormat: string
{
	/** `{field: [id], field_label: [name]}` - a user selector */
	case User = 'user';
	/** `{field: {0: id}}` - a list of several variants, which drops an array */
	case Enum = 'enum';
	/** `{field: id}` - a list with one choice, which drops an array */
	case Select = 'select';
	/** `{field: text}` - a text field */
	case String = 'string';
	/** `{field: 'Y'|'N'}` - a checkbox */
	case Boolean = 'boolean';
	/** `{field: [prefix + id], field_label: [text]}` - an entity selector */
	case Entity = 'entity';
}
