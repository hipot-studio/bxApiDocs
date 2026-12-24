<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery\Visit;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitEventRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitProductRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitDeleteRetry;
use Bitrix\StaffTrack\Public\Command\Delivery\ReleaseActivity;

/**
 * Deletes a visit whose activity CRM deleted for good: deleted without the recycle bin or erased from it. A visit
 * without a driver goes away with its stop, products and events. A visit with a driver, an issued one included,
 * stays in its run as «activity deleted» without a copy in CRM: it is cancelled there as {@see CancelVisit} does,
 * the one who gave it to the driver told, unless the logist marked it or it was cancelled before.
 *
 * CRM does not repeat the call and deletes its activity whatever the answer, so a delete the held runs refused is
 * retried by an agent ({@see VisitDeleteRetry}) until the visit is deleted, kept in its run or gone.
 *
 * Called by the hooks of the activity in CRM, which decided on the rights; the author is the user of CRM.
 *
 * @phpstan-import-type StoredStop from StopRepository
 */
class DeleteVisit
{
	private readonly VisitRepository $visits;
	private readonly StopRepository $stops;

	public function __construct(protected readonly int $authorId)
	{
		$this->visits = new VisitRepository();
		$this->stops = new StopRepository();
	}

	/**
	 * @return Result data `isDeleted` — the visit is deleted, false when it stays in its run as «activity deleted»,
	 *     cancelled there unless the logist marked it; errors
	 *     {@see DeliveryErrorCode::VISIT_NOT_FOUND}, {@see DeliveryErrorCode::BUSY} when the runs are held: the
	 *     delete is retried by an agent. A visit with a driver has lost its activity by then, the cancel in its run
	 *     is not made yet, and the retry marks the activity deleted again harmlessly.
	 */
	public function execute(int $visitId): Result
	{
		$result = $this->delete($visitId);
		if ($this->isBusy($result) && !$this->deleteRetry()->schedule($visitId, $this->authorId))
		{
			AddMessage2Log(
				'DeleteVisit: the retry of the delete of visit ' . $visitId . ' is not scheduled',
				'stafftrack',
			);
		}

		return $result;
	}

	/**
	 * One more attempt at a delete the held runs refused, run by the agent of the retry: the visit is read anew, and
	 * one with a driver stays in its run as «activity deleted» as on the first attempt. The activity is gone by then
	 * and is not read.
	 *
	 * @return Result data `isDeleted` and `nextAgentName` — the name the agent runs again under while the runs
	 *     are still held, empty once the retry is over
	 */
	public function retry(int $visitId): Result
	{
		$attempt = $this->delete($visitId);
		$isBusy = $this->isBusy($attempt);
		$isGone = $attempt->getErrorCollection()->getErrorByCode(DeliveryErrorCode::VISIT_NOT_FOUND) !== null;
		if (!$isBusy && !$isGone && !$attempt->isSuccess())
		{
			AddMessage2Log(
				'DeleteVisit: the retry of the delete of visit ' . $visitId . ' is over: '
				. implode('; ', $attempt->getErrorMessages()),
				'stafftrack',
			);
		}

		return (new Result())->setData([
			'isDeleted' => (bool)($attempt->getData()['isDeleted'] ?? false),
			'nextAgentName' => $isBusy ? $this->deleteRetry()->getAgentName($visitId, $this->authorId) : '',
		]);
	}

	protected function releaseActivity(): ReleaseActivity
	{
		return new ReleaseActivity($this->authorId);
	}

	protected function deleteRetry(): VisitDeleteRetry
	{
		return new VisitDeleteRetry();
	}

	protected function cancelVisit(): CancelVisit
	{
		return new CancelVisit($this->authorId);
	}

	private function delete(int $visitId): Result
	{
		$visit = $this->visits->get($visitId);
		if ($visit === null)
		{
			return (new Result())->addError(new Error('The visit is not found', DeliveryErrorCode::VISIT_NOT_FOUND));
		}

		if ($this->staysInRun($this->stopOf($visitId)))
		{
			$kept = $this->keepInRun($visitId);
			if ($kept !== null)
			{
				return $kept;
			}
		}

		return $this->deleteOffRuns($visitId);
	}

	/**
	 * The visit loses its activity first: the activity is gone whatever the cancel answers, and a cancel the held
	 * runs refused is made by the retry of the delete. The cancel reads the visit and its stop anew under the lock
	 * of the runs and leaves a visit the logist marked or one cancelled before as it is.
	 *
	 * @return Result|null null when the visit left the runs meanwhile, cancelled as one without a driver: it goes then
	 */
	private function keepInRun(int $visitId): ?Result
	{
		$this->visits->markActivityDeleted($visitId);
		$stop = $this->stopOf($visitId);
		if ($stop !== null)
		{
			// The runs show the stop as «activity deleted» whatever the cancel answers.
			RunChangeNotifier::getInstance()->addStopChange($stop);
		}

		$cancelled = $this->cancelVisit()->attempt($visitId);
		if (!$cancelled->isSuccess())
		{
			return (new Result())->addErrors($cancelled->getErrors());
		}

		if (($this->visits->get($visitId)['state'] ?? null) === VisitRepository::STATE_CANCELLED)
		{
			return null;
		}

		return (new Result())->setData(['isDeleted' => false]);
	}

	/**
	 * A visit without a driver goes together with its stop and its exclusion.
	 */
	private function deleteOffRuns(int $visitId): Result
	{
		$result = new Result();

		$isDeleted = false;
		$released = $this->releaseActivity()->execute(
			$visitId,
			function () use ($visitId, &$isDeleted): void {
				$isDeleted = $this->deleteReleased($visitId);
			},
		);
		if ($this->isKeptInRun($released))
		{
			// The stop was issued or given a driver while the visit was read: the visit stays in its run.
			return $this->keepInRun($visitId) ?? $result->addError(
				new Error('The stop of the visit kept changing while the visit was deleted', DeliveryErrorCode::BUSY),
			);
		}

		if (!$released->isSuccess())
		{
			return $result->addErrors($released->getErrors());
		}

		return $result->setData(['isDeleted' => $isDeleted]);
	}

	/**
	 * Made in the transaction of the release and under its lock, so the sync of the date never finds the visit active
	 * without its stop.
	 */
	private function deleteReleased(int $visitId): bool
	{
		if ($this->visits->get($visitId) === null)
		{
			return false;
		}

		(new VisitProductRepository())->replace($visitId, []);
		(new VisitEventRepository())->deleteByVisit($visitId);
		$this->visits->delete($visitId);

		return true;
	}

	private function isBusy(Result $result): bool
	{
		return $result->getErrorCollection()->getErrorByCode(DeliveryErrorCode::BUSY) !== null;
	}

	/**
	 * The release found the stop under its lock issued, or with a driver the logist gave it since the stop was read.
	 */
	private function isKeptInRun(Result $released): bool
	{
		$errors = $released->getErrorCollection();

		return $errors->getErrorByCode(DeliveryErrorCode::STOP_ISSUED) !== null
			|| $errors->getErrorByCode(DeliveryErrorCode::STOP_CHANGED) !== null
		;
	}

	/**
	 * A stop with a driver, or an issued one, keeps the visit in the run.
	 *
	 * @param StoredStop|null $stop
	 */
	private function staysInRun(?array $stop): bool
	{
		return $stop !== null && ($stop['driverId'] !== null || $stop['issueId'] !== null);
	}

	/**
	 * @return StoredStop|null
	 */
	private function stopOf(int $visitId): ?array
	{
		return $this->stops->listByActivityIds([$visitId])[$visitId] ?? null;
	}
}
