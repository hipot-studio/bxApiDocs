<?php

declare(strict_types=1);

namespace Bitrix\Rest\Enum\Marketplace;

enum SubscriptionStatus: string
{
	case Inactive = 'N';
	case Paid = 'Y';
	case Trial = 'T';
}
