<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Main;

use Bitrix\Main\Service\GeoIp\Manager;

class IpGeoLocator
{
	/**
	 * @return array{latitude: float, longitude: float}|null
	 */
	public function locate(string $address): ?array
	{
		try
		{
			$position = Manager::getGeoPosition($address);
		}
		catch (\Throwable)
		{
			return null;
		}

		if (
			!is_array($position)
			|| !is_numeric($position['latitude'] ?? null)
			|| !is_numeric($position['longitude'] ?? null)
		)
		{
			return null;
		}

		return ['latitude' => (float)$position['latitude'], 'longitude' => (float)$position['longitude']];
	}
}
