<?php

namespace Bitrix\UI\DataGrid;

/**
 * Styles of a cell counter, the values of CounterStyle of ui.cnt.
 */
enum CounterStyle: string
{
	case Filled = '--style-filled';
	case FilledAlert = '--style-filled-alert';
	case FilledWarning = '--style-filled-warning';
	case FilledSuccess = '--style-filled-success';
	case FilledNoAccent = '--style-filled-no-accent';
	case TintedNoAccent = '--style-tinted-no-accent';
}
