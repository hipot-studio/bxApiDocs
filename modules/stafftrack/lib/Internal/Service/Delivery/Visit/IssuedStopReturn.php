<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Repository\Delivery\SheetRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;

/**
 * Takes issued stops that are not marked off the sheet of their driver back to the plan: the stops lose the issue, the
 * number on the sheet, the planned times, the driver and the place. A stop of a visit the manager cancelled leaves the
 * deliveries instead ({@see CancelledVisitRelease}). The printed sheets of the former drivers are marked as left.
 *
 * Neither takes the lock nor opens a transaction: the command calls it under the lock of the runs of the stops and in
 * its own transaction, with the stops read under that lock.
 *
 * @phpstan-import-type ReturnStop from StopRepository
 */
class IssuedStopReturn
{
	private readonly StopRepository $stops;
	private readonly SheetRepository $sheets;
	private readonly VisitJournal $journal;
	private readonly CancelledVisitRelease $release;

	public function __construct(
		?StopRepository $stops = null,
		?SheetRepository $sheets = null,
		?VisitJournal $journal = null,
		?CancelledVisitRelease $release = null,
	)
	{
		$this->stops = $stops ?? new StopRepository();
		$this->sheets = $sheets ?? new SheetRepository();
		$this->journal = $journal ?? new VisitJournal();
		$this->release = $release ?? new CancelledVisitRelease(stops: $this->stops);
	}

	/**
	 * @param list<ReturnStop> $stops issued stops with a driver and without a mark, read under the lock
	 * @param string $date date of the runs, 'Y-m-d'
	 * @return list<int> identifiers of the stops returned to the plan; a released stop of a cancelled visit is not one
	 */
	public function returnHeld(int $runId, string $date, array $stops, int $userId): array
	{
		return $this->returnWithOutcome($runId, $date, $stops, $userId)['returnedStopIds'];
	}

	/**
	 * @param list<ReturnStop> $stops
	 * @return array{returnedStopIds: list<int>, changed: bool}
	 */
	public function returnWithOutcome(int $runId, string $date, array $stops, int $userId): array
	{
		// Lock all visits in ID order before updating stops. A concurrent restore must either win or wait.
		$visitIds = array_values(array_filter(array_column($stops, 'visitId')));
		$states = (new VisitRepository())->lockActiveStatesByIds($visitIds);
		$stopIds = array_column($stops, 'id');
		if ($this->stops->returnIssued($runId, $stopIds) === 0)
		{
			return ['returnedStopIds' => [], 'changed' => false];
		}

		$current = $this->stops->returnStopsByIds($runId, $stopIds);
		$visitsByDriver = [];
		$returned = [];
		$driverIds = [];
		foreach ($stops as $stop)
		{
			$row = $current[$stop['id']] ?? null;
			if ($row === null || $row['issueId'] !== null || $row['driverId'] !== null)
			{
				continue;
			}

			if ($stop['driverId'] !== null)
			{
				$driverIds[$stop['driverId']] = $stop['driverId'];
			}

			if (($states[$row['visitId']]['isCancelled'] ?? false) && $this->release->releaseCandidate($row, $userId))
			{
				continue;
			}

			$returned[] = $stop['id'];
			if ($row['visitId'] !== null)
			{
				$visitsByDriver[(int)$stop['driverId']][] = $row['visitId'];
			}
		}

		foreach ($visitsByDriver as $driverId => $visitIds)
		{
			$this->journal->recordMany($visitIds, VisitJournal::TYPE_RETURNED, [
				'driverId' => $driverId,
				'date' => $date,
			], $userId);
		}

		$this->sheets->markLeft($runId, array_values($driverIds), new DateTime());

		return ['returnedStopIds' => $returned, 'changed' => true];
	}
}
