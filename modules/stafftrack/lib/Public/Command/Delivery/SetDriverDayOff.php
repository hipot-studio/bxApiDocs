<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Intranet\UserService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DriverDayOffRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverDayOffImpact;
use Bitrix\StaffTrack\Internal\Service\Delivery\PastDateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\CancelledVisitRelease;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\IssuedStopReturn;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\UnissuedStopRelease;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;
use Bitrix\StaffTrack\Public\Provider\Delivery\RouteSettingsProvider;

/**
 * «Does not work on this day»: the driver loses every stop of the date that is not marked and is left out of the
 * distribution and the choice of a driver on that date. The unissued stops are taken off him
 * ({@see UnissuedStopRelease}), the issued ones leave his sheet ({@see IssuedStopReturn}); the mark and both steps are
 * one transaction. A marked stop stays with the driver.
 *
 * «Back to work» only removes the mark: the stops are not given back.
 *
 * @phpstan-import-type StoredStop from StopRepository
 */
class SetDriverDayOff
{
	private readonly RunRepository $runRepository;
	private readonly StopRepository $stopRepository;
	private readonly VisitRepository $visitRepository;
	private readonly DriverDayOffRepository $dayOffRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->runRepository = new RunRepository();
		$this->stopRepository = new StopRepository();
		$this->visitRepository = new VisitRepository();
		$this->dayOffRepository = new DriverDayOffRepository();
	}

	/**
	 * @param list<int> $expectedStopIds all the stops of the driver on the date the logist saw that are not marked,
	 *     the issued ones, the pinned ones and those of cancelled visits included; not read for «back to work»
	 * @return Result data `runId`, `driverId`, `isOff`, `returnedStopIds` — the issued stops that went to the plan,
	 *     `unassignedStopIds` — the unissued stops taken off the driver; errors
	 *     {@see DeliveryErrorCode::DRIVER_INVALID}, {@see DeliveryErrorCode::RUN_NOT_FOUND},
	 *     {@see DeliveryErrorCode::DATE_PAST} for both directions, {@see DeliveryErrorCode::BUSY},
	 *     {@see DeliveryErrorCode::STOP_CHANGED}
	 */
	public function execute(
		int $runId,
		int $driverId,
		bool $isOff,
		array $expectedStopIds,
		?string $expectedVersion = null,
	): Result
	{
		$result = new Result();

		$refusal = $this->driverRefusal($driverId, $isOff);
		if ($refusal !== null)
		{
			return $result->addError($refusal);
		}

		$run = $this->runRepository->get($runId);
		if ($run === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		return $this->executeOnRun($runId, $run['date'], $driverId, $isOff, $expectedStopIds, $expectedVersion);
	}

	/**
	 * The same by the date, as the settings of the routes set it: a date with the shared runs goes the way of
	 * {@see self::execute()}, a date without them has no stops, and only the mark is written or removed.
	 *
	 * @param list<int> $expectedStopIds as in {@see self::execute()}; a date without runs expects none
	 * @return Result data as in {@see self::execute()}, `runId` is null on a date without runs; errors as in
	 *     {@see self::execute()} but {@see DeliveryErrorCode::RUN_NOT_FOUND}
	 */
	public function executeOn(
		Date $date,
		int $driverId,
		bool $isOff,
		array $expectedStopIds,
		?string $expectedVersion = null,
	): Result
	{
		$result = new Result();

		$refusal = $this->driverRefusal($driverId, $isOff);
		if ($refusal !== null)
		{
			return $result->addError($refusal);
		}

		$refusal = (new PastDateRule())->refusal($date, $this->today());
		if ($refusal !== null)
		{
			return $result->addError($refusal);
		}

		if (!$this->runRepository->lockSharedDate($date))
		{
			return $result->addError(new Error('The date is held by another operation', DeliveryErrorCode::BUSY));
		}

		$this->useMasterOnly(true);
		try
		{
			$run = $this->runRepository->findShared($date);
			if ($run === null)
			{
				return $this->executeWithoutRun($date, $driverId, $isOff, $expectedStopIds, $expectedVersion);
			}
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->runRepository->unlockSharedDate($date);
		}

		// The run exists now. Release the date lock before taking the run lock on MySQL 5.6.
		return $this->executeOnRun($run['id'], $date, $driverId, $isOff, $expectedStopIds, $expectedVersion);
	}

	/** @param list<int> $expectedStopIds */
	private function executeWithoutRun(
		Date $date,
		int $driverId,
		bool $isOff,
		array $expectedStopIds,
		?string $expectedVersion,
	): Result
	{
		$result = new Result();
		if ($isOff && !$this->canMarkWithoutStops($date, $driverId))
		{
			return $result->addError(new Error('The driver is not an executor', DeliveryErrorCode::DRIVER_INVALID));
		}

		$emptyVersion = DriverDayOffImpact::forDriver([], $driverId)['version'];
		if ($isOff && ($expectedStopIds !== [] || ($expectedVersion !== null && $emptyVersion !== $expectedVersion)))
		{
			return $result->addError(
				new Error('The stops are changed by another operation', DeliveryErrorCode::STOP_CHANGED),
			);
		}

		if ($isOff)
		{
			$this->dayOffRepository->mark($date, $driverId, $this->userId);
		}
		else
		{
			$this->dayOffRepository->unmark($date, $driverId);
		}

		RunChangeNotifier::getInstance()->addDates($date);

		return $result->setData([
			'runId' => null,
			'driverId' => $driverId,
			'isOff' => $isOff,
			'returnedStopIds' => [],
			'unassignedStopIds' => [],
		]);
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runRepository->lock($runId);
	}

	protected function isIntranetUser(int $id): bool
	{
		return UserService::isIntranetUser($id);
	}

	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	protected function visitJournal(): VisitJournal
	{
		return new VisitJournal();
	}

	protected function cancelledVisitRelease(): CancelledVisitRelease
	{
		return new CancelledVisitRelease(stops: $this->stopRepository);
	}

	protected function issuedStopReturn(): IssuedStopReturn
	{
		return new IssuedStopReturn(stops: $this->stopRepository);
	}

	protected function isZoneExecutor(int $driverId): bool
	{
		return in_array($driverId, (new RouteSettingsProvider())->executorIds(), true);
	}

	private function canMarkWithoutStops(Date $date, int $driverId): bool
	{
		return isset($this->dayOffRepository->listOn($date, [$driverId])[$driverId]) || $this->isZoneExecutor($driverId);
	}

	private function driverRefusal(int $driverId, bool $isOff): ?Error
	{
		if ($driverId <= 0 || ($isOff && !$this->isIntranetUser($driverId)))
		{
			return new Error('The driver is not valid', DeliveryErrorCode::DRIVER_INVALID);
		}

		return null;
	}

	/**
	 * @param list<int> $expectedStopIds
	 */
	private function executeOnRun(
		int $runId,
		Date $date,
		int $driverId,
		bool $isOff,
		array $expectedStopIds,
		?string $expectedVersion = null,
	): Result
	{
		$result = new Result();

		$refusal = (new PastDateRule())->refusal($date, $this->today());
		if ($refusal !== null)
		{
			return $result->addError($refusal);
		}

		if (!$this->lockRuns($runId))
		{
			return $result->addError(new Error('The runs are held by another operation', DeliveryErrorCode::BUSY));
		}

		$this->useMasterOnly(true);
		try
		{
			$outcome = $isOff
				? $this->markHeld($runId, $date, $driverId, array_map('intval', $expectedStopIds), $expectedVersion)
				: $this->unmarkHeld($date, $driverId)
			;
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->runRepository->unlock($runId);
		}

		if ($outcome instanceof Error)
		{
			return $result->addError($outcome);
		}
		if ($outcome === null)
		{
			return $result->addError(
				new Error('The stops are changed by another operation', DeliveryErrorCode::STOP_CHANGED),
			);
		}

		RunChangeNotifier::getInstance()->addDates($date);

		return $result->setData([
			'runId' => $runId,
			'driverId' => $driverId,
			'isOff' => $isOff,
			'returnedStopIds' => $outcome['returnedStopIds'],
			'unassignedStopIds' => $outcome['unassignedStopIds'],
		]);
	}

	/**
	 * @param list<int> $expectedStopIds
	 * @return array{returnedStopIds: list<int>, unassignedStopIds: list<int>}|Error|null null when the stops of the driver
	 *     are not those the logist saw
	 */
	private function markHeld(
		int $runId,
		Date $date,
		int $driverId,
		array $expectedStopIds,
		?string $expectedVersion,
	): array|Error|null
	{
		$rows = array_values(array_filter(
			$this->stopRepository->listByRun($runId),
			static fn (array $stop): bool => $stop['driverId'] === $driverId,
		));
		if ($rows === [] && !$this->canMarkWithoutStops($date, $driverId))
		{
			return new Error('The driver is not an executor', DeliveryErrorCode::DRIVER_INVALID);
		}

		$stops = array_values(array_filter($rows, static fn (array $stop): bool => $stop['deliveryStatus'] === null));

		$stopIds = array_column($stops, 'id');
		sort($stopIds);
		$expectedStopIds = array_values(array_unique($expectedStopIds));
		sort($expectedStopIds);
		if ($stopIds !== $expectedStopIds)
		{
			return null;
		}

		$issued = [];
		$unissued = [];
		foreach ($stops as $stop)
		{
			if ($stop['issueId'] === null)
			{
				$unissued[] = $stop;
			}
			else
			{
				$issued[] = $stop;
			}
		}

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$visitIds = array_values(array_filter(array_column($stops, 'visitId')));
			$states = $this->visitRepository->lockActiveStatesByIds($visitIds);
			if (
				$expectedVersion !== null
				&& DriverDayOffImpact::forDriver($rows, $driverId, $states)['version'] !== $expectedVersion
			)
			{
				$connection->rollbackTransaction();

				return null;
			}
			$this->dayOffRepository->mark($date, $driverId, $this->userId);

			$released = 0;
			if ($unissued !== [])
			{
				$released = (new UnissuedStopRelease(
					$this->stopRepository,
					$this->visitRepository,
					$this->visitJournal(),
					$this->cancelledVisitRelease(),
				))->release($runId, $driverId, $unissued, $this->userId);
			}

			$returned = $this->issuedStopReturn()->returnHeld($runId, $date->format('Y-m-d'), $issued, $this->userId);

			if (
				$expectedVersion !== null
				&& ($released !== count($unissued) || !$this->issuedStopsReleased($issued, $returned))
			)
			{
				$connection->rollbackTransaction();

				return null;
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return ['returnedStopIds' => $returned, 'unassignedStopIds' => array_column($unissued, 'id')];
	}

	/**
	 * @param list<StoredStop> $issued
	 * @param list<int> $returned
	 */
	private function issuedStopsReleased(array $issued, array $returned): bool
	{
		// A cancelled visit leaves the plan entirely. Any other stop missing from the result changed concurrently.
		foreach (array_diff(array_column($issued, 'id'), $returned) as $id)
		{
			if ($this->stopRepository->get($id) !== null)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @return array{returnedStopIds: list<int>, unassignedStopIds: list<int>}
	 */
	private function unmarkHeld(Date $date, int $driverId): array
	{
		$this->dayOffRepository->unmark($date, $driverId);

		return ['returnedStopIds' => [], 'unassignedStopIds' => []];
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
