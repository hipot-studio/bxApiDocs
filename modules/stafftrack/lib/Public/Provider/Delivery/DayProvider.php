<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Timeman\ExecutorScheduleService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopExclusionRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverMarks;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverRoster;
use Bitrix\StaffTrack\Internal\Service\Delivery\Filter\FilterCriteria;
use Bitrix\StaffTrack\Internal\Service\Delivery\PassedMatcher;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;

/**
 * A day of the deliveries section by its date, in one answer for the panel and the map: the shared runs of the date
 * as {@see RunProvider::get()} gives them, or none; the active visits of a date before today that have no stop
 * ({@see RunProvider::looseVisits()}), numbered after the stops without a driver; and the issued stops of an issued
 * day not after today whose driver left a mark within the radius of {@see PassedMatcher} on the date. Nothing is
 * synced or written: the runs of a date are synced by {@see \Bitrix\StaffTrack\Public\Command\Delivery\OpenRun}.
 *
 * A link to a visit opens the day of its date on its stop ({@see self::locate()}).
 *
 * The date goes out as `YYYY-MM-DD`.
 *
 * @phpstan-import-type Run from RunProvider
 * @phpstan-import-type RunStop from RunProvider
 * @phpstan-import-type RosterDriver from DriverRoster
 * @phpstan-import-type MatchedVisit from VisitSearchProvider
 * @phpstan-type Day array{
 *     date: string,
 *     run: Run|null,
 *     looseVisits: list<RunStop>,
 *     passedStopIds: list<int>,
 *     drivers: list<RosterDriver>,
 *     dayOffDriverIds?: list<int>,
 *     matched?: list<MatchedVisit>,
 * }
 * @phpstan-type VisitPlace array{date: string, stopId: int|null}
 */
class DayProvider
{
	private const DATE_FORMAT = 'Y-m-d';

	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @param bool $fromMaster the day was changed just now and is read on the master, as
	 *     {@see RunProvider::getFromMaster()} reads the runs
	 * @param bool $withDrivers read the roster for the map panel on dates with visits
	 * @return Day
	 */
	public function get(Date $date, bool $fromMaster = false, bool $withDrivers = true): array
	{
		if (!$fromMaster)
		{
			return $this->read($date, $withDrivers);
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			return $this->read($date, $withDrivers);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * @return Day
	 */
	public function getMatching(
		Date $date,
		FilterCriteria $criteria,
		bool $fromMaster = false,
		bool $withDrivers = true,
	): array
	{
		if ($criteria->isEmpty())
		{
			return $this->get($date, $fromMaster, $withDrivers);
		}

		if ($fromMaster)
		{
			Application::getInstance()->getConnectionPool()->useMasterOnly(true);
		}

		try
		{
			$day = $this->read($date, $withDrivers, includeAllLooseVisits: true);
			$day['matched'] = (new VisitSearchProvider($this->userId))->matchDay($date, $criteria, $day['passedStopIds']);

			return $day;
		}
		finally
		{
			if ($fromMaster)
			{
				Application::getInstance()->getConnectionPool()->useMasterOnly(false);
			}
		}
	}

	/**
	 * The date of an active visit and its stop. A visit without a stop is shown on a past date without a row, and a
	 * date not yet synced gets its stop when it is opened. A visit the logist removed from its date is not on the date.
	 * No data of the deal is given, so the rights to it are not checked.
	 *
	 * @return VisitPlace|null null when the visit is not active — a draft, cancelled or deleted one — or is removed
	 *     from its date
	 */
	public function locate(int $visitId): ?array
	{
		$date = $this->activitySource()->activityDatesByIds([$visitId])[$visitId] ?? null;
		if ($date === null)
		{
			return null;
		}

		$stop = $this->activityStopProvider()->getByActivityIds([$visitId])[$visitId] ?? null;
		if ($stop !== null)
		{
			return ['date' => $date, 'stopId' => $stop['stopId']];
		}

		$isExcluded = $this->stopExclusionRepository()->activityIdsOn(
			new Date($date, self::DATE_FORMAT),
			[$visitId],
		) !== [];

		return $isExcluded ? null : ['date' => $date, 'stopId' => null];
	}

	protected function runProvider(): RunProvider
	{
		return new RunProvider($this->userId);
	}

	protected function runRepository(): RunRepository
	{
		return new RunRepository();
	}

	protected function driverMarks(): DriverMarks
	{
		return new DriverMarks();
	}

	protected function activitySource(): DeliveryActivitySource
	{
		return DeliveryActivitySourceFactory::create();
	}

	protected function activityStopProvider(): ActivityStopProvider
	{
		return new ActivityStopProvider($this->userId);
	}

	protected function stopExclusionRepository(): StopExclusionRepository
	{
		return new StopExclusionRepository();
	}

	protected function driverRoster(): DriverRoster
	{
		return new DriverRoster();
	}

	protected function executorSchedules(): ExecutorScheduleService
	{
		return new ExecutorScheduleService();
	}

	/**
	 * Today in the time zone of the user.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	/**
	 * @return Day
	 */
	private function read(Date $date, bool $withDrivers, bool $includeAllLooseVisits = false): array
	{
		$day = $date->format(self::DATE_FORMAT);
		$today = $this->today()->format(self::DATE_FORMAT);
		$runProvider = $this->runProvider();

		$sharedRun = $this->runRepository()->findShared($date);
		$run = $sharedRun === null ? null : $runProvider->get($sharedRun['id']);
		$looseVisits = $includeAllLooseVisits || $day < $today
			? $runProvider->looseVisits($date, $includeAllLooseVisits)
			: [];
		$hasVisits = ($run['groups'] ?? []) !== [] || $looseVisits !== [];
		$drivers = $withDrivers && $hasVisits ? $this->driverRoster()->listedOn($date) : [];
		$driverIds = [];
		foreach ($drivers as $driver)
		{
			if (!isset($driver['absence']))
			{
				$driverIds[$driver['id']] = true;
			}
		}
		foreach ($run['groups'] ?? [] as $group)
		{
			if ($group['driverId'] !== null && $group['absence'] === null)
			{
				$driverIds[$group['driverId']] = true;
			}
		}
		$dayOffIds = $this->executorSchedules()->dayOffIdsForViewer(array_keys($driverIds), $date);

		$result = [
			'date' => $day,
			'run' => $run,
			'looseVisits' => $this->numberedAfterDriverless($looseVisits, $run),
			'passedStopIds' => $run !== null && $day <= $today ? $this->passedStopIds($run, $date) : [],
			'drivers' => $drivers,
		];
		if ($dayOffIds !== [])
		{
			$result['dayOffDriverIds'] = $dayOffIds;
		}

		return $result;
	}

	/**
	 * The visits without a stop join the stops without a driver: their numbers follow those of the group.
	 *
	 * @param list<RunStop> $looseVisits
	 * @param Run|null $run
	 * @return list<RunStop>
	 */
	private function numberedAfterDriverless(array $looseVisits, ?array $run): array
	{
		$driverlessCount = 0;
		foreach ($run['groups'] ?? [] as $group)
		{
			if ($group['driverId'] === null)
			{
				$driverlessCount = $group['stopCount'];
			}
		}

		foreach ($looseVisits as &$looseVisit)
		{
			$looseVisit['number'] += $driverlessCount;
		}
		unset($looseVisit);

		return $looseVisits;
	}

	/**
	 * The marks of every driver of the issued stops are read at once; a stop the user may not see the place of has no
	 * coordinates and is passed by nobody.
	 *
	 * @param Run $run
	 * @return list<int>
	 */
	private function passedStopIds(array $run, Date $date): array
	{
		$locatedStops = [];
		foreach ($run['groups'] as $group)
		{
			foreach ($group['stops'] as $stop)
			{
				if (
					$stop['issued']
					&& $stop['driverId'] !== null
					&& $stop['latitude'] !== null
					&& $stop['longitude'] !== null
				)
				{
					$locatedStops[] = [$stop['id'], $stop['driverId'], $stop['latitude'], $stop['longitude']];
				}
			}
		}

		if ($locatedStops === [])
		{
			return [];
		}

		$marks = $this->driverMarks()->read(array_values(array_unique(array_column($locatedStops, 1))), $date);
		$matcher = new PassedMatcher();

		$passedStopIds = [];
		foreach ($locatedStops as [$stopId, $driverId, $latitude, $longitude])
		{
			if ($matcher->isPassed($latitude, $longitude, $marks[$driverId] ?? []))
			{
				$passedStopIds[] = $stopId;
			}
		}

		return $passedStopIds;
	}
}
