<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Ui\EntitySelector;

enum EntityId: string
{
	case Booking = 'booking';
	case Resource = 'resource';
	case ResourceType = 'resource-type';
	case WaitListItem = 'wait-list-item';
}
