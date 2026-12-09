<?php

namespace Bitrix\StaffTrack\Dictionary;

/**
 * What an office manager keeps on his office once he is no longer its office manager.
 */
enum OfficeManagerRelease: string
{
	case KeepsEdit = 'keepsEdit';
	case KeepsList = 'keepsList';
	case LosesAll = 'losesAll';
}
