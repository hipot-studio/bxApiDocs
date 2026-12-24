<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn;

use Bitrix\StaffTrack\Infrastructure\Rest\V3\RestFeatureAvailability;
use Bitrix\StaffTrack\Public\Provider\CheckInRestAvailabilityProvider;

final class CheckInRestAvailability implements RestFeatureAvailability
{
	public function __construct(
		private readonly CheckInRestAvailabilityProvider $provider = new CheckInRestAvailabilityProvider(),
	)
	{
	}

	public function getRefusalCode(): ?string
	{
		return $this->provider->getRefusalCode();
	}
}
