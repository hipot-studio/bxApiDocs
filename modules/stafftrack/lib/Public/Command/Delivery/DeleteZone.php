<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\ZoneRemovalRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;

/**
 * Deletes a delivery zone together with its drivers and takes the drivers from the stops the zone gave them.
 *
 * A zone that is not stored is deleted already: a repeat after a lost answer or a zone another user deleted is
 * a success, not a refusal.
 *
 * The stops of the zone in the shared runs from today on in the time zone of the user that are neither issued nor
 * pinned are split by {@see ZoneRemovalRule} after the zone is gone, date by date from the earliest one, each date
 * under the lock of its runs and on the stops read on the master; before the locks only the runs of such stops are
 * read. A date held by another operation is skipped: its stops keep the driver and become unsuitable for the next
 * distribution. A visit whose stop is left without a driver records the event `copy` of its journal in the transaction
 * of the date, so its copy in CRM loses the driver. A stop of a visit the manager cancelled while it stays in its run
 * is treated as pinned, whatever it is in the runs: it keeps its driver and the zone of its reason.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type StoredZone from ZoneRepository
 */
class DeleteZone
{
	private const MODULE_ID = 'stafftrack';

	private readonly ZoneRepository $repository;
	private readonly StopRepository $stopRepository;
	private readonly RunRepository $runRepository;
	private readonly VisitRepository $visitRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->repository = new ZoneRepository();
		$this->stopRepository = new StopRepository();
		$this->runRepository = new RunRepository();
		$this->visitRepository = new VisitRepository();
	}

	/**
	 * @return Result data `zoneId` — the zone that is gone; error {@see DeliveryErrorCode::ZONE_INVALID} when
	 *     the identifier is not positive or {@see DeliveryErrorCode::BUSY} while route settings are held
	 */
	public function execute(int $zoneId): Result
	{
		$result = new Result();

		if ($zoneId <= 0)
		{
			return $result->addError(new Error('The zone is invalid', DeliveryErrorCode::ZONE_INVALID));
		}

		$settings = new DistributionSettingsRepository();
		if (!$settings->lock())
		{
			return $result->addError(new Error('Route settings are being changed', DeliveryErrorCode::BUSY));
		}
		$this->useMasterOnly(true);
		try
		{
			$connection = $this->connection();
			$connection->startTransaction();
			try
			{
				$this->repository->delete($zoneId);
				$connection->commitTransaction();
			}
			catch (\Throwable $exception)
			{
				$connection->rollbackTransaction();

				throw $exception;
			}
		}
		finally
		{
			$this->useMasterOnly(false);
			$settings->unlock();
		}

		// The day tells the zones each stop lies in and lists their drivers: the zone that is gone changes the view
		// of every date, whether any stop loses its driver or not
		RunChangeNotifier::getInstance()->addViewAllDates();
		$this->releaseStops($zoneId);

		return $result->setData(['zoneId' => $zoneId]);
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runRepository->lock($runId);
	}

	protected function unlockRuns(int $runId): void
	{
		$this->runRepository->unlock($runId);
	}

	protected function visitJournal(): VisitJournal
	{
		return new VisitJournal();
	}

	/**
	 * Today in the time zone of the user.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	private function releaseStops(int $zoneId): void
	{
		$this->useMasterOnly(true);
		try
		{
			$runIds = $this->stopRepository->listAwaitingRunIdsOfZoneFrom($zoneId, $this->today());
			$otherZones = $runIds === [] ? [] : $this->repository->listAll();
		}
		finally
		{
			$this->useMasterOnly(false);
		}

		foreach ($runIds as $runId)
		{
			if (!$this->lockRuns($runId))
			{
				AddMessage2Log(
					'DeleteZone: the runs ' . $runId . ' are held by another operation, the stops of the deleted zone '
					. $zoneId . ' in them keep their drivers',
					self::MODULE_ID,
				);

				continue;
			}

			$this->useMasterOnly(true);
			try
			{
				$changedDate = $this->releaseStopsOfRuns($zoneId, $runId, $otherZones);
			}
			finally
			{
				$this->useMasterOnly(false);
				$this->unlockRuns($runId);
			}

			if ($changedDate !== null)
			{
				RunChangeNotifier::getInstance()->addDates($changedDate);
			}
		}
	}

	/**
	 * @param list<StoredZone> $otherZones
	 */
	private function releaseStopsOfRuns(int $zoneId, int $runId, array $otherZones): ?Date
	{
		$stops = $this->withoutCancelled($this->stopRepository->listAwaitingOfZoneInRun($zoneId, $runId));
		$removal = (new ZoneRemovalRule())->split($stops, $otherZones);
		if ($removal['unassign'] === [] && $removal['rezone'] === [])
		{
			return null;
		}

		$connection = $this->connection();
		$connection->startTransaction();
		try
		{
			$this->stopRepository->unassignForZone($runId, $removal['unassign']);
			$this->stopRepository->rezone($runId, $removal['rezone']);
			// The copy of the visit in CRM shows the driver; a change of the driver is not an entry of the history.
			$this->visitJournal()->recordMany(
				$this->visitIdsOf($stops, $removal['unassign']),
				VisitJournal::TYPE_COPY,
				[],
				$this->userId,
			);

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return $stops[0]['deliveryDate'];
	}

	/**
	 * The stops without the ones of the visits the manager cancelled: a cancel takes the lock of the runs, so under it
	 * the visits are read as they stay until the write.
	 *
	 * @param list<StoredStop> $stops
	 * @return list<StoredStop>
	 */
	private function withoutCancelled(array $stops): array
	{
		$visitIds = [];
		foreach ($stops as $stop)
		{
			if ($stop['visitId'] !== null)
			{
				$visitIds[] = $stop['visitId'];
			}
		}

		if ($visitIds === [])
		{
			return $stops;
		}

		$states = $this->visitRepository->listActiveStatesByIds($visitIds);
		$awaiting = [];
		foreach ($stops as $stop)
		{
			if ($stop['visitId'] === null || !($states[$stop['visitId']]['isCancelled'] ?? false))
			{
				$awaiting[] = $stop;
			}
		}

		return $awaiting;
	}

	/**
	 * @param list<StoredStop> $stops the stops of the zone read under the lock of the runs, each with a driver
	 * @param list<int> $stopIds the ones left without a driver
	 * @return list<int>
	 */
	private function visitIdsOf(array $stops, array $stopIds): array
	{
		$visitIds = [];
		foreach ($stops as $stop)
		{
			if ($stop['visitId'] !== null && in_array($stop['id'], $stopIds, true))
			{
				$visitIds[] = $stop['visitId'];
			}
		}

		return $visitIds;
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
