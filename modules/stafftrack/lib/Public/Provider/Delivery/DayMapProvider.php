<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Crm\ClientReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverMarks;
use Bitrix\StaffTrack\Internal\Service\Delivery\PassedMatcher;
use Bitrix\StaffTrack\Internal\Service\Delivery\UserCards;

/**
 * The map of a day of the deliveries section: the contours of the zones and the stops of the runs of every author on
 * the date that have coordinates, by identifier. A stop goes out only when the user can read both its deal and its
 * client in CRM (A7): a deal the user cannot read, a deal that is gone or a client the user cannot read puts no point
 * on the map, and the marks of its driver are not read for it. A user that is gone has an empty name.
 *
 * A stop is passed when its own driver left a mark on the date within the radius of {@see PassedMatcher}; the marks
 * of every driver of the map are read at once ({@see DriverMarks}). The answer is counted on reading and is stored
 * nowhere (AC-061).
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type StoredZone from ZoneRepository
 * @phpstan-type DayMapZone array{id: int, title: string, color: string, parts: array}
 * @phpstan-type DayMapPoint array{
 *     stopId: int,
 *     latitude: float,
 *     longitude: float,
 *     driverId: int|null,
 *     driverName: string|null,
 *     clientName: string,
 *     address: string,
 *     windowFrom: int|null,
 *     windowTo: int|null,
 *     dealId: int,
 *     dealTitle: string,
 *     status: 'passed'|'planned',
 * }
 * @phpstan-type DayMap array{zones: list<DayMapZone>, points: list<DayMapPoint>}
 * @phpstan-type LocatedStop array{stop: StoredStop, latitude: float, longitude: float}
 * @phpstan-type ReadableStop array{stop: StoredStop, latitude: float, longitude: float, dealTitle: string}
 * @phpstan-type ShownStop array{
 *     stop: StoredStop,
 *     latitude: float,
 *     longitude: float,
 *     dealTitle: string,
 *     clientName: string,
 * }
 */
class DayMapProvider
{
	public const STATUS_PASSED = 'passed';
	public const STATUS_PLANNED = 'planned';

	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * Returns the zones and the points of the date.
	 *
	 * @param Date $date the date of the runs
	 * @return DayMap
	 */
	public function get(Date $date): array
	{
		return [
			'zones' => $this->presentZones($this->zoneRepository()->listAll()),
			'points' => $this->presentPoints($date),
		];
	}

	protected function zoneRepository(): ZoneRepository
	{
		return new ZoneRepository();
	}

	protected function stopRepository(): StopRepository
	{
		return new StopRepository();
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function clientReader(): ClientReader
	{
		return new ClientReader();
	}

	protected function userCards(): UserCards
	{
		return new UserCards();
	}

	protected function driverMarks(): DriverMarks
	{
		return new DriverMarks();
	}

	/**
	 * @param list<StoredZone> $zones
	 * @return list<DayMapZone>
	 */
	private function presentZones(array $zones): array
	{
		$presented = [];
		foreach ($zones as $zone)
		{
			$presented[] = [
				'id' => $zone['id'],
				'title' => $zone['title'],
				'color' => $zone['color'],
				'parts' => $zone['parts'],
			];
		}

		return $presented;
	}

	/**
	 * @return list<DayMapPoint>
	 */
	private function presentPoints(Date $date): array
	{
		$shownStops = $this->withReadableClients($this->readableStops($this->locatedStops($date)));
		if ($shownStops === [])
		{
			return [];
		}

		$stops = array_column($shownStops, 'stop');
		$driverIds = array_values(array_unique(array_filter(array_column($stops, 'driverId'), 'is_int')));
		$cards = $this->userCards()->get($driverIds);
		$marks = $this->driverMarks()->read($driverIds, $date);
		$matcher = new PassedMatcher();

		$points = [];
		foreach ($shownStops as $shown)
		{
			['stop' => $stop, 'latitude' => $latitude, 'longitude' => $longitude] = $shown;
			$driverId = $stop['driverId'];
			$isPassed = $driverId !== null && $matcher->isPassed($latitude, $longitude, $marks[$driverId] ?? []);

			$points[] = [
				'stopId' => $stop['id'],
				'latitude' => $latitude,
				'longitude' => $longitude,
				'driverId' => $driverId,
				'driverName' => $driverId === null ? null : ($cards[$driverId]['name'] ?? ''),
				'clientName' => $shown['clientName'],
				'address' => $stop['address'],
				'windowFrom' => $stop['windowFrom'],
				'windowTo' => $stop['windowTo'],
				'dealId' => $stop['dealId'],
				'dealTitle' => $shown['dealTitle'],
				'status' => $isPassed ? self::STATUS_PASSED : self::STATUS_PLANNED,
			];
		}

		return $points;
	}

	/**
	 * @return list<LocatedStop> the stops of the date with both coordinates, by identifier
	 */
	private function locatedStops(Date $date): array
	{
		$located = [];
		foreach ($this->stopRepository()->listByDate($date) as $stop)
		{
			if ($stop['latitude'] !== null && $stop['longitude'] !== null)
			{
				$located[] = ['stop' => $stop, 'latitude' => $stop['latitude'], 'longitude' => $stop['longitude']];
			}
		}

		return $located;
	}

	/**
	 * Reads the deals of the stops with the Restricted mode of CRM.
	 *
	 * @param list<LocatedStop> $locatedStops
	 * @return list<ReadableStop> the stops whose deal the user can read, in their order
	 */
	private function readableStops(array $locatedStops): array
	{
		if ($locatedStops === [])
		{
			return [];
		}

		$deals = $this->dealReader()->byIds($this->userId, array_column(array_column($locatedStops, 'stop'), 'dealId'));

		$readable = [];
		foreach ($locatedStops as $located)
		{
			$deal = $deals[$located['stop']['dealId']] ?? null;
			if ($deal !== null && !$deal['restricted'])
			{
				$readable[] = $located + ['dealTitle' => (string)$deal['title']];
			}
		}

		return $readable;
	}

	/**
	 * Reads the names of the clients of the stops: a client the user cannot read does not come back.
	 *
	 * @param list<ReadableStop> $readableStops
	 * @return list<ShownStop> the stops whose client the user can read as well, in their order
	 */
	private function withReadableClients(array $readableStops): array
	{
		$clientIdsByType = [];
		foreach ($readableStops as $readable)
		{
			$clientIdsByType[$readable['stop']['clientType']][] = $readable['stop']['clientId'];
		}

		$names = [];
		foreach ($clientIdsByType as $type => $clientIds)
		{
			$names[$type] = $this->clientReader()->names($this->userId, (string)$type, $clientIds);
		}

		$shown = [];
		foreach ($readableStops as $readable)
		{
			$clientName = $names[$readable['stop']['clientType']][$readable['stop']['clientId']] ?? null;
			if ($clientName !== null)
			{
				$shown[] = $readable + ['clientName' => $clientName];
			}
		}

		return $shown;
	}
}
