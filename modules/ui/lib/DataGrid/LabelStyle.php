<?php

namespace Bitrix\UI\DataGrid;

/**
 * Styles of an enum cell, the values of LabelStyle of ui.system.label.
 */
enum LabelStyle: string
{
	case Tinted = 'tinted';
	case TintedSuccess = 'tintedSuccess';
	case TintedWarning = 'tintedWarning';
	case TintedAlert = 'tintedAlert';
	case TintedViolet = 'tintedViolet';
	case TintedNoAccent = 'tintedNoAccent';
	case TintedBitrixGpt = 'tintedBitrixGpt';
}
