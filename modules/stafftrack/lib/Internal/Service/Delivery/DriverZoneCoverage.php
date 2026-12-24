<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;

/**
 * @phpstan-import-type StoredZone from ZoneRepository
 */
class DriverZoneCoverage
{
	/** @var array<int, list<StoredZone>> */
	private readonly array $zonesByDriver;

	/**
	 * @param list<StoredZone> $zones
	 */
	public function __construct(array $zones, private readonly ZoneGeometry $geometry = new ZoneGeometry())
	{
		$zonesByDriver = [];
		foreach ($zones as $zone)
		{
			foreach ($zone['driverIds'] as $driverId)
			{
				$zonesByDriver[$driverId][] = $zone;
			}
		}

		$this->zonesByDriver = $zonesByDriver;
	}

	/**
	 * @param StoredZone $zone
	 */
	public function isInZone(array $zone, float $latitude, float $longitude): bool
	{
		$box = $zone['bbox'];
		/** @var list<list<array{float|int, float|int}>> $parts */
		$parts = $zone['parts'];

		return
			$latitude >= $box['minLat']
			&& $latitude <= $box['maxLat']
			&& $longitude >= $box['minLon']
			&& $longitude <= $box['maxLon']
			&& $this->geometry->isInsideParts($parts, $latitude, $longitude)
		;
	}

	public function isCovered(int $driverId, float $latitude, float $longitude): bool
	{
		foreach ($this->zonesByDriver[$driverId] ?? [] as $zone)
		{
			if ($this->isInZone($zone, $latitude, $longitude))
			{
				return true;
			}
		}

		return false;
	}
}
