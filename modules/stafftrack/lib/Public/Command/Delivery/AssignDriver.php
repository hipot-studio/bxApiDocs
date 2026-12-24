<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Intranet\UserService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ActivitySync;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryAnalytics;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverColors;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverGroupOrder;
use Bitrix\StaffTrack\Internal\Service\Delivery\IssuedGroupTail;
use Bitrix\StaffTrack\Internal\Service\Delivery\PastDateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\CandidatePlaces;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanInputReader;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\SheetNumbers;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\CancelledVisitRelease;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\IssuedStopReturn;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingMode;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingModeProvider;

/**
 * @phpstan-import-type StoredStop from StopRepository
 */
class AssignDriver
{
	private readonly StopRepository $stopRepository;
	private readonly RunRepository $runRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->stopRepository = new StopRepository();
		$this->runRepository = new RunRepository();
	}

	/**
	 * The driver the logist chose by hand pins the stop, and the logist is the one who set it. No driver is a choice
	 * only for a stop whose visit the manager cancelled: the visit leaves the deliveries
	 * ({@see CancelledVisitRelease}).
	 *
	 * A position is the place of the stop from the choice of the driver, after the issued stops at the start. A
	 * suggested position is checked against the current route before saving. Without a position, as on the drag onto
	 * the row of the driver, the stop
	 * takes its place by Д-10 counted on the stored roads of the date (PRD И-6): a stop without road time, its own
	 * row not counted yet as well, goes to the end of the part that is not issued (Д-8). Either place is protected as
	 * the order of the logist (Р23). For a straight-line route without a start, the
	 * stop goes by the rule of the list or last after the issued stops.
	 *
	 * An issued stop that is not marked is refused ({@see DeliveryErrorCode::STOP_ISSUED}) unless the logist asks to
	 * transfer it: then it returns to the plan ({@see IssuedStopReturn}) and goes to the new driver in one
	 * transaction, and a failed assignment leaves the stop issued to the former driver. The driver the logist saw is
	 * the expected one.
	 *
	 * @param int|null $position the stops of the group of the driver before the stop
	 * @param bool $returnIssued transfer an issued stop that is not marked
	 * @param int|null $expectedRunId the run the stop was selected on
	 * @return Result data `runId`
	 */
	public function execute(
		int $stopId,
		int $driverId,
		int $expectedDriverId,
		?int $position = null,
		bool $returnIssued = false,
		?int $expectedRunId = null,
	): Result
	{
		$result = new Result();

		$stop = $this->stopRepository->get($stopId);
		if ($stop === null)
		{
			return $result->addError(new Error('The stop is not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		$runId = $stop['runId'];
		if ($expectedRunId !== null && $runId !== $expectedRunId)
		{
			return $result->addError(new Error('The stop is changed by another operation', DeliveryErrorCode::STOP_CHANGED));
		}

		if ($driverId <= 0 && !$this->cancelledVisitRelease()->isCancelled($stop))
		{
			return $result->addError(new Error('The driver is not valid', DeliveryErrorCode::DRIVER_INVALID));
		}

		$refusal = (new PastDateRule())->refusal($stop['deliveryDate'], $this->today());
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
			$expectedDriverId = $expectedDriverId > 0 ? $expectedDriverId : null;
			$change = $driverId > 0
				? $this->assignHeld($stopId, $runId, $driverId, $expectedDriverId, $position, $returnIssued)
				: $this->releaseHeld($stopId, $runId, $expectedDriverId)
			;
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->unlockRuns($runId);
		}

		if ($change instanceof Error)
		{
			return $result->addError($change);
		}

		if ($change === null)
		{
			return $result->setData(['runId' => $runId]);
		}

		RunChangeNotifier::getInstance()->addDates($stop['deliveryDate']);

		if ($change)
		{
			$this->analytics()->driverChanged($this->userId, DeliveryAnalytics::HOW_PICKER);
		}

		return $result->setData(['runId' => $runId]);
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runRepository->lock($runId);
	}

	protected function unlockRuns(int $runId): void
	{
		$this->runRepository->unlock($runId);
	}

	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	protected function activitySource(): DeliveryActivitySource
	{
		return DeliveryActivitySourceFactory::create();
	}

	protected function visitJournal(): VisitJournal
	{
		return new VisitJournal();
	}

	protected function isIntranetUser(int $id): bool
	{
		return UserService::isIntranetUser($id);
	}

	protected function analytics(): DeliveryAnalytics
	{
		return new DeliveryAnalytics();
	}

	protected function cancelledVisitRelease(): CancelledVisitRelease
	{
		return new CancelledVisitRelease(stops: $this->stopRepository);
	}

	protected function issuedStopReturn(): IssuedStopReturn
	{
		return new IssuedStopReturn(stops: $this->stopRepository);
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

	private function assignHeld(
		int $stopId,
		int $runId,
		int $driverId,
		?int $expectedDriverId,
		?int $position,
		bool $returnIssued = false,
	): Error|bool|null
	{
		$stop = $this->stopRepository->get($stopId);
		if ($stop === null || $stop['runId'] !== $runId)
		{
			return new Error('The stop is changed by another operation', DeliveryErrorCode::STOP_CHANGED);
		}

		if ($stop['issueId'] !== null)
		{
			return $returnIssued
				? $this->transferIssued($stop, $driverId, $expectedDriverId, $position)
				: new Error('The stop is issued', DeliveryErrorCode::STOP_ISSUED)
			;
		}

		if ($this->isActivityDeleted($stop))
		{
			return new Error('The delivery activity is deleted', DeliveryErrorCode::ACTIVITY_DELETED);
		}

		if (!$this->isIntranetUser($driverId))
		{
			return new Error('The driver is not valid', DeliveryErrorCode::DRIVER_INVALID);
		}

		if ($stop['driverId'] === $driverId && $driverId === $expectedDriverId)
		{
			return null;
		}

		$reasonCode = $stop['reasonCode'] === ActivitySync::REASON_ADDRESS_NOT_FOUND
			? ActivitySync::REASON_ADDRESS_NOT_FOUND
			: null
		;
		$error = $this->saveDriver($stopId, $runId, $expectedDriverId, $driverId, $reasonCode, $position);
		if ($error !== null)
		{
			return $error;
		}

		// The new color of the driver shows on the other dates of the driver too
		if ((new DriverColors())->keepFor($stop['deliveryDate'], [$driverId]))
		{
			RunChangeNotifier::getInstance()->addAllDates();
		}

		if ($stop['visitId'] !== null)
		{
			// The stop had another driver or none: the logist assigned the driver, the entry of the history says so.
			$this->visitJournal()->record(
				$stop['visitId'],
				VisitJournal::TYPE_DRIVER_ASSIGNED,
				['driverId' => $driverId],
				$this->userId,
			);
		}

		return $stop['driverId'] !== null && !$stop['isPinned'];
	}

	/**
	 * The stop returns to the plan and takes the new driver in one transaction: the stop must be what the logist saw,
	 * and an error of the assignment takes the return back.
	 *
	 * @param StoredStop $stop
	 */
	private function transferIssued(array $stop, int $driverId, ?int $expectedDriverId, ?int $position): Error|bool
	{
		if ($stop['driverId'] === null || $stop['driverId'] !== $expectedDriverId || $stop['deliveryStatus'] !== null)
		{
			return new Error('The stop is changed by another operation', DeliveryErrorCode::STOP_CHANGED);
		}

		$wasPlanned = !$stop['isPinned'];

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$returned = $this->issuedStopReturn()->returnHeld(
				$stop['runId'],
				$stop['deliveryDate']->format('Y-m-d'),
				[$stop],
				$this->userId,
			);
			if (!in_array($stop['id'], $returned, true))
			{
				// The visit is cancelled and the stop left the deliveries, or the stop is not issued any more
				$connection->commitTransaction();
				RunChangeNotifier::getInstance()->addDates($stop['deliveryDate']);

				return new Error('The stop is changed by another operation', DeliveryErrorCode::STOP_CHANGED);
			}

			$change = $this->assignHeld($stop['id'], $stop['runId'], $driverId, null, $position);
			if ($change instanceof Error)
			{
				$connection->rollbackTransaction();

				return $change;
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return $wasPlanned;
	}

	private function saveDriver(
		int $stopId,
		int $runId,
		?int $expectedDriverId,
		int $driverId,
		?string $reasonCode,
		?int $position,
	): ?Error
	{
		$runStops = $this->stopRepository->listByRun($runId);
		$position = $this->routePosition($runStops, $stopId, $driverId, $position);
		if ($position === false)
		{
			return new Error('The selected route position is unavailable', DeliveryErrorCode::POSITION_UNAVAILABLE);
		}

		if ($position === null)
		{
			$groupStops = array_values(array_filter(
				$runStops,
				static fn (array $stop): bool => $stop['driverId'] === $driverId,
			));
			$order = (new IssuedGroupTail())->order($groupStops, $stopId);
		}
		else
		{
			$order = $this->orderAt($runStops, $driverId, $stopId, $position);
		}

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			if (
				!$this->stopRepository->changeDriverIf(
					$stopId,
					$runId,
					$expectedDriverId,
					$driverId,
					$reasonCode,
					isPinned: true,
					setBy: $this->userId,
				)
			)
			{
				$connection->rollbackTransaction();

				return new Error('The stop is changed by another operation', DeliveryErrorCode::STOP_CHANGED);
			}

			if ($order !== null)
			{
				$this->stopRepository->fillIssuedNumbers(
					$runId,
					(new SheetNumbers())->missingIssuedNumbers($runStops),
				);
				$this->stopRepository->setOrder($runId, $driverId, $order, StopRepository::SORT_SOURCE_MANUAL);
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return null;
	}

	/**
	 * The place by Д-10 on the stored roads of the date: the request waits for no OSRM.
	 *
	 * @param list<StoredStop> $runStops
	 * @return int|false|null the position, false if it breaks the route's reachability, null for the default order
	 */
	private function routePosition(
		array $runStops,
		int $stopId,
		int $driverId,
		?int $requestedPosition,
	): int|false|null
	{
		$mode = $this->routingMode();
		$stop = null;
		foreach ($runStops as $runStop)
		{
			$stop = $runStop['id'] === $stopId ? $runStop : $stop;
		}

		if ($stop === null)
		{
			return $requestedPosition;
		}

		return (new CandidatePlaces($this->inputReader()))->positionForAssignment(
			$stop,
			$runStops,
			$driverId,
			$requestedPosition,
			$mode === RoutingMode::Roads,
			DayPlanInputReader::notBefore($stop['deliveryDate'], $this->now()),
			$this->offset(),
		);
	}

	/**
	 * The group of the driver with the stop at the position, not before the issued stops at its start.
	 *
	 * @param list<StoredStop> $runStops
	 * @return list<int>
	 */
	private function orderAt(array $runStops, int $driverId, int $stopId, int $position): array
	{
		$group = array_values(array_filter(
			(new DriverGroupOrder())->current($runStops, $driverId),
			static fn (array $stop): bool => $stop['id'] !== $stopId,
		));
		$issuedCount = 0;
		while ($issuedCount < count($group) && $group[$issuedCount]['issueId'] !== null)
		{
			$issuedCount++;
		}

		$order = array_column($group, 'id');
		array_splice($order, max($issuedCount, min($position, count($order))), 0, [$stopId]);

		return $order;
	}

	/**
	 * The stop is read again under the lock: the visit may have been restored meanwhile, and a stop of a visit that is
	 * not cancelled keeps its driver.
	 */
	private function releaseHeld(int $stopId, int $runId, ?int $expectedDriverId): Error|false
	{
		$stop = $this->stopRepository->get($stopId);
		if ($stop === null || $stop['runId'] !== $runId || $stop['driverId'] !== $expectedDriverId)
		{
			return new Error('The stop is changed by another operation', DeliveryErrorCode::STOP_CHANGED);
		}

		if ($stop['issueId'] !== null)
		{
			return new Error('The stop is issued', DeliveryErrorCode::STOP_ISSUED);
		}

		$release = $this->cancelledVisitRelease();
		if (!$this->inTransaction(fn (): bool => $release->releaseIfCancelled($stop, $this->userId)))
		{
			return new Error('The stop is changed by another operation', DeliveryErrorCode::STOP_CHANGED);
		}

		return false;
	}

	/**
	 * @param \Closure(): bool $change
	 */
	private function inTransaction(\Closure $change): bool
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$isChanged = $change();
			$connection->commitTransaction();

			return $isChanged;
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	/**
	 * @param StoredStop $stop
	 */
	private function isActivityDeleted(array $stop): bool
	{
		$activityId = $stop['visitId'];
		if ($activityId === null)
		{
			return false;
		}

		return !isset($this->activitySource()->getByIds([$activityId])[$activityId]);
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
