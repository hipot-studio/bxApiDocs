<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery\Visit;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Im\VisitCancelNotifier;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\CancelledVisitRelease;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitCancelNotice;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;
use Bitrix\StaffTrack\Public\Command\Delivery\SyncActivity;

/**
 * Restores a visit whose activity came back from the recycle bin of CRM under a new identifier: the visit is untied
 * from the activity that went to the recycle bin and tied to the restored one. Besides:
 * - a cancelled visit becomes active and goes back to its date without a driver; a visit whose date has passed stays
 *   off the dates until the manager changes the date (Q1);
 * - a visit cancelled in its run is no longer cancelled, and the one told of the cancel is told of the restore past
 *   the hit, once the restore is there for everybody ({@see VisitCancelNotice});
 * - a visit the logist marked is only tied, and so is any visit of an activity the manager closed by «Cancel»
 *   (`keepCancelled`): the activity comes back closed, and the visit stays as it is. A visit of such an activity that
 *   is not cancelled yet — its runs were held at the cancel, and the retry of that cancel belongs to the activity that
 *   left — is cancelled for the restored one ({@see CancelVisit}).
 * The copy of the restored activity is refreshed: the events of the visit sent while its activity was in the recycle
 * bin did not reach it.
 *
 * Called by the hooks of the activity in CRM, which decided on the rights; the author is the user of CRM.
 *
 * @phpstan-import-type StoredVisit from VisitRepository
 */
class RestoreVisit
{
	private const MARKED_STATUSES = [
		DeliveryActivitySource::STATUS_DELIVERED,
		DeliveryActivitySource::STATUS_NOT_DELIVERED,
	];

	private readonly VisitRepository $visits;

	public function __construct(protected readonly int $authorId)
	{
		$this->visits = new VisitRepository();
	}

	/**
	 * @param bool $keepCancelled the restored activity was closed by «Cancel»: the visit is only tied to it
	 * @return Result data `visitId`; errors {@see DeliveryErrorCode::VISIT_NOT_FOUND},
	 *     {@see DeliveryErrorCode::VISIT_NOT_AWAITING_ACTIVITY} when the activity is not valid or belongs to another
	 *     visit
	 */
	public function execute(int $visitId, int $newActivityId, bool $keepCancelled = false): Result
	{
		$result = new Result();

		$restoredAt = new DateTime();

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$visit = $this->visits->getForUpdate($visitId);
			if ($visit === null)
			{
				$connection->commitTransaction();

				return $result->addError(new Error('The visit is not found', DeliveryErrorCode::VISIT_NOT_FOUND));
			}

			if ($newActivityId <= 0)
			{
				$connection->commitTransaction();

				return $result->addError($this->notAwaiting());
			}

			if ($visit['activityId'] === $newActivityId)
			{
				$connection->commitTransaction();

				return $result->setData(['visitId' => $visitId]);
			}

			$isRevived = !$keepCancelled && $visit['state'] === VisitRepository::STATE_CANCELLED;
			$isUncancelled = !$keepCancelled && $this->isCancelledInRun($visit);
			$isCancelPending = $keepCancelled
				&& $visit['state'] === VisitRepository::STATE_ACTIVE
				&& $visit['cancelledBy'] === null
			;
			// The activity in the recycle bin is gone: the visit is untied from it and tied to the restored one.
			$this->visits->markActivityDeleted($visitId);
			if (!$this->visits->linkActivity($visitId, $newActivityId))
			{
				$connection->rollbackTransaction();

				return $result->addError($this->notAwaiting());
			}

			if (
				$isUncancelled
				&& !$this->visits->clearCancelledIf($visitId, VisitRepository::STATE_ACTIVE, $restoredAt)
			)
			{
				// The restore takes no lock of the runs, and the logist took the visit off the deliveries since it was
				// read ({@see CancelledVisitRelease}): it comes back to its date as a visit restored after that does,
				// and nobody is told of a restore in the run.
				$isUncancelled = false;
				$isRevived = $this->visits->clearCancelledIf($visitId, VisitRepository::STATE_CANCELLED, $restoredAt);
			}
			elseif ($isRevived && $visit['cancelledBy'] !== null)
			{
				$this->visits->clearCancelled($visitId, $restoredAt);
			}

			if ($isRevived)
			{
				$this->visits->setState($visitId, VisitRepository::STATE_ACTIVE);
			}

			$this->record($visit, $isRevived || $isUncancelled);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		if ($isRevived)
		{
			// A past date is refused by the sync and the visit stays off the dates; busy runs take it on their next
			// sync. Without a stop the visit is a point without a driver of its date all the same.
			RunChangeNotifier::getInstance()->addDates($visit['date']);
			$this->syncActivity()->execute($visitId);
		}

		if ($isUncancelled)
		{
			$this->addRunsDate($visit);

			// Past the hit: a hook of CRM may run the restore in its own transaction, and a restore that transaction
			// takes back is told to nobody.
			$this->addBackgroundJob(
				fn () => $this->cancelNotice()->restored($visitId, $this->authorId, $restoredAt),
			);
		}

		if ($isCancelPending)
		{
			// Held runs are retried by the cancel itself, now for the restored activity.
			$this->cancelVisit()->execute($visitId);
		}

		return $result->setData(['visitId' => $visitId]);
	}

	protected function syncActivity(): SyncActivity
	{
		return new SyncActivity($this->authorId);
	}

	protected function cancelVisit(): CancelVisit
	{
		return new CancelVisit($this->authorId);
	}

	protected function cancelNotifier(): VisitCancelNotifier
	{
		return new VisitCancelNotifier();
	}

	protected function cancelNotice(): VisitCancelNotice
	{
		return new VisitCancelNotice($this->cancelNotifier());
	}

	protected function addBackgroundJob(callable $job): void
	{
		Application::getInstance()->addBackgroundJob($job);
	}

	/**
	 * The restore is an entry of the deal history; a visit only tied gets its copy refreshed.
	 *
	 * @param StoredVisit $visit
	 */
	private function record(array $visit, bool $isRestored): void
	{
		$journal = new VisitJournal(visits: $this->visits);
		if (!$isRestored)
		{
			$journal->record($visit['id'], VisitJournal::TYPE_COPY, [], $this->authorId);

			return;
		}

		$journal->record(
			$visit['id'],
			VisitJournal::TYPE_RESTORED,
			[
				'date' => $visit['date']->format('Y-m-d'),
				'windowFrom' => $visit['windowFrom'],
				'windowTo' => $visit['windowTo'],
			],
			$this->authorId,
		);
	}

	/**
	 * The runs show the cancel on the date of the stop of the visit; a visit cancelled in its run is not moved to
	 * another date, so its own date stands for a stop gone meanwhile. The runs are told past the hit, so a restore the
	 * transaction of a hook of CRM takes back costs them only a reread.
	 *
	 * @param StoredVisit $visit
	 */
	private function addRunsDate(array $visit): void
	{
		$stop = (new StopRepository())->listByActivityIds([$visit['id']])[$visit['id']] ?? null;
		$notifier = RunChangeNotifier::getInstance();
		if ($stop === null)
		{
			$notifier->addDates($visit['date']);
		}
		else
		{
			$notifier->addStopChange($stop);
		}
	}

	/**
	 * An active visit the manager cancelled while it stays in its run, not marked by the logist.
	 *
	 * @param StoredVisit $visit
	 */
	private function isCancelledInRun(array $visit): bool
	{
		return $visit['state'] === VisitRepository::STATE_ACTIVE
			&& $visit['cancelledBy'] !== null
			&& !in_array($visit['deliveryStatus'], self::MARKED_STATUSES, true)
		;
	}

	private function notAwaiting(): Error
	{
		return new Error(
			'The visit is not awaiting an activity',
			DeliveryErrorCode::VISIT_NOT_AWAITING_ACTIVITY,
		);
	}
}
