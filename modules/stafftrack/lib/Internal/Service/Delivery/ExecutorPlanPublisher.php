<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Integration\Intranet\UserService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorEffectRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorPlanRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorPlanRevisionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;

/**
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type Snapshot from ExecutorPlanRevisionRepository
 * @phpstan-type PlanPoint array{int, int, int, ?int, ?int}
 */
final class ExecutorPlanPublisher
{
	public const EFFECT_TYPE = 'plan_notification';
	public const KIND_ISSUED = 'issued';
	public const KIND_CHANGED = 'changed';

	/** @var (\Closure(int): bool)|null */
	private readonly ?\Closure $isActive;
	/** @var (\Closure(int): bool)|null */
	private readonly ?\Closure $dealExists;

	/**
	 * @param (\Closure(int): bool)|null $isActive
	 * @param (\Closure(int): bool)|null $dealExists
	 */
	public function __construct(
		private readonly ExecutorMobileAvailability $availability = new ExecutorMobileAvailability(),
		private readonly PortalDeliveryCalendar $calendar = new PortalDeliveryCalendar(),
		?\Closure $isActive = null,
		?\Closure $dealExists = null,
	)
	{
		$this->isActive = $isActive;
		$this->dealExists = $dealExists;
	}

	public function calendar(): PortalDeliveryCalendar
	{
		return $this->calendar;
	}

	public function isMobilePlanAvailableOnPortal(): bool
	{
		return $this->availability->isPortalAvailable();
	}

	/**
	 * Read mobile availability before acquiring the run lock.
	 *
	 * @param list<int> $driverIds
	 * @return array<int, bool> every checked driver and their mobile availability
	 */
	public function prepareDrivers(array $driverIds): array
	{
		return array_fill_keys($this->filterMobileDrivers($driverIds), true) + array_fill_keys($driverIds, false);
	}

	/**
	 * @param list<int> $driverIds
	 * @return list<int>
	 */
	private function filterMobileDrivers(array $driverIds): array
	{
		return $this->availability->filterAvailable($driverIds);
	}

	/**
	 * @param list<int> $driverIds
	 * @return list<int>
	 */
	private function filterActiveDrivers(array $driverIds): array
	{
		if ($this->isActive !== null)
		{
			return array_values(array_filter($driverIds, $this->isActive));
		}

		return $driverIds !== [] && Loader::includeModule('intranet')
			? UserService::filterActiveRealUsers($driverIds)
			: []
		;
	}

	/**
	 * Validate the selected sheets against the data that will be published. Legacy sheets pass through unchanged.
	 *
	 * @param list<StoredStop> $stops
	 * @param list<int> $mobileDrivers
	 * @return array<int, Error>
	 */
	public function validateSheets(array $stops, array $mobileDrivers, Date $date): array
	{
		if ($date->format('Y-m-d') < $this->calendar->today())
		{
			return [];
		}

		$activeDrivers = array_fill_keys($this->filterActiveDrivers($mobileDrivers), true);
		$errors = [];
		foreach (array_diff($mobileDrivers, array_keys($activeDrivers)) as $driverId)
		{
			$errors[$driverId] = new Error('The driver is not active', DeliveryErrorCode::DRIVER_INVALID);
		}

		if ($activeDrivers === [])
		{
			return $errors;
		}

		$stops = array_filter($stops, static fn (array $stop): bool => isset($activeDrivers[$stop['driverId']]));
		$visits = (new VisitRepository())->getByIds(array_values(array_filter(array_column($stops, 'visitId'))));
		foreach ($stops as $stop)
		{
			$visit = $visits[$stop['visitId']] ?? null;
			if (
				$visit === null
				|| $visit['state'] !== VisitRepository::STATE_ACTIVE
				|| $visit['activityId'] === null
				|| $visit['isActivityDeleted']
				|| $visit['cancelledBy'] !== null
				|| ExecutorEligibility::hasCoordinates($visit['latitude'], $visit['longitude'])
			)
			{
				continue;
			}

			$errors[(int)$stop['driverId']] = new Error(
				'The visit has no valid coordinates',
				DeliveryErrorCode::FIELD_INVALID,
				['field' => 'address', 'stopId' => $stop['id'], 'driverId' => $stop['driverId']],
			);
		}

		return $errors;
	}

	/**
	 * Called inside the issue transaction with the runs locked.
	 *
	 * @param list<StoredStop> $stops
	 * @param list<int> $newStopIds
	 * @param list<int> $mobileDrivers
	 * @return list<int> effects due today
	 */
	public function recordIssue(
		Date $date,
		int $issuerId,
		array $stops,
		array $newStopIds,
		array $mobileDrivers,
	): array
	{
		$day = $date->format('Y-m-d');
		$today = $this->calendar->today();
		if ($day < $today)
		{
			return [];
		}

		sort($mobileDrivers, SORT_NUMERIC);
		$activeDrivers = array_fill_keys($this->filterActiveDrivers($mobileDrivers), true);
		if ($activeDrivers === [])
		{
			return [];
		}

		$newStops = array_fill_keys($newStopIds, true);
		$issues = [];
		foreach ($stops as $stop)
		{
			if (
				$stop['visitId'] !== null
				&& $stop['driverId'] !== null
				&& isset($activeDrivers[$stop['driverId']], $newStops[$stop['id']])
			)
			{
				$issues[] = [
					'visitId' => $stop['visitId'],
					'stopId' => $stop['id'],
					'runId' => $stop['runId'],
					'driverId' => $stop['driverId'],
					'issuerId' => $issuerId,
					'planDate' => $date,
					'issuedAt' => DateTime::createFromTimestamp($this->calendar->timestamp()),
				];
			}
		}
		(new ExecutorPlanRepository())->recordIssues($issues);

		$snapshots = $this->publishPlans(array_keys($activeDrivers), $date, $day);

		return $day === $today ? array_column($snapshots, 'effectId') : [];
	}

	/**
	 * The revision locks and outbox rows must be written in the caller's transaction.
	 *
	 * @param list<int> $actorIds
	 * @return array<int, Snapshot>
	 */
	public function publishBatch(array $actorIds, Date $date): array
	{
		$day = $date->format('Y-m-d');
		if ($day < $this->calendar->today())
		{
			return [];
		}

		$available = $this->filterActiveDrivers($this->filterMobileDrivers($actorIds));

		return $available === [] ? [] : $this->publishPlans($available, $date, $day);
	}

	/**
	 * @param list<int> $actorIds
	 * @return array<int, Snapshot>
	 */
	private function publishPlans(array $actorIds, Date $date, string $day): array
	{
		$revisions = new ExecutorPlanRevisionRepository();
		$previous = $revisions->lockMany($actorIds, $date, DateTime::createFromTimestamp($this->calendar->timestamp()));
		$points = $this->pointsByDriver($actorIds, $date, $day);
		$snapshots = [];
		$changed = [];
		$empty = [];
		$superseded = [];
		foreach ($actorIds as $actorId)
		{
			$stored = $previous[$actorId];
			$plan = $points[$actorId] ?? [];
			$count = count($plan);
			if ($stored['revision'] === 0 && $count === 0)
			{
				$empty[] = $stored['id'];

				continue;
			}

			$digest = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
			$effectId = $stored['effectId'];
			if ($digest === $stored['digest'] && $effectId !== null)
			{
				$snapshots[$actorId] = [
					'date' => $day, 'revision' => $stored['revision'], 'count' => $stored['count'], 'effectId' => $effectId,
				];

				continue;
			}

			$revision = $stored['revision'] + 1;
			$kind = $revision === 1 ? self::KIND_ISSUED : self::KIND_CHANGED;
			$operation = implode('|', [$actorId, $day, $revision, $kind]);
			$changed[$operation] = ['actorId' => $actorId, 'revision' => $revision, 'digest' => $digest, 'count' => $count];
			if ($effectId !== null)
			{
				$superseded[] = $effectId;
			}
		}

		$revisions->discardUnpublished($empty);
		if ($changed === [])
		{
			return $snapshots;
		}

		$effects = new ExecutorEffectRepository();
		$effectIds = $effects->enqueuePlanBatch(
			self::EFFECT_TYPE,
			array_keys($changed),
			DateTime::createFromTimestamp($this->calendar->planNotificationTime($day)),
		);
		$updates = [];
		foreach ($changed as $operation => $change)
		{
			['actorId' => $actorId, 'revision' => $revision, 'count' => $count, 'digest' => $digest] = $change;
			$effectId = $effectIds[$operation];
			$updates[$previous[$actorId]['id']] = compact('revision', 'digest', 'count', 'effectId');
			$snapshots[$actorId] = ['date' => $day, 'revision' => $revision, 'count' => $count, 'effectId' => $effectId];
		}

		$revisions->saveMany($updates);
		$effects->supersedePlanNotifications($superseded);

		return $snapshots;
	}

	/**
	 * @param list<int> $actorIds
	 * @return array<int, list<PlanPoint>>
	 */
	private function pointsByDriver(array $actorIds, Date $date, string $day): array
	{
		$stops = (new StopRepository())->listIssuedForDriversOn($actorIds, $date);
		$visits = (new VisitRepository())->getByIds(array_values(array_filter(array_column($stops, 'visitId'))));
		if ($visits === [])
		{
			return [];
		}

		$deals = $this->existingDeals(array_values(array_unique(array_column($visits, 'dealId'))));
		$issues = (new ExecutorPlanRepository())->findIssuesForStops($stops);
		$eligibility = new ExecutorEligibility($this->calendar);
		$eligible = [];
		foreach ($stops as $stop)
		{
			$actorId = $stop['driverId'];
			if ($actorId === null)
			{
				continue;
			}

			$visitId = $stop['visitId'];
			$visit = $visits[$visitId] ?? null;
			$issuedAt = $issues[$stop['id']]['firstIssuedAt'] ?? null;
			if (
				$visit !== null
				&& $issuedAt !== null
				&& $eligibility->isTimelyIssue($day, $issuedAt)
				&& $eligibility->isLive($stop, $visit, $actorId, $day, isset($deals[$visit['dealId']]))
			)
			{
				$eligible[$actorId][$stop['runId']][] = $stop + ['issuedVisitId' => $visit['id']];
			}
		}

		$points = [];
		$order = new ListOrder();
		foreach ($eligible as $actorId => $runs)
		{
			ksort($runs, SORT_NUMERIC);
			foreach ($runs as $runId => $runStops)
			{
				foreach ($order->sort($runStops) as $stop)
				{
					$visit = $visits[$stop['issuedVisitId']];
					$points[$actorId][] = [$runId, $stop['id'], $visit['id'], $visit['windowFrom'], $visit['windowTo']];
				}
			}
		}

		return $points;
	}

	/**
	 * @param list<int> $dealIds
	 * @return array<int, true>
	 */
	private function existingDeals(array $dealIds): array
	{
		if ($this->dealExists !== null)
		{
			return array_fill_keys(array_filter($dealIds, $this->dealExists), true);
		}
		if (!Loader::includeModule('crm'))
		{
			throw new \RuntimeException('CRM is unavailable while reading an executor plan');
		}

		return (new DealReader())->existingIds($dealIds);
	}
}
