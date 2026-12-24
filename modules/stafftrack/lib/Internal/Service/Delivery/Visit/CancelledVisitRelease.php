<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

use Bitrix\StaffTrack\Internal\Repository\Delivery\StopExclusionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;

/**
 * A visit the manager cancelled while it stays in the run of its driver leaves the deliveries once the logist takes
 * the driver off its stop or takes the stop off the date, the way a cancel of a visit without a driver takes it: the
 * visit becomes cancelled, its stop and its exclusion go. The entry «cancelled» of the deal history was written by
 * the cancel, so the copy in CRM is only refreshed. An issued stop keeps its visit: the sheet of the driver is handed
 * out.
 *
 * Neither takes the lock nor opens a transaction: the command of the logist calls it under the lock of the runs of
 * the stop and in its own transaction, with the stop read under that lock.
 *
 * @phpstan-import-type ReturnStop from StopRepository
 * @phpstan-import-type StoredVisit from VisitRepository
 */
class CancelledVisitRelease
{
	private readonly VisitRepository $visits;
	private readonly StopRepository $stops;
	private readonly StopExclusionRepository $exclusions;

	public function __construct(
		?VisitRepository $visits = null,
		?StopRepository $stops = null,
		?StopExclusionRepository $exclusions = null,
	)
	{
		$this->visits = $visits ?? new VisitRepository();
		$this->stops = $stops ?? new StopRepository();
		$this->exclusions = $exclusions ?? new StopExclusionRepository();
	}

	/**
	 * Whether the stop is an unissued one of a visit the manager cancelled in its run: the check a command makes
	 * before the lock; under the lock the release decides again.
	 *
	 * @param ReturnStop $stop
	 */
	public function isCancelled(array $stop): bool
	{
		return $this->cancelledVisitOf($stop) !== null;
	}

	/**
	 * @param ReturnStop $stop the stop read under the lock of its runs
	 * @param int $userId the logist who takes the driver or the stop away
	 * @return bool true when the visit is released and its stop is gone; false when the stop is not an unissued one
	 *     of a visit cancelled in its run, the activity of the visit was restored since the read, or the stop left
	 *     these runs: nothing is changed then
	 */
	public function releaseIfCancelled(array $stop, int $userId): bool
	{
		return $this->isCancelled($stop) && $this->releaseCandidate($stop, $userId);
	}

	/** @param ReturnStop $stop a candidate from a single or batched cancellation check */
	public function releaseCandidate(array $stop, int $userId): bool
	{
		$visitId = $stop['visitId'];
		// This conditional write rechecks the current cancellation even if a restore raced the caller's read.
		if ($visitId === null || $stop['issueId'] !== null || !$this->visits->releaseCancelled($visitId))
		{
			return false;
		}

		if (!$this->stops->deleteIf($stop['id'], $stop['runId']))
		{
			// The stop left these runs: the visit stays as it was.
			$this->visits->setState($visitId, VisitRepository::STATE_ACTIVE);

			return false;
		}

		$this->exclusions->deleteByActivity($visitId);
		(new VisitJournal(visits: $this->visits))->record($visitId, VisitJournal::TYPE_COPY, [], $userId);

		return true;
	}

	/**
	 * @param ReturnStop $stop
	 * @return StoredVisit|null
	 */
	private function cancelledVisitOf(array $stop): ?array
	{
		if ($stop['visitId'] === null || $stop['issueId'] !== null)
		{
			return null;
		}

		$visit = $this->visits->get($stop['visitId']);
		if ($visit === null || $visit['state'] !== VisitRepository::STATE_ACTIVE || $visit['cancelledBy'] === null)
		{
			return null;
		}

		return $visit;
	}
}
