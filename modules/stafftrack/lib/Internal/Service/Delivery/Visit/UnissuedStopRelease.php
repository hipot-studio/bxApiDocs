<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;

/**
 * Takes a driver off the stops he has not been issued: they go to «No driver». A stop whose visit the manager
 * cancelled leaves the deliveries instead ({@see CancelledVisitRelease}).
 *
 * Neither takes the lock nor opens a transaction: the command calls it under the lock of the runs and in its own
 * transaction, with the stops read under that lock.
 *
 * @phpstan-import-type ReturnStop from StopRepository
 */
class UnissuedStopRelease
{
	private readonly StopRepository $stops;
	private readonly VisitRepository $visits;
	private readonly VisitJournal $journal;
	private readonly CancelledVisitRelease $release;

	public function __construct(
		?StopRepository $stops = null,
		?VisitRepository $visits = null,
		?VisitJournal $journal = null,
		?CancelledVisitRelease $release = null,
	)
	{
		$this->stops = $stops ?? new StopRepository();
		$this->visits = $visits ?? new VisitRepository();
		$this->journal = $journal ?? new VisitJournal();
		$this->release = $release ?? new CancelledVisitRelease(stops: $this->stops);
	}

	/**
	 * @param list<ReturnStop> $stops the unissued stops of the driver read under the lock
	 * @return int number of the stops taken from the driver, the released ones included
	 */
	public function release(int $runId, int $driverId, array $stops, int $userId): int
	{
		$cancelledVisitIds = $this->cancelledVisitIdsOf($stops);
		$released = 0;
		$stopIds = [];
		$visitIds = [];
		foreach ($stops as $stop)
		{
			if (
				$stop['visitId'] !== null
				&& isset($cancelledVisitIds[$stop['visitId']])
				&& $this->release->releaseIfCancelled($stop, $userId)
			)
			{
				$released++;

				continue;
			}

			$stopIds[] = $stop['id'];
			if ($stop['visitId'] !== null)
			{
				$visitIds[] = $stop['visitId'];
			}
		}

		$unassigned = $this->stops->unassign($runId, $driverId, $stopIds);

		// The copies of the visits in CRM show the driver; a change of the driver is not an entry of the history.
		$this->journal->recordMany($visitIds, VisitJournal::TYPE_COPY, [], $userId);

		return $unassigned + $released;
	}

	/**
	 * The visits of the stops that the manager cancelled in their run, read in one go: only their stops go to the
	 * release, which reads its visit again.
	 *
	 * @param list<ReturnStop> $stops
	 * @return array<int, true> by identifier of the visit
	 */
	private function cancelledVisitIdsOf(array $stops): array
	{
		$visitIds = [];
		foreach ($stops as $stop)
		{
			if ($stop['visitId'] !== null)
			{
				$visitIds[] = $stop['visitId'];
			}
		}

		$cancelled = [];
		foreach ($this->visits->listActiveStatesByIds($visitIds) as $visitId => $state)
		{
			if ($state['isCancelled'])
			{
				$cancelled[$visitId] = true;
			}
		}

		return $cancelled;
	}
}
