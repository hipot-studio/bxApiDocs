<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Timeman\ExecutorScheduleService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;

/**
 * What a distribution of a date works on: the stops of the shared runs of the date, the zones, the activities of the
 * stops that are deleted or that the manager cancelled and the candidates of the points without the drivers
 * unavailable on the date. A stop of a cancelled activity is read as pinned, whatever it is in the runs: neither
 * a distribution nor its dialog places it, and it loads its driver. The caller chooses the connection: a command reads
 * on the master.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type StoredZone from ZoneRepository
 * @phpstan-import-type DeliveryActivity from DeliveryActivitySource
 * @phpstan-type DriverFacts array{
 *     unavailable: array<int, true>,
 *     fired: array<int, true>,
 *     scheduleUnavailable: array<int, true>,
 *     windows: array<int, array{from: int, to: int}>,
 *     localWindows: array<int, array{?int, ?int}>,
 * }
 * @phpstan-type DistributionInput array{
 *     stops: list<StoredStop>,
 *     zones: list<StoredZone>,
 *     deletedActivityIds: array<int, true>,
 *     unavailableOnDateActivityIds: array<int, true>,
 *     inactiveActivityIds: array<int, true>,
 *     cancelledActivityIds: array<int, true>,
 *     pool: CandidatePool,
 *     driverFacts: DriverFacts,
 * }
 */
class DistributionInputReader
{
	public function __construct(
		private readonly DeliveryActivitySource $activities,
		private readonly DriverAvailability $availability = new DriverAvailability(),
		private readonly StopRepository $stops = new StopRepository(),
		private readonly ZoneRepository $zones = new ZoneRepository(),
		private readonly ExecutorScheduleService $schedules = new ExecutorScheduleService(),
		private readonly ?int $dispatcherId = null,
	)
	{
	}

	/**
	 * Reads the input of a distribution of the shared runs of the date.
	 *
	 * @return DistributionInput stops by identifier; the cancelled activities by identifier, ascending
	 */
	public function read(int $runId, Date $date): array
	{
		$stops = $this->stops->listByRun($runId);
		$zones = $this->zones->listAll();
		$drivers = $this->readDriverFacts($zones, $date);
		$activityIds = self::activityIdsOf($stops);
		$activities = $activityIds === [] ? [] : $this->activities->getByIds(array_keys($activityIds));
		$activityScope = self::activityScope($date, $activityIds, $activities);

		return [
			'stops' => $this->withCancelledPinned($stops, $activityScope['cancelledActivityIds']),
			'zones' => $zones,
			'deletedActivityIds' => array_diff_key($activityIds, $activities),
			...$activityScope,
			'driverFacts' => $drivers,
			'pool' => new CandidatePool(
				$zones,
				$drivers['unavailable'] + $drivers['scheduleUnavailable'],
				$drivers['fired'],
				scheduleUnavailable: $drivers['scheduleUnavailable'],
			),
		];
	}

	/**
	 * @param list<StoredZone> $zones
	 * @return DriverFacts
	 */
	public function readDriverFacts(array $zones, Date $date): array
	{
		$driverIds = [];
		foreach ($zones as $zone)
		{
			$driverIds += array_fill_keys($zone['driverIds'], true);
		}

		$availability = $this->availability->availabilityOn(array_keys($driverIds), $date);
		$firedIds = $availability['firedIds'];
		ksort($firedIds);
		$unavailable = array_fill_keys(array_keys($availability['absences']), true) + $firedIds;
		ksort($unavailable);
		$scheduleUnavailable = [];
		$windows = [];
		$localWindows = [];
		$midnight = DateTime::createFromTimestamp($date->getTimestamp());
		$offset = (int)\CTimeZone::GetOffset($this->dispatcherId, false, $midnight);
		$eligibleIds = array_keys(array_diff_key($driverIds, $unavailable));
		$this->schedules->prime($eligibleIds, $date);
		foreach ($eligibleIds as $driverId)
		{
			$schedule = $this->schedules->forPlanner($driverId, $date, $offset, $this->dispatcherId);
			if ($schedule['from'] !== null && $schedule['to'] !== null)
			{
				$windows[$driverId] = ['from' => $schedule['from'], 'to' => $schedule['to']];
				// Issued routes can use a different clock from the dispatcher's.
				$local = $this->schedules->forExecutor($driverId, $date);
				$localWindows[$driverId] = [$local['from'] ?? null, $local['to'] ?? null];
			}
			elseif (!in_array($schedule['state'], ['not_assigned', 'unavailable'], true))
			{
				$scheduleUnavailable[$driverId] = true;
			}
		}

		return [
			'unavailable' => $unavailable,
			'fired' => $firedIds,
			'scheduleUnavailable' => $scheduleUnavailable,
			'windows' => $windows,
			'localWindows' => $localWindows,
		];
	}

	/**
	 * @param list<StoredStop> $stops
	 * @return array<int, true>
	 */
	public static function activityIdsOf(array $stops): array
	{
		$activityIds = [];
		foreach ($stops as $stop)
		{
			if ($stop['visitId'] !== null)
			{
				$activityIds[$stop['visitId']] = true;
			}
		}

		return $activityIds;
	}

	/**
	 * @param array<int, true> $activityIds of the run
	 * @param array<int, DeliveryActivity> $activities by identifier
	 * @return array{
	 *     cancelledActivityIds: array<int, true>,
	 *     unavailableOnDateActivityIds: array<int, true>,
	 *     inactiveActivityIds: array<int, true>,
	 * }
	 */
	public static function activityScope(Date $date, array $activityIds, array $activities): array
	{
		$cancelled = [];
		$unavailable = $activityIds;
		$inactive = $activityIds;
		$dateKey = $date->format('Y-m-d');
		foreach ($activities as $activityId => $activity)
		{
			if ($activity['isCancelled'] ?? false)
			{
				$cancelled[$activityId] = true;
			}

			if (!($activity['isActivityDeleted'] ?? false) && $activity['date']->format('Y-m-d') === $dateKey)
			{
				unset($unavailable[$activityId]);
			}
			if (!($activity['isActivityDeleted'] ?? false) && !isset($cancelled[$activityId]))
			{
				unset($inactive[$activityId]);
			}
		}

		ksort($cancelled);
		ksort($unavailable);
		ksort($inactive);

		return [
			'cancelledActivityIds' => $cancelled,
			'unavailableOnDateActivityIds' => $unavailable,
			'inactiveActivityIds' => $inactive,
		];
	}

	/**
	 * @param list<StoredStop> $stops
	 * @param array<int, true> $cancelledActivityIds
	 * @return list<StoredStop>
	 */
	private function withCancelledPinned(array $stops, array $cancelledActivityIds): array
	{
		foreach ($stops as $index => $stop)
		{
			if ($stop['visitId'] !== null && isset($cancelledActivityIds[$stop['visitId']]))
			{
				$stops[$index]['isPinned'] = true;
			}
		}

		return $stops;
	}
}
