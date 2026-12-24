<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery\Visit;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Im\VisitCancelNotifier;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitCancelNotice;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitCancelRetry;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitNoticeRecipient;
use Bitrix\StaffTrack\Public\Command\Delivery\ReleaseActivity;

/**
 * Cancels a visit from the CRM activity or its move to the recycle bin. An unissued visit leaves its date.
 * An issued visit remains in the run with a cancellation mark. Both record the cancellation in the journal.
 * The logist is notified after commit when the visit was issued or assigned.
 *
 * CRM does not repeat the call and goes on with its activity whatever the answer, so a cancel the held runs refused is
 * retried by an agent ({@see VisitCancelRetry}) until the visit is cancelled, no longer to be cancelled or gone. The
 * cancel belongs to the activity the visit had when it was made: a visit tied to another activity since, restored
 * from the recycle bin, is no longer to be cancelled by it, while a visit whose activity is gone still is.
 *
 * Called by the hooks and the actions of the activity in CRM, which decided on the rights; the author is the user of
 * CRM.
 *
 * @phpstan-import-type StoredVisit from VisitRepository
 * @phpstan-import-type StoredStop from StopRepository
 */
class CancelVisit
{
	/** The attempts at a cancel whose stop keeps changing under it before the refusal. */
	private const CANCEL_ATTEMPTS = 3;

	/** A cancel bound to no activity of the visit. */
	private const ANY_ACTIVITY = 0;

	private const MARKED_STATUSES = [
		DeliveryActivitySource::STATUS_DELIVERED,
		DeliveryActivitySource::STATUS_NOT_DELIVERED,
	];

	private readonly VisitRepository $visits;
	private readonly StopRepository $stops;
	private readonly RunRepository $runs;

	public function __construct(protected readonly int $authorId)
	{
		$this->visits = new VisitRepository();
		$this->stops = new StopRepository();
		$this->runs = new RunRepository();
	}

	/**
	 * @return Result data `isCancelled` — whether the visit is cancelled by this call; `isInRun` — whether the visit
	 *     stays cancelled in the run of its driver, by this call or an earlier one; errors
	 *     {@see DeliveryErrorCode::VISIT_NOT_FOUND}, {@see DeliveryErrorCode::BUSY} when the runs are held and
	 *     nothing is changed: the cancel is retried by an agent
	 */
	public function execute(int $visitId): Result
	{
		$activityId = $this->visits->get($visitId)['activityId'] ?? self::ANY_ACTIVITY;
		$result = $this->cancel($visitId, $activityId);
		if ($this->isBusy($result) && !$this->cancelRetry()->schedule($visitId, $this->authorId, $activityId))
		{
			AddMessage2Log(
				'CancelVisit: the retry of the cancel of visit ' . $visitId . ' is not scheduled',
				'stafftrack',
			);
		}

		return $result;
	}

	/**
	 * One more attempt at a cancel the held runs refused, run by the agent of the retry: the state of the visit is
	 * read anew and checked under the lock of its runs as on the first attempt.
	 *
	 * @param int $activityId the activity the cancel was made for; 0 for a cancel bound to none
	 * @return Result data `isCancelled` and `nextAgentName` — the name the agent runs again under while the runs
	 *     are still held, empty once the retry is over
	 */
	public function retry(int $visitId, int $activityId = self::ANY_ACTIVITY): Result
	{
		$attempt = $this->cancel($visitId, $activityId);
		$isBusy = $this->isBusy($attempt);
		$isGone = $attempt->getErrorCollection()->getErrorByCode(DeliveryErrorCode::VISIT_NOT_FOUND) !== null;
		if (!$isBusy && !$isGone && !$attempt->isSuccess())
		{
			AddMessage2Log(
				'CancelVisit: the retry of the cancel of visit ' . $visitId . ' is over: '
				. implode('; ', $attempt->getErrorMessages()),
				'stafftrack',
			);
		}

		$nextAgentName = $isBusy ? $this->cancelRetry()->getAgentName($visitId, $this->authorId, $activityId) : '';

		return (new Result())->setData([
			'isCancelled' => (bool)($attempt->getData()['isCancelled'] ?? false),
			'nextAgentName' => $nextAgentName,
		]);
	}

	/**
	 * The cancel of {@see self::execute()} without a retry of the refusal for the held runs: the caller retries it
	 * together with a change of its own ({@see DeleteVisit}). Assigned stops stay on permanent deletion.
	 *
	 * @return Result as {@see self::execute()}
	 */
	public function attempt(int $visitId): Result
	{
		return $this->cancel($visitId, self::ANY_ACTIVITY, keepAssigned: true);
	}

	protected function releaseActivity(): ReleaseActivity
	{
		return new ReleaseActivity($this->authorId);
	}

	protected function cancelRetry(): VisitCancelRetry
	{
		return new VisitCancelRetry();
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runs->lock($runId);
	}

	protected function unlockRuns(int $runId): void
	{
		$this->runs->unlock($runId);
	}

	protected function noticeRecipient(): VisitNoticeRecipient
	{
		return new VisitNoticeRecipient();
	}

	protected function cancelNotifier(): VisitCancelNotifier
	{
		return new VisitCancelNotifier();
	}

	protected function cancelNotice(): VisitCancelNotice
	{
		return new VisitCancelNotice($this->cancelNotifier(), $this->noticeRecipient());
	}

	protected function runChangeNotifier(): RunChangeNotifier
	{
		return RunChangeNotifier::getInstance();
	}

	protected function addBackgroundJob(callable $job): void
	{
		Application::getInstance()->addBackgroundJob($job);
	}

	private function cancel(int $visitId, int $activityId, bool $keepAssigned = false): Result
	{
		for ($attempt = 1; $attempt <= self::CANCEL_ATTEMPTS; $attempt++)
		{
			$visit = $this->visits->get($visitId);
			if ($visit === null)
			{
				return (new Result())->addError(
					new Error('The visit is not found', DeliveryErrorCode::VISIT_NOT_FOUND),
				);
			}

			if (!$this->isToCancel($visit, $activityId))
			{
				return $this->cancelled(false, $this->isCancelledInRun($visit));
			}

			$stop = $this->stopOf($visitId);
			$keepAssignedInRun = $keepAssigned || $visit['isActivityDeleted'];
			$cancelled = $this->staysInRun($stop, $keepAssignedInRun)
				? $this->cancelInRun($visitId, $stop, $activityId, $keepAssignedInRun)
				: $this->cancelOffRuns($visitId, $activityId, $keepAssignedInRun)
			;
			if ($cancelled !== null)
			{
				return $cancelled;
			}
		}

		return (new Result())->addError(
			new Error('The stop of the visit kept changing while the visit was cancelled', DeliveryErrorCode::BUSY),
		);
	}

	private function cancelOffRuns(int $visitId, int $activityId, bool $keepAssigned): ?Result
	{
		$notification = null;
		$retained = null;
		$released = $this->releaseActivity()->execute(
			$visitId,
			keepAssigned: $keepAssigned,
			prepareRelease: function (?array $stop, ?array $visit) use (
				$activityId,
				$keepAssigned,
				&$notification,
			): ?\Closure {
				if (
					$visit === null
					|| !$this->isToCancel($visit, $activityId)
					|| (!$keepAssigned && $visit['isActivityDeleted'])
				)
				{
					return null;
				}

				$recipientId = $stop !== null && $stop['driverId'] !== null
					? $this->noticeRecipient()->of($stop, $this->authorId)
					: null
				;

				return function () use ($visit, $recipientId, &$notification): void {
					$visitId = $visit['id'];
					$this->visits->setState($visitId, VisitRepository::STATE_CANCELLED);
					if ($visit['cancelNoticeTo'] !== null)
					{
						$this->visits->setCancelNotice($visitId, null);
					}
					$eventId = $this->recordCancel($visit, false);
					if ($recipientId !== null)
					{
						$notification = fn () => $this->cancelNotice()->removed(
							$visitId,
							$this->authorId,
							$recipientId,
							$eventId,
						);
					}
				};
			},
			whileRetained: function (?array $visit) use ($visitId, $activityId, &$notification, &$retained): bool {
				if ($visit === null || !$this->isToCancel($visit, $activityId))
				{
					$retained = $this->cancelled(false, $visit !== null && $this->isCancelledInRun($visit));

					return false;
				}

				$cancelledAt = new DateTime();
				$this->markCancelledInRun($visit, $cancelledAt);
				$notification = fn () => $this->cancelNotice()->cancelled($visitId, $this->authorId, $cancelledAt);
				$retained = $this->cancelled(true, true);

				return true;
			},
		);

		if (!$released->isSuccess())
		{
			return (new Result())->addErrors($released->getErrors());
		}

		if ($notification !== null)
		{
			$this->addBackgroundJob($notification);
		}

		return $retained ?? (($released->getData()['isReleased'] ?? true) ? $this->cancelled(true, false) : null);
	}

	/**
	 * A retained stop is marked cancelled under the lock of its runs, so the
	 * operations of the logist on the stop see it either before or after. The one to tell of the cancel is told past
	 * the hit: a hook of CRM may run the cancel in a transaction of its own, the transaction here is then only a part
	 * of it, and a cancel that transaction takes back is told to nobody.
	 *
	 * @param StoredStop $stop the stop read before the lock
	 * @return Result|null null when the stop changed meanwhile or the visit is no longer to be cancelled: nothing is
	 *     changed then
	 */
	private function cancelInRun(int $visitId, array $stop, int $activityId, bool $keepAssigned): ?Result
	{
		$runId = $stop['runId'];
		if (!$this->lockRuns($runId))
		{
			return (new Result())->addError(
				new Error('The runs are held by another operation', DeliveryErrorCode::BUSY),
			);
		}

		$this->useMasterOnly(true);
		try
		{
			$cancelledAt = new DateTime();
			$heldStop = $this->inTransaction(function () use (
				$visitId,
				$activityId,
				$runId,
				$keepAssigned,
				$cancelledAt,
			): ?array {
				$stop = $this->stops->getByVisitForUpdate($visitId);
				if (!$this->staysInRun($stop, $keepAssigned) || $stop['runId'] !== $runId)
				{
					return null;
				}

				$visit = $this->visits->getForUpdate($visitId);
				if ($visit === null || !$this->isToCancel($visit, $activityId))
				{
					return null;
				}

				$this->markCancelledInRun($visit, $cancelledAt);

				return $stop;
			});
			if ($heldStop === null)
			{
				return null;
			}
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->unlockRuns($runId);
		}

		$this->runChangeNotifier()->addStopChange($heldStop);
		$this->addBackgroundJob(fn () => $this->cancelNotice()->cancelled($visitId, $this->authorId, $cancelledAt));

		return $this->cancelled(true, true);
	}

	/** @param StoredVisit $visit */
	private function markCancelledInRun(array $visit, DateTime $cancelledAt): void
	{
		$visitId = $visit['id'];
		$this->visits->markCancelled($visitId, $this->authorId, $cancelledAt);
		if ($visit['cancelNoticeTo'] !== null)
		{
			$this->visits->setCancelNotice($visitId, null);
		}
		$this->recordCancel($visit, true);
	}

	/**
	 * @param StoredVisit $visit
	 */
	private function recordCancel(array $visit, bool $isInRun): int
	{
		return (new VisitJournal(visits: $this->visits))->record(
			$visit['id'],
			VisitJournal::TYPE_CANCELLED,
			['date' => $visit['date']->format('Y-m-d'), 'isInRun' => $isInRun],
			$this->authorId,
		);
	}

	/**
	 * An active visit not cancelled before and not marked by the logist, of the activity the cancel is made for or of
	 * none left: an activity erased meanwhile still cancels its visit, an activity that left for the recycle bin no
	 * longer cancels the visit restored with another one.
	 *
	 * @param StoredVisit $visit
	 * @param int $activityId the activity the cancel is made for; {@see self::ANY_ACTIVITY} for any
	 */
	private function isToCancel(array $visit, int $activityId): bool
	{
		return $visit['state'] === VisitRepository::STATE_ACTIVE
			&& $visit['cancelledBy'] === null
			&& !in_array($visit['deliveryStatus'], self::MARKED_STATUSES, true)
			&& (
				$activityId === self::ANY_ACTIVITY
				|| $visit['activityId'] === null
				|| $visit['activityId'] === $activityId
			)
		;
	}

	/**
	 * @param StoredVisit $visit
	 */
	private function isCancelledInRun(array $visit): bool
	{
		return $visit['state'] === VisitRepository::STATE_ACTIVE && $visit['cancelledBy'] !== null;
	}

	/**
	 * Permanent deletion also retains assigned stops.
	 *
	 * @param StoredStop|null $stop
	 * @phpstan-assert-if-true StoredStop $stop
	 */
	private function staysInRun(?array $stop, bool $keepAssigned): bool
	{
		return $stop !== null && ($stop['issueId'] !== null || ($keepAssigned && $stop['driverId'] !== null));
	}

	/**
	 * @return StoredStop|null
	 */
	private function stopOf(int $visitId): ?array
	{
		return $this->stops->listByActivityIds([$visitId])[$visitId] ?? null;
	}

	private function cancelled(bool $isCancelled, bool $isInRun): Result
	{
		return (new Result())->setData(['isCancelled' => $isCancelled, 'isInRun' => $isInRun]);
	}

	private function isBusy(Result $result): bool
	{
		return $result->getErrorCollection()->getErrorByCode(DeliveryErrorCode::BUSY) !== null;
	}

	/**
	 * @template T
	 * @param \Closure(): T $change
	 * @return T
	 */
	private function inTransaction(\Closure $change): mixed
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$changed = $change();
			$connection->commitTransaction();

			return $changed;
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
