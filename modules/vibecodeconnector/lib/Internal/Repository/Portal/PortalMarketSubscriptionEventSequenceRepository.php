<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Repository\Portal;

class PortalMarketSubscriptionEventSequenceRepository extends PortalTariffEventSequenceRepository
{
	protected function getOptionName(): string
	{
		return 'portal_market_subscription_event_sequence';
	}
}
