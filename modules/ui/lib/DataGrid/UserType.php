<?php

namespace Bitrix\UI\DataGrid;

enum UserType: string
{
	case Employee = 'employee';
	case Collaber = 'collaber';
	case Extranet = 'extranet';
}
