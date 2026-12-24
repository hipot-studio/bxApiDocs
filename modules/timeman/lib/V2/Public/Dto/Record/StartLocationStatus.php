<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Dto\Record;

/**
 * What the client knows about the place a work day is started from.
 */
enum StartLocationStatus: string
{
	case Located = 'located';
	case Denied = 'denied';
	case Unavailable = 'unavailable';
}
