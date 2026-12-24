<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Feature;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Road routing in the section «Deliveries»: travel times, routes and the order of stops by roads.
 */
final class DeliveriesRoutingFlag extends AbstractFlag
{
	public function getRequirements(): array
	{
		return [
			static fn(): bool => Feature::isEnabled(DeliveriesFlag::class),
		];
	}
}
