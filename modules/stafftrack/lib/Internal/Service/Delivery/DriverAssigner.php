<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;

/**
 * Picks the driver of a stop by the zones only (AC-035). The candidates are the drivers of every zone the point is in,
 * by zone identifier and then in the order they were added to the zone. The only candidate is taken; of several, the
 * one with the fewest stops on the date across the runs of every author, the first of them on a tie.
 *
 * @phpstan-import-type StoredZone from ZoneRepository
 * @phpstan-type Assignment array{driverId: int|null, reasonCode: string, zoneId: int|null}
 */
class DriverAssigner
{
	public const REASON_ADDRESS_NOT_FOUND = 'address_not_found';
	public const REASON_OUTSIDE_ZONES = 'outside_zones';
	public const REASON_SINGLE = 'single';
	public const REASON_FEWER_POINTS = 'fewer_points';
	public const REASON_QUEUE = 'queue';

	public function __construct(private readonly ZoneGeometry $geometry = new ZoneGeometry())
	{
	}

	/**
	 * Returns the driver of a point and the reason he is taken.
	 *
	 * @param list<StoredZone> $zones
	 * @param array<int, int> $countByDriver driver id => number of stops on the date; a driver left out has none
	 * @return Assignment the zone the driver is taken from, null when there is no driver
	 */
	public function assign(?float $latitude, ?float $longitude, array $zones, array $countByDriver): array
	{
		if ($latitude === null || $longitude === null)
		{
			return $this->assignment(null, self::REASON_ADDRESS_NOT_FOUND, null);
		}

		$zoneByDriver = $this->candidates($latitude, $longitude, $zones);
		if ($zoneByDriver === [])
		{
			return $this->assignment(null, self::REASON_OUTSIDE_ZONES, null);
		}

		$driverIds = array_keys($zoneByDriver);
		if (count($driverIds) === 1)
		{
			return $this->assignment($driverIds[0], self::REASON_SINGLE, $zoneByDriver[$driverIds[0]]);
		}

		$fewestDriverIds = $this->driversWithFewestStops($driverIds, $countByDriver);
		$driverId = $fewestDriverIds[0];
		$reasonCode = count($fewestDriverIds) === 1 ? self::REASON_FEWER_POINTS : self::REASON_QUEUE;

		return $this->assignment($driverId, $reasonCode, $zoneByDriver[$driverId]);
	}

	/**
	 * @param list<StoredZone> $zones
	 * @return array<int, int> driver id => id of the first zone of the point that has the driver, in the order of
	 *     the candidates
	 */
	private function candidates(float $latitude, float $longitude, array $zones): array
	{
		usort($zones, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);

		$zoneByDriver = [];
		foreach ($zones as $zone)
		{
			if ($zone['driverIds'] === [] || !$this->contains($zone, $latitude, $longitude))
			{
				continue;
			}

			foreach ($zone['driverIds'] as $driverId)
			{
				$zoneByDriver[$driverId] ??= $zone['id'];
			}
		}

		return $zoneByDriver;
	}

	/**
	 * @param StoredZone $zone
	 */
	private function contains(array $zone, float $latitude, float $longitude): bool
	{
		$box = $zone['bbox'];
		/** @var list<list<array{float|int, float|int}>> $parts saved by the zone command after validation */
		$parts = $zone['parts'];

		return
			$latitude >= $box['minLat']
			&& $latitude <= $box['maxLat']
			&& $longitude >= $box['minLon']
			&& $longitude <= $box['maxLon']
			&& $this->geometry->contains($parts, $latitude, $longitude)
		;
	}

	/**
	 * @param non-empty-list<int> $driverIds
	 * @param array<int, int> $countByDriver
	 * @return list<int> in the given order, at least one
	 */
	private function driversWithFewestStops(array $driverIds, array $countByDriver): array
	{
		$counts = [];
		foreach ($driverIds as $driverId)
		{
			$counts[$driverId] = $countByDriver[$driverId] ?? 0;
		}

		return array_keys($counts, min($counts), true);
	}

	/**
	 * @return Assignment
	 */
	private function assignment(?int $driverId, string $reasonCode, ?int $zoneId): array
	{
		return ['driverId' => $driverId, 'reasonCode' => $reasonCode, 'zoneId' => $zoneId];
	}
}
