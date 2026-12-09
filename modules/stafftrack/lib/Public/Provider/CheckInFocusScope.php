<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

enum CheckInFocusScope: string
{
	case Route = 'route';
	case Point = 'point';
}
