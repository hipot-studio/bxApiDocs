<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Rest\V3\Schema\CheckEnabledProvider;
use Bitrix\StaffTrack\Public\Provider\CheckInRestAvailabilityProvider;

final class CheckInRestEnabledProvider implements CheckEnabledProvider
{
	public function isEnabled(): bool
	{
		return ServiceLocator::getInstance()->get(CheckInRestAvailabilityProvider::class)->isAvailableToPortal();
	}
}
