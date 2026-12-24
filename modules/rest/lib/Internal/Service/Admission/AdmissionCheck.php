<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Admission;

enum AdmissionCheck: string
{
	case InactiveRules = 'inactive_rules';
	case AlwaysAvailableMethod = 'always_available_method';
	case Tariff = 'tariff';
	case MarketSubscription = 'market_subscription';
}
