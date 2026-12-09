<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Crm\ActivityWriter;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\IssueRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ActivityDeadline;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;

/**
 * Issues a set of runs to the drivers, whoever their author is (AC-025). Every stop that is not issued yet has to have
 * a driver, and the date must not be over in the time zone of the caller. One issue fixes those stops and marks the
 * runs as issued in a transaction; after it every stop with a deal and without an activity gets the activity of the
 * manager of the deal in CRM ({@see ActivityWriter}). An activity that fails does not undo the issue (ERR-007): the
 * stop is marked as failed, and the same call creates it again, with the activities of the stops added since. Nothing
 * goes to the drivers (AC-049).
 *
 * The issue holds the lock of the runs ({@see RunRepository::lock()}) from the reading of the runs to the last
 * activity, so two issues of the same runs go one after another. Each stop is claimed before its activity is asked
 * of CRM ({@see StopRepository::claimForActivity()}), and the activity keeps the mark of its stop. A claim seen under
 * the lock was left by an issue that broke ({@see StopRepository::claimedIds()}): such a stop and a failed one are
 * looked up in CRM by the mark first, among the activities of the deal of the stop that the caller may read
 * ({@see ActivityWriter::findByStops()}), as CRM may have the activity already. A deal the caller cannot read or that
 * is gone has no activities, and no manager to give one to either, so its stop fails without an activity.
 * The activity found is bound to the stop and counted as created; a stop CRM has no activity of gets one, the claim
 * left behind taken over as it is and a failed stop claimed anew. When CRM cannot be asked, those stops fail without
 * an activity and the next issue looks them up again. A stop another call claimed is skipped and counted nowhere, so
 * a stop gets one activity at most.
 *
 * @phpstan-import-type StoredStop from StopRepository
 */
class IssueRun
{
	private readonly RunRepository $runRepository;
	private readonly StopRepository $stopRepository;
	private readonly IssueRepository $issueRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->runRepository = new RunRepository();
		$this->stopRepository = new StopRepository();
		$this->issueRepository = new IssueRepository();
	}

	/**
	 * @return Result data `runId`, `activitiesCreated` and `activitiesFailed` — the activities of this call; errors
	 *     {@see DeliveryErrorCode::RUN_NOT_FOUND}, {@see DeliveryErrorCode::STOPS_WITHOUT_DRIVER},
	 *     {@see DeliveryErrorCode::DATE_PAST}, {@see DeliveryErrorCode::BUSY}
	 */
	public function execute(int $runId): Result
	{
		if (!$this->lockRuns($runId))
		{
			return (new Result())->addError(
				new Error('The runs are held by another operation', DeliveryErrorCode::BUSY),
			);
		}

		// Taking a lock switches the pool back off the master, and a replica a moment behind would still show the
		// stops without the issue and the activities an operation that held the runs just before has written.
		$this->useMasterOnly(true);

		try
		{
			return $this->issueHeld($runId);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->runRepository->unlock($runId);
		}
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function activityWriter(): ActivityWriter
	{
		return new ActivityWriter();
	}

	/**
	 * Today in the time zone of the caller.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	/**
	 * The offset of the time zone of the caller to the time zone of the server at the moment, in seconds: the summer
	 * time of the deadline counts, not the one of today. A main without the date argument gives the offset of now.
	 */
	protected function issuerOffset(DateTime $at): int
	{
		return (int)\CTimeZone::GetOffset($this->userId, false, $at);
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runRepository->lock($runId);
	}

	private function issueHeld(int $runId): Result
	{
		$result = new Result();

		$run = $this->runRepository->get($runId);
		if ($run === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		$stops = $this->stopRepository->listByRun($runId);
		$newStopIds = [];
		foreach ($stops as $stop)
		{
			if ($stop['issueId'] !== null)
			{
				continue;
			}

			if ($stop['driverId'] === null)
			{
				return $result->addError(
					new Error('Some stops have no driver', DeliveryErrorCode::STOPS_WITHOUT_DRIVER),
				);
			}

			$newStopIds[] = $stop['id'];
		}

		if ($run['date']->format('Y-m-d') < $this->today()->format('Y-m-d'))
		{
			return $result->addError(new Error('The date is past', DeliveryErrorCode::DATE_PAST));
		}

		// A repeat that only retries the activities keeps the time of the issue the sheets were printed with.
		if ($newStopIds !== [] || $run['status'] !== RunRepository::STATUS_ISSUED)
		{
			$this->issue($runId, $newStopIds);
		}

		[$created, $failed] = $this->createActivities($runId, $run['date'], $stops);

		return $result->setData([
			'runId' => $runId,
			'activitiesCreated' => $created,
			'activitiesFailed' => $failed,
		]);
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}

	/**
	 * @param list<int> $stopIds the stops that are not issued yet
	 */
	private function issue(int $runId, array $stopIds): void
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$issueId = $this->issueRepository->create($runId, $this->userId);
			$this->stopRepository->markIssued($stopIds, $issueId);
			$this->runRepository->setStatus($runId, RunRepository::STATUS_ISSUED);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	/**
	 * A deal the caller cannot read or that is gone has no manager to give the activity to: its stop fails. A claim
	 * left behind and a failed stop are looked up in CRM by the mark of the stop, among the activities of its deal the
	 * caller may read, before anything is created for them. A stop that is not claimed is skipped.
	 *
	 * @param list<StoredStop> $stops the stops of the runs as they were before the issue
	 * @return array{int, int} the numbers of the activities created, those found included, and failed
	 */
	private function createActivities(int $runId, Date $date, array $stops): array
	{
		$pendingStops = array_values(array_filter(
			$stops,
			static fn (array $stop): bool => $stop['activityId'] === null && $stop['dealId'] > 0,
		));
		if ($pendingStops === [])
		{
			return [0, 0];
		}

		$deals = $this->dealReader()->byIds($this->userId, array_column($pendingStops, 'dealId'));
		$writer = $this->activityWriter();

		$claimed = array_fill_keys($this->stopRepository->claimedIds($runId), true);
		$dealIdsByStop = [];
		foreach ($pendingStops as $stop)
		{
			if (isset($claimed[$stop['id']]) || $stop['crmMark'] === StopRepository::CRM_MARK_FAILED)
			{
				$dealIdsByStop[$stop['id']] = $stop['dealId'];
			}
		}

		$foundActivityIds = $dealIdsByStop === [] ? [] : $writer->findByStops($this->userId, $dealIdsByStop);
		$checked = array_fill_keys(array_keys($dealIdsByStop), true);

		$created = 0;
		$failed = 0;
		foreach ($pendingStops as $stop)
		{
			if (isset($checked[$stop['id']]))
			{
				if ($foundActivityIds === null)
				{
					$this->stopRepository->setCrmMark($stop['id'], null, StopRepository::CRM_MARK_FAILED);
					$failed++;

					continue;
				}

				$foundActivityId = $foundActivityIds[$stop['id']] ?? null;
				if ($foundActivityId !== null)
				{
					$this->stopRepository->setCrmMark($stop['id'], $foundActivityId, StopRepository::CRM_MARK_CREATED);
					$created++;

					continue;
				}
			}

			// A claim left behind is taken over as it is: claiming it again would fail.
			if (!isset($claimed[$stop['id']]) && !$this->stopRepository->claimForActivity($stop['id']))
			{
				continue;
			}

			$responsibleId = $deals[$stop['dealId']]['assignedById'] ?? null;
			$activityId = $responsibleId === null
				? null
				: $writer->create(
					$stop['dealId'],
					$responsibleId,
					$this->userId,
					$this->deadline($date, $stop['windowTo']),
					$stop['id'],
				)
			;

			if ($activityId === null)
			{
				$this->stopRepository->setCrmMark($stop['id'], null, StopRepository::CRM_MARK_FAILED);
				$failed++;
			}
			else
			{
				$this->stopRepository->setCrmMark($stop['id'], $activityId, StopRepository::CRM_MARK_CREATED);
				$created++;
			}
		}

		return [$created, $failed];
	}

	/**
	 * The deadline in the time of the server: the offset of the caller is taken at the deadline read by the clock of
	 * the server, so the summer time of the date of the runs counts.
	 */
	private function deadline(Date $date, ?int $windowTo): DateTime
	{
		$deadline = new ActivityDeadline();

		return $deadline->compute($date, $windowTo, $this->issuerOffset($deadline->compute($date, $windowTo, 0)));
	}
}
