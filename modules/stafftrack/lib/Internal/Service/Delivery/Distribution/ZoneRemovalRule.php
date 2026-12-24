<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;

/**
 * What the deletion of a zone does to the stops the zone gave a driver to. A stop whose driver is a driver of another
 * zone the point is in stays with the driver and goes to that zone, the first one by identifier; any other stop is
 * left without a driver with the reason {@see self::REASON_ZONE_DELETED}. Absences do not matter here: the driver
 * keeps a stop the zones still give him.
 *
 * @phpstan-import-type AwaitingStop from StopRepository
 * @phpstan-import-type StoredZone from ZoneRepository
 * @phpstan-type ZoneRemoval array{unassign: list<int>, rezone: array<int, int>}
 */
class ZoneRemovalRule
{
	public const REASON_ZONE_DELETED = 'zone_deleted';

	/**
	 * Splits the stops of the deleted zone into the ones left without a driver and the ones another zone keeps.
	 *
	 * @param list<AwaitingStop> $stops the stops with a driver the deleted zone gave
	 * @param list<StoredZone> $otherZones the zones that stay
	 * @return ZoneRemoval unassign — identifiers of the stops left without a driver; rezone — stop id => zone id
	 */
	public function split(array $stops, array $otherZones): array
	{
		$pool = new CandidatePool($otherZones, []);
		$unassign = [];
		$rezone = [];
		foreach ($stops as $stop)
		{
			$zoneByDriver = $pool->forPoint($stop['latitude'], $stop['longitude'])['zoneByDriver'];
			$zoneId = $stop['driverId'] === null ? null : ($zoneByDriver[$stop['driverId']] ?? null);
			if ($zoneId === null)
			{
				$unassign[] = $stop['id'];
			}
			else
			{
				$rezone[$stop['id']] = $zoneId;
			}
		}

		return ['unassign' => $unassign, 'rezone' => $rezone];
	}
}
