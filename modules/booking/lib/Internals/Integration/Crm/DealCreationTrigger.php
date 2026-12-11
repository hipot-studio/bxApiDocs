<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Crm;

enum DealCreationTrigger: string
{
	case Automatic = 'automatic';
	case Manual = 'manual';
}
