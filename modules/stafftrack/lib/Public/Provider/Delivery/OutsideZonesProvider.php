<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Crm\ClientReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DeliveryCounterRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ZoneGeometry;

/**
 * The layer of the map «outside the zones»: the points of the section without a mark from today on, over every date,
 * that lie in none of the zones — the points the counters of the steps take ({@see DeliveryCounterRepository}) but the
 * cancelled visits, which are not given out. The dates before today are not given out any more, so their points are
 * not read. Points without coordinates are only counted.
 *
 * At most {@see self::PLACE_LIMIT} places are read, those of the nearest dates; the layer is `limited` when there
 * are more. CRM is read in batches of {@see self::READ_BATCH}.
 *
 * @phpstan-import-type SearchPoint from DeliveryCounterRepository
 * @phpstan-type OutsideStop array{
 *     visitId: int,
 *     stopId: int|null,
 *     date: string,
 *     lat: float,
 *     lon: float,
 *     clientName: string|null,
 *     address: string,
 * }
 */
class OutsideZonesProvider
{
	public const PLACE_LIMIT = 5000;
	public const READ_BATCH = 1000;

	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @param Date $today the day of the time zone of the user
	 * @return array{stops: list<OutsideStop>, withoutCoordinates: int, limited: bool} stops by date, then by visit;
	 *     stopId is null for a visit without a stop on its date; limited — the places past the limit are neither
	 *     listed nor counted
	 */
	public function list(Date $today): array
	{
		['points' => $places, 'limited' => $isLimited] = $this->counterRepository()->listOpenPointsFrom(
			$today,
			$this->placeLimit(),
		);

		/**
		 * @var list<array{parts: list<list<array{float|int, float|int}>>}> $zones the parts are saved by the zone
		 *     command after validation
		 */
		$zones = $this->zoneRepository()->listAll();
		$withoutCoordinates = 0;
		$outside = [];
		foreach ($places as $place)
		{
			if ($place['latitude'] === null || $place['longitude'] === null)
			{
				$withoutCoordinates++;

				continue;
			}

			if ($this->isOutsideZones($zones, $place['latitude'], $place['longitude']))
			{
				$outside[] = $place;
			}
		}

		$clientNames = $this->clientNames($outside);
		$stops = [];
		foreach ($outside as $place)
		{
			$stops[] = [
				'visitId' => $place['visitId'],
				'stopId' => $place['stopId'],
				'date' => $place['date'],
				'lat' => (float)$place['latitude'],
				'lon' => (float)$place['longitude'],
				'clientName' => $clientNames[$place['visitId']] ?? null,
				'address' => $place['address'],
			];
		}

		return ['stops' => $stops, 'withoutCoordinates' => $withoutCoordinates, 'limited' => $isLimited];
	}

	protected function placeLimit(): int
	{
		return self::PLACE_LIMIT;
	}

	protected function counterRepository(): DeliveryCounterRepository
	{
		return new DeliveryCounterRepository();
	}

	protected function zoneRepository(): ZoneRepository
	{
		return new ZoneRepository();
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function clientReader(): ClientReader
	{
		return new ClientReader();
	}

	protected function geometry(): ZoneGeometry
	{
		return new ZoneGeometry();
	}

	/**
	 * @param list<array{parts: list<list<array{float|int, float|int}>>}> $zones
	 */
	private function isOutsideZones(array $zones, float $lat, float $lon): bool
	{
		$geometry = $this->geometry();
		foreach ($zones as $zone)
		{
			if ($geometry->contains($zone['parts'], $lat, $lon))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * The client of a place is named only when the user can read its deal; CRM is read by batches of each kind. The
	 * deal and the client of a point are those of its visit, so the points of a visit share the name.
	 *
	 * @param list<SearchPoint> $places
	 * @return array<int, string> visit id => name of the client
	 */
	private function clientNames(array $places): array
	{
		if ($places === [])
		{
			return [];
		}

		$deals = [];
		foreach (array_chunk(array_values(array_unique(array_column($places, 'dealId'))), self::READ_BATCH) as $ids)
		{
			$deals += $this->dealReader()->byIds($this->userId, $ids);
		}

		$idsByType = [ClientReader::TYPE_COMPANY => [], ClientReader::TYPE_CONTACT => []];
		$readable = [];
		foreach ($places as $place)
		{
			$deal = $deals[$place['dealId']] ?? null;
			if ($deal === null || $deal['restricted'] || !isset($idsByType[$place['clientType']]))
			{
				continue;
			}

			$readable[] = $place;
			$idsByType[$place['clientType']][] = $place['clientId'];
		}

		$names = [];
		foreach ($idsByType as $type => $ids)
		{
			$names[$type] = [];
			foreach (array_chunk(array_values(array_unique($ids)), self::READ_BATCH) as $chunk)
			{
				$names[$type] += $this->clientReader()->names($this->userId, $type, $chunk);
			}
		}

		$result = [];
		foreach ($readable as $place)
		{
			$name = $names[$place['clientType']][$place['clientId']] ?? null;
			if ($name !== null)
			{
				$result[$place['visitId']] = $name;
			}
		}

		return $result;
	}
}
