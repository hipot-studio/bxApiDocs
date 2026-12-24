<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;

/**
 * The drivers whose issued sheet changed its order: an issued stop of the driver is no more at the number it was issued
 * with ({@see SheetNumbers::changedDriverIds()}). A stop that is not issued and whose visit is dead — gone, not active
 * or without its activity in CRM — is not printed, so it takes no number and moves nothing. One rule for the day and
 * for the counters of the section.
 *
 * @phpstan-import-type SheetStop from StopRepository
 */
class ChangedSheets
{
	private readonly StopRepository $stops;
	private readonly VisitRepository $visits;

	public function __construct(?StopRepository $stops = null, ?VisitRepository $visits = null)
	{
		$this->stops = $stops ?? new StopRepository();
		$this->visits = $visits ?? new VisitRepository();
	}

	/**
	 * @param list<int> $runIds
	 * @return array<int, list<int>> run id => the drivers whose sheet changed, ascending; a run without such a driver
	 *     is absent
	 */
	public function driverIdsByRun(array $runIds): array
	{
		$runIds = array_values(array_unique(array_map('intval', $runIds)));
		if ($runIds === [])
		{
			return [];
		}

		$stopsByRun = $this->stops->listSheetByRuns($runIds);
		$deadVisitIds = $this->deadVisitIds(array_merge(...array_values($stopsByRun)));
		$changed = [];
		foreach ($stopsByRun as $runId => $runStops)
		{
			$driverIds = $this->changedDriverIdsOf($runStops, $deadVisitIds);
			if ($driverIds !== [])
			{
				$changed[$runId] = $driverIds;
			}
		}

		return $changed;
	}

	/**
	 * The drivers of the run whose sheet changed, over the stops of the run already read.
	 *
	 * @param list<SheetStop> $runStops
	 * @param array<int, true> $deadVisitIds the visits that are gone, not active or without their activity in CRM;
	 *     only the visits of the stops that are not issued matter
	 * @return list<int> ascending
	 */
	public function changedDriverIdsOf(array $runStops, array $deadVisitIds): array
	{
		return (new SheetNumbers())->changedDriverIds(array_values(array_filter(
			$runStops,
			static fn (array $stop): bool => $stop['issueId'] !== null
				|| $stop['visitId'] === null
				|| !isset($deadVisitIds[$stop['visitId']]),
		)));
	}

	/**
	 * @param list<SheetStop> $stops
	 * @return array<int, true> the dead visits of the stops that are not issued
	 */
	private function deadVisitIds(array $stops): array
	{
		$visitIds = [];
		foreach ($stops as $stop)
		{
			if ($stop['issueId'] === null && $stop['visitId'] !== null)
			{
				$visitIds[$stop['visitId']] = $stop['visitId'];
			}
		}
		if ($visitIds === [])
		{
			return [];
		}

		$states = $this->visits->listActiveStatesByIds(array_values($visitIds));
		$deadIds = [];
		foreach ($visitIds as $visitId)
		{
			$state = $states[$visitId] ?? null;
			if ($state === null || $state['isActivityDeleted'] || $state['activityId'] === null)
			{
				$deadIds[$visitId] = true;
			}
		}

		return $deadIds;
	}
}
