<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Config\Feature;
use Bitrix\StaffTrack\Internal\Integration\Location\RoutingGateway;
use Bitrix\StaffTrack\Public\Feature\DeliveriesRoutingFlag;

/**
 * Road routing is used when it has been enabled and is configured. Otherwise the section estimates travel
 * between locations using straight-line distances.
 */
class RoutingModeProvider
{
	public function mode(): RoutingMode
	{
		if (!$this->isFlagEnabled())
		{
			return RoutingMode::Straight;
		}

		return $this->gateway()->isAvailable() ? RoutingMode::Roads : RoutingMode::Straight;
	}

	protected function isFlagEnabled(): bool
	{
		return Feature::isEnabled(DeliveriesRoutingFlag::class);
	}

	protected function gateway(): RoutingGateway
	{
		return new RoutingGateway();
	}
}
