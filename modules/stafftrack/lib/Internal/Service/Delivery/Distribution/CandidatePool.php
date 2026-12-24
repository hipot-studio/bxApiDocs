<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverAssigner;
use Bitrix\StaffTrack\Internal\Service\Delivery\ZoneGeometry;

/**
 * The drivers a distribution may give a point: the drivers of every zone the point is in, by zone identifier and then
 * in the order they were added to the zone, without the drivers unavailable on the date. A zone without drivers gives
 * none; the fired are no drivers, so a zone of the fired only is one without drivers.
 *
 * @phpstan-import-type StoredZone from ZoneRepository
 * @phpstan-type CandidateStatus 'ok'|'address_not_found'|'outside_zones'|'all_absent'
 * @phpstan-type PointCandidates array{
 *     status: CandidateStatus,
 *     driverIds: list<int>,
 *     zoneByDriver: array<int, int>,
 *     order: array<int, int>,
 * }
 */
class CandidatePool
{
	public const STATUS_OK = 'ok';
	public const STATUS_ADDRESS_NOT_FOUND = DriverAssigner::REASON_ADDRESS_NOT_FOUND;
	public const STATUS_OUTSIDE_ZONES = DriverAssigner::REASON_OUTSIDE_ZONES;
	/** The zones of the point have drivers that are not fired, every one of them unavailable on the date. */
	public const STATUS_ALL_ABSENT = 'all_absent';

	/** @var list<StoredZone> the zones that have drivers, by identifier */
	private readonly array $zones;
	/** @var array<string, PointCandidates> */
	private array $byPoint = [];

	/**
	 * @param list<StoredZone> $zones
	 * @param array<int, true> $unavailableDriverIds the absent on the date and the fired
	 * @param array<int, true> $firedDriverIds the fired of them
	 * @param array<int, true> $scheduleUnavailable drivers left to the dispatcher for this date
	 */
	public function __construct(
		array $zones,
		private readonly array $unavailableDriverIds,
		private readonly array $firedDriverIds = [],
		private readonly ZoneGeometry $geometry = new ZoneGeometry(),
		private readonly array $scheduleUnavailable = [],
	)
	{
		$zones = array_values(array_filter($zones, static fn (array $zone): bool => $zone['driverIds'] !== []));
		usort($zones, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);
		$this->zones = $zones;
	}

	public function keepsAssignment(int $driverId): bool
	{
		return isset($this->scheduleUnavailable[$driverId]);
	}

	/**
	 * Returns the candidates of a point.
	 *
	 * @return PointCandidates driverIds in the order of the drivers; zoneByDriver is the first zone of the point that
	 *     has the driver; order is the place of the driver in driverIds
	 */
	public function forPoint(?float $lat, ?float $lon): array
	{
		if ($lat === null || $lon === null)
		{
			return $this->candidates(self::STATUS_ADDRESS_NOT_FOUND, []);
		}

		return $this->byPoint[$lat . ':' . $lon] ??= $this->place($lat, $lon);
	}

	/**
	 * Returns the available drivers of every zone, by zone identifier and then in the order they were added.
	 *
	 * @return list<int>
	 */
	public function orderedDriverIds(): array
	{
		$driverIds = [];
		foreach ($this->zones as $zone)
		{
			foreach ($zone['driverIds'] as $driverId)
			{
				if (!isset($this->unavailableDriverIds[$driverId]))
				{
					$driverIds[$driverId] = true;
				}
			}
		}

		return array_keys($driverIds);
	}

	/**
	 * @return PointCandidates
	 */
	private function place(float $lat, float $lon): array
	{
		$zoneByDriver = [];
		$hasDrivers = false;
		foreach ($this->zones as $zone)
		{
			if (!$this->contains($zone, $lat, $lon))
			{
				continue;
			}

			foreach ($zone['driverIds'] as $driverId)
			{
				$hasDrivers = $hasDrivers || !isset($this->firedDriverIds[$driverId]);
				if (!isset($this->unavailableDriverIds[$driverId]))
				{
					$zoneByDriver[$driverId] ??= $zone['id'];
				}
			}
		}

		if ($zoneByDriver === [])
		{
			return $this->candidates($hasDrivers ? self::STATUS_ALL_ABSENT : self::STATUS_OUTSIDE_ZONES, []);
		}

		return $this->candidates(self::STATUS_OK, $zoneByDriver);
	}

	/**
	 * @param StoredZone $zone
	 */
	private function contains(array $zone, float $lat, float $lon): bool
	{
		$box = $zone['bbox'];
		/** @var list<list<array{float|int, float|int}>> $parts saved by the zone command after validation */
		$parts = $zone['parts'];

		return
			$lat >= $box['minLat']
			&& $lat <= $box['maxLat']
			&& $lon >= $box['minLon']
			&& $lon <= $box['maxLon']
			&& $this->geometry->contains($parts, $lat, $lon)
		;
	}

	/**
	 * @param CandidateStatus $status
	 * @param array<int, int> $zoneByDriver in the order of the drivers
	 * @return PointCandidates
	 */
	private function candidates(string $status, array $zoneByDriver): array
	{
		$driverIds = array_keys($zoneByDriver);

		return [
			'status' => $status,
			'driverIds' => $driverIds,
			'zoneByDriver' => $zoneByDriver,
			'order' => array_flip($driverIds),
		];
	}
}
