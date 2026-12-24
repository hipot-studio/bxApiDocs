<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

enum RoutingMode: string
{
	case Roads = 'roads';
	case Straight = 'straight';
}
