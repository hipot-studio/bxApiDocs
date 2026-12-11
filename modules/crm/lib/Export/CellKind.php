<?php

namespace Bitrix\Crm\Export;

enum CellKind: string
{
	case Text = 'text';
	case Number = 'number';
	case FormattedMoney = 'formattedMoney';
}
