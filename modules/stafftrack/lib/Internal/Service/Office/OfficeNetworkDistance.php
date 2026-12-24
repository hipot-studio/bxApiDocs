<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\StaffTrack\Internal\Geo\Distance;
use Bitrix\StaffTrack\Internal\Integration\Main\IpGeoLocator;

class OfficeNetworkDistance
{
	public const FAR_METERS = 500_000;

	private IpGeoLocator $locator;

	public function __construct(?IpGeoLocator $locator = null)
	{
		$this->locator = $locator ?? new IpGeoLocator();
	}

	public function isFar(string $address, float $latitude, float $longitude): bool
	{
		$place = $this->locator->locate($address);
		if ($place === null)
		{
			return false;
		}

		$distance = Distance::inMeters($latitude, $longitude, $place['latitude'], $place['longitude']);

		return $distance > self::FAR_METERS;
	}
}
