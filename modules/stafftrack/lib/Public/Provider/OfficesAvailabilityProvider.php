<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\StaffTrack\Internal\Service\Office\OfficesAvailability;

class OfficesAvailabilityProvider extends OfficesAvailability
{
	public function isAvailable(): bool
	{
		return $this->isVisible();
	}

	public function isAccessible(): bool
	{
		return parent::isAvailable();
	}
}
