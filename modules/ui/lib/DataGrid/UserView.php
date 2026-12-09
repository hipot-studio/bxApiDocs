<?php

namespace Bitrix\UI\DataGrid;

/**
 * Looks of a user column.
 */
enum UserView: string
{
	case Name = 'name';
	case Pill = 'pill';
	case Avatar = 'avatar';
	case Card = 'card';
}
