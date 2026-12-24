<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Crm\ClientReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Integration\Timeman\ExecutorScheduleService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\DriverAvailability;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverZoneCoverage;
use Bitrix\StaffTrack\Internal\Service\Delivery\PastDateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\BestPlace;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\CandidatePlaces;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanInputReader;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RouteStopAccess;
use Bitrix\StaffTrack\Internal\Service\Delivery\UserCards;
use Bitrix\StaffTrack\Internal\Service\Delivery\ZoneGeometry;

/**
 * The drivers a stop may be given to by hand, in the order the menu of the driver shows them: the drivers of the zones
 * the stop is in first, the absent among them as well, then the drivers of the other zones from the nearest zone on.
 * Every driver of a zone is offered but the fired; an absent one carries the badge of his absence on the date of the
 * stop. Drivers in the same place go in the order of the drivers: by zone identifier, then in the order they were
 * added to the zone.
 *
 * A driver is as far as the nearest of his zones. A stop without coordinates is in no zone and measures nothing: its
 * drivers go in the order of the drivers. The count of a driver is of his stops in the shared runs of the date.
 *
 * The place of a stop belongs to its delivery activity, not to the deal: the drivers are offered whatever the user
 * can read of the deal and the client in CRM. A stop without an activity keeps the place the registry of the clients
 * gave it: unless the user can read both its deal and its client, it is measured as a stop without coordinates.
 *
 * With the routing on, a driver the stop may be given to has `route`: what the choice does to his route, counted for
 * the best place of the stop in it (PRD SC-3, Д-10; {@see CandidatePlaces}), and the stop takes that place when he is
 * chosen. By roads every such driver has it; by the straight line only a route with a start base does (design 10.3).
 * The current driver, an absent driver, an issued stop, a stop with a hidden place or without road time, and a past
 * date have none. A driver's preview requires access to planned hours and to the places already on the route.
 * Missing road data is awaited for as long as the page waits for its plan (PRD SC-1g, И-6).
 * Until it arrives, no driver has `route` either.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type StoredZone from ZoneRepository
 * @phpstan-import-type Place from BestPlace
 * @phpstan-type DriverPlace array{inZone: bool, distanceMeters: int|null, order: int}
 * @phpstan-type StopCandidate array{
 *     id: int,
 *     name: string,
 *     avatar: string|null,
 *     inZone: bool,
 *     distanceMeters: int|null,
 *     stopCount: int,
 *     absence: array{kind: string, dateTo: string}|null,
 *     route?: Place,
 * }
 */
class StopCandidatesProvider
{
	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * Returns the drivers the stop may be given to by hand.
	 *
	 * @return Result data `{drivers: list<StopCandidate>}` in the order of the menu, dateTo of an absence is its last
	 *     day, 'Y-m-d'; error {@see DeliveryErrorCode::RUN_NOT_FOUND} when there is no such stop
	 */
	public function get(int $stopId): Result
	{
		$result = new Result();

		$stop = $this->stopRepository()->get($stopId);
		if ($stop === null)
		{
			return $result->addError(new Error('The stop is not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		$isPlaceShown = $this->hiddenPlaceIds([$stop]) === [];
		$places = $this->placesOf(
			$this->zoneRepository()->listAll(),
			$isPlaceShown ? $stop['latitude'] : null,
			$isPlaceShown ? $stop['longitude'] : null,
		);
		if ($places === [])
		{
			return $result->setData(['drivers' => []]);
		}

		$availability = $this->availability()->availabilityOn(array_keys($places), $stop['deliveryDate']);
		$places = array_diff_key($places, $availability['firedIds']);
		uasort(
			$places,
			static fn (array $left, array $right): int => self::orderKey($left) <=> self::orderKey($right),
		);

		$cards = $this->userCards()->get(array_keys($places));
		$stopCounts = $this->stopCountsOn($stop['deliveryDate']);
		$choosableIds = [];
		foreach (array_keys($places) as $driverId)
		{
			if ($driverId !== $stop['driverId'] && !isset($availability['absences'][$driverId]))
			{
				$choosableIds[] = $driverId;
			}
		}
		$routes = $isPlaceShown ? $this->routesOf($stop, $choosableIds) : [];

		$drivers = [];
		foreach ($places as $driverId => $place)
		{
			$absence = $availability['absences'][$driverId] ?? null;
			$avatar = $cards[$driverId]['avatar'] ?? '';
			$driver = [
				'id' => $driverId,
				'name' => $cards[$driverId]['name'] ?? '',
				'avatar' => $avatar === '' ? null : $avatar,
				'inZone' => $place['inZone'],
				'distanceMeters' => $place['distanceMeters'],
				'stopCount' => $stopCounts[$driverId] ?? 0,
				'absence' => $absence === null ? null : ['kind' => $absence['kind'], 'dateTo' => $absence['dateTo']],
			];
			if (isset($routes[$driverId]))
			{
				$driver['route'] = $routes[$driverId];
			}
			$drivers[] = $driver;
		}

		return $result->setData(['drivers' => $drivers]);
	}

	protected function stopRepository(): StopRepository
	{
		return new StopRepository();
	}

	protected function zoneRepository(): ZoneRepository
	{
		return new ZoneRepository();
	}

	protected function availability(): DriverAvailability
	{
		return new DriverAvailability();
	}

	protected function userCards(): UserCards
	{
		return new UserCards();
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function clientReader(): ClientReader
	{
		return new ClientReader();
	}

	protected function canViewPlannedHours(): bool
	{
		return (new ExecutorScheduleService())->canViewPlannedHours();
	}

	protected function routingMode(): RoutingMode
	{
		return (new RoutingModeProvider())->mode();
	}

	/**
	 * Only with the routing on.
	 */
	protected function inputReader(): DayPlanInputReader
	{
		return new DayPlanInputReader(dispatcherId: $this->userId);
	}

	/**
	 * Now in the time zone of the user.
	 */
	protected function now(): DateTime
	{
		return DateTime::createFromTimestamp(time() + $this->offset());
	}

	protected function offset(): int
	{
		return (int)\CTimeZone::GetOffset($this->userId);
	}

	/**
	 * What giving the stop to each of the drivers does to his route.
	 *
	 * @param StoredStop $stop
	 * @param list<int> $driverIds the drivers the stop may go to, other than its own
	 * @return array<int, Place> by driver id
	 */
	private function routesOf(array $stop, array $driverIds): array
	{
		if ($driverIds === [] || $stop['issueId'] !== null)
		{
			return [];
		}

		$mode = $this->routingMode();
		// Even the chosen position can depend on the private working hours.
		if (!$this->canViewPlannedHours())
		{
			return [];
		}

		$date = $stop['deliveryDate'];
		$now = $this->now();
		if ((new PastDateRule())->refusal($date, $now) !== null)
		{
			return [];
		}

		$runStops = $this->stopRepository()->listByRun($stop['runId']);
		$visibleDrivers = array_fill_keys($driverIds, true);
		$candidateStops = array_filter(
			$runStops,
			static fn (array $row): bool => isset($visibleDrivers[$row['driverId']]),
		);
		$hiddenIds = $this->hiddenPlaceIds($candidateStops);
		foreach ($candidateStops as $row)
		{
			if (isset($hiddenIds[$row['id']]))
			{
				unset($visibleDrivers[$row['driverId']]);
			}
		}
		if ($visibleDrivers === [])
		{
			return [];
		}

		$places = (new CandidatePlaces($this->inputReader()))->of(
			$stop,
			$runStops,
			array_keys($visibleDrivers),
			$mode === RoutingMode::Roads,
			DayRoutingProvider::DEADLINE_SECONDS,
			DayPlanInputReader::notBefore($date, $now),
			$this->offset(),
		);

		return array_filter($places ?? [], static fn (?array $place): bool => $place !== null);
	}

	/**
	 * @param array<int, StoredStop> $stops
	 * @return array<int, true> by stop id
	 */
	private function hiddenPlaceIds(array $stops): array
	{
		return (new RouteStopAccess($this->dealReader(), $this->clientReader()))->hiddenIds($this->userId, $stops);
	}

	/**
	 * Every driver of the zones with where he is from the point: in a zone of the point or how far from the nearest of
	 * his zones. Each zone is measured once.
	 *
	 * @param list<StoredZone> $zones by identifier, the drivers of each in the order they were added
	 * @return array<int, DriverPlace> driver id => place, in the order of the drivers
	 */
	private function placesOf(array $zones, ?float $latitude, ?float $longitude): array
	{
		$geometry = new ZoneGeometry();
		$coverage = new DriverZoneCoverage($zones, $geometry);
		$places = [];
		foreach ($zones as $zone)
		{
			if ($zone['driverIds'] === [])
			{
				continue;
			}

			$distance = null;
			if ($latitude !== null && $longitude !== null)
			{
				/** @var list<list<array{float|int, float|int}>> $parts saved by the zone command after validation */
				$parts = $zone['parts'];
				$distance = $coverage->isInZone($zone, $latitude, $longitude)
					? 0
					: $geometry->distanceInMeters($parts, $latitude, $longitude)
				;
			}

			foreach ($zone['driverIds'] as $driverId)
			{
				$place = $places[$driverId] ?? null;
				if ($place === null)
				{
					$places[$driverId] = [
						'inZone' => $distance === 0,
						'distanceMeters' => $distance,
						'order' => count($places),
					];
				}
				elseif ($distance !== null && $distance < $place['distanceMeters'])
				{
					$places[$driverId]['inZone'] = $distance === 0;
					$places[$driverId]['distanceMeters'] = $distance;
				}
			}
		}

		return $places;
	}

	/**
	 * @return array<int, int> driver id => stops of the driver in the shared runs of the date
	 */
	private function stopCountsOn(Date $date): array
	{
		$counts = [];
		foreach ($this->stopRepository()->listByDate($date) as $stop)
		{
			if ($stop['driverId'] !== null)
			{
				$counts[$stop['driverId']] = ($counts[$stop['driverId']] ?? 0) + 1;
			}
		}

		return $counts;
	}

	/**
	 * The drivers of the zones of the point first, then the nearer zone first, then the order of the drivers.
	 *
	 * @param DriverPlace $place
	 * @return array{int, int, int}
	 */
	private static function orderKey(array $place): array
	{
		return [$place['inZone'] ? 0 : 1, $place['distanceMeters'] ?? 0, $place['order']];
	}
}
