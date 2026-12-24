<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Dictionary;

enum OfficesAccess: string
{
	case AVAILABLE = 'available';
	case TARIFF_LOCKED = 'tariff_locked';
	case HIDDEN = 'hidden';
}
