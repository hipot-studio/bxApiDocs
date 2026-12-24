<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office;

use Bitrix\StaffTrack\Dictionary\OfficesAccess;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\OfficeUnavailableFilter;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\RestFeatureAvailability;
use Bitrix\StaffTrack\Public\Provider\OfficesAvailabilityProvider;

final class OfficesRestFeature implements RestFeatureAvailability
{
	public function __construct(
		private readonly OfficesAvailabilityProvider $provider = new OfficesAvailabilityProvider(),
		private readonly bool $allowTariffLocked = false,
	)
	{
	}

	public function getRefusalCode(): ?string
	{
		return match ($this->provider->getAccess())
		{
			OfficesAccess::HIDDEN => OfficeUnavailableFilter::ERROR_CODE,
			OfficesAccess::TARIFF_LOCKED => $this->allowTariffLocked
				? null
				: OfficeUnavailableFilter::TARIFF_LOCKED_ERROR_CODE,
			OfficesAccess::AVAILABLE => null,
		};
	}
}
