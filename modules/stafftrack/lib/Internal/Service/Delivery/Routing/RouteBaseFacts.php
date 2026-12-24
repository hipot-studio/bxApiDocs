<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\StaffTrack\Internal\Repository\Delivery\BaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ZoneGeometry;

/**
 * Reads what the bases of the routes of a date depend on (design 10.3): the bases of the portal, the zones with their
 * drivers and the base each is bound to, and the zones the point of each stop lies in. Only with the routing on.
 *
 * @phpstan-import-type StoredBase from BaseRepository
 * @phpstan-import-type StoredZone from ZoneRepository
 */
class RouteBaseFacts
{
	public function __construct(
		private readonly BaseRepository $baseRepository = new BaseRepository(),
		private readonly ZoneRepository $zoneRepository = new ZoneRepository(),
		private readonly ZoneGeometry $geometry = new ZoneGeometry(),
	)
	{
	}

	/**
	 * The bases of the portal: the places of the travel matrix of a date are read from them too.
	 *
	 * @return array<int, StoredBase> base id => base
	 */
	public function bases(): array
	{
		return $this->baseRepository->listAll();
	}

	/**
	 * @param list<array{id: int, latitude: ?float, longitude: ?float}> $stops
	 * @param list<StoredZone>|null $zones
	 */
	public function ofDay(array $stops, ?array $zones = null): DayBaseFacts
	{
		$bases = $this->baseRepository->listAll();
		$zones ??= $this->zoneRepository->listAll();

		return $this->forStops($stops, $bases, $zones, $this->stampOf($bases, $zones));
	}

	/**
	 * @param iterable<int, list<array{id: int, latitude: ?float, longitude: ?float}>> $stopsByRun
	 * @return \Generator<int, DayBaseFacts>
	 */
	public function eachDay(iterable $stopsByRun): \Generator
	{
		$bases = $this->baseRepository->listAll();
		$zones = $this->zoneRepository->listAll();
		$stamp = $this->stampOf($bases, $zones);
		foreach ($stopsByRun as $runId => $stops)
		{
			yield $runId => $this->forStops($stops, $bases, $zones, $stamp);
		}
	}

	/**
	 * @param list<array{id: int, latitude: ?float, longitude: ?float}> $stops
	 * @param array<int, StoredBase> $bases
	 * @param list<StoredZone> $zones
	 */
	private function forStops(array $stops, array $bases, array $zones, string $stamp): DayBaseFacts
	{
		$boundBaseIdByZone = [];
		$driversByZone = [];
		foreach ($zones as $zone)
		{
			$boundBaseIdByZone[$zone['id']] = $zone['baseId'];
			$driversByZone[$zone['id']] = $zone['driverIds'];
		}

		$zoneIdsByStop = [];
		foreach ($stops as $stop)
		{
			$latitude = $stop['latitude'];
			$longitude = $stop['longitude'];
			$zoneIds = [];
			if ($latitude !== null && $longitude !== null)
			{
				foreach ($zones as $zone)
				{
					$box = $zone['bbox'];
					/** @var list<list<array{float|int, float|int}>> $parts saved by the zone command, validated */
					$parts = $zone['parts'];
					if (
						$latitude >= $box['minLat']
						&& $latitude <= $box['maxLat']
						&& $longitude >= $box['minLon']
						&& $longitude <= $box['maxLon']
						&& $this->geometry->contains($parts, $latitude, $longitude)
					)
					{
						$zoneIds[] = $zone['id'];
					}
				}
			}
			$zoneIdsByStop[$stop['id']] = $zoneIds;
		}

		return new DayBaseFacts(
			$bases,
			$driversByZone,
			BaseRules::zoneBases($bases, $boundBaseIdByZone),
			$zoneIdsByStop,
			$stamp,
		);
	}

	public function stamp(): string
	{
		return $this->stampOf($this->baseRepository->listAll(), $this->zoneRepository->listAll());
	}

	/**
	 * @param array<int, StoredBase> $bases
	 * @param list<StoredZone> $zones
	 */
	private function stampOf(array $bases, array $zones): string
	{
		$zoneInputs = array_map(
			static fn (array $zone): array => [$zone['id'], $zone['baseId'], $zone['parts'], $zone['bbox'], $zone['driverIds']],
			$zones,
		);

		return hash('sha256', serialize([$bases, $zoneInputs]));
	}
}
