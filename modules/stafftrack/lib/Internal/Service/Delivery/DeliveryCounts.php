<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DeliveryCounterRepository;

/**
 * The three steps of the process of the deliveries section, one rule for the pill of the section, the search and the
 * item of the menu of the portal, and the counters of the dates of the calendar. The points are those of
 * {@see DeliveryCounterRepository}: with the activity not deleted and not removed from their date.
 *
 * The totals of a step take the window of the step ({@see DeliveryCounterRepository::stepWindow()}: seven days back
 * from today) and never a cancelled visit. The counters of the dates are not cut by the window and take the cancelled
 * visits of the stops as they were: a date can carry a point the totals no more hold.
 *
 * - `unassigned` — the points without a driver: the stops without one and the visits without a stop, up to today;
 * - `awaitingIssue` — the points with a driver that are not issued, up to today, and on today the issued points of a
 *   driver whose issued sheet changed its order, which the issue gives again;
 * - `awaitingMarks` — the issued points without a mark on the dates before today: today is still going on.
 *
 * @phpstan-type StepCounts array{unassigned: int, awaitingIssue: int, awaitingMarks: int}
 * @phpstan-type ChangedRun array{date: string, driverIds: list<int>}
 */
class DeliveryCounts
{
	/** @var StepCounts */
	public const ZERO = ['unassigned' => 0, 'awaitingIssue' => 0, 'awaitingMarks' => 0];

	private const DATE_FORMAT = 'Y-m-d';

	private readonly DeliveryCounterRepository $repository;
	private readonly ChangedSheets $changedSheets;

	public function __construct(?DeliveryCounterRepository $repository = null, ?ChangedSheets $changedSheets = null)
	{
		$this->repository = $repository ?? new DeliveryCounterRepository();
		$this->changedSheets = $changedSheets ?? new ChangedSheets();
	}

	/**
	 * @param Date|null $from the first date, inclusive; null — no start
	 * @param Date|null $to the last date, inclusive; null — no end
	 * @param array<int, ChangedRun>|null $changedRuns the changed runs of the same period as
	 *     {@see self::changedRuns()} gives them, when the caller has read them; null — read them
	 * @return array<string, StepCounts> 'Y-m-d' => counts, dates ascending; a date with nothing to count is absent
	 */
	public function byDates(Date $today, ?Date $from = null, ?Date $to = null, ?array $changedRuns = null): array
	{
		$counts = $this->repository->stopCountsByDate($today, $from, $to);
		foreach ($this->repository->freeVisitCountsByDate($from, $to) as $date => $count)
		{
			$counts[$date] ??= self::ZERO;
			$counts[$date]['unassigned'] += $count;
		}
		foreach ($this->changedSheetCounts($changedRuns ?? $this->changedRuns($today, $from, $to)) as $date => $count)
		{
			$counts[$date] ??= self::ZERO;
			$counts[$date]['awaitingIssue'] += $count;
		}

		$counts = array_filter($counts, static fn (array $dateCounts): bool => array_sum($dateCounts) > 0);
		ksort($counts, SORT_STRING);

		return $counts;
	}

	/**
	 * @return StepCounts the points of every step in its window on the day, as the search finds them
	 */
	public function totals(Date $today): array
	{
		return [
			'unassigned' => $this->repository->countPicked(DeliveryCounterRepository::STEP_UNASSIGNED, $today),
			'awaitingIssue' => $this->repository->countPicked(
				DeliveryCounterRepository::STEP_AWAITING_ISSUE,
				$today,
				$this->stepChangedSheets($today),
			),
			'awaitingMarks' => $this->repository->countPicked(DeliveryCounterRepository::STEP_AWAITING_MARKS, $today),
		];
	}

	/**
	 * The drivers whose issued sheet of today changed its order: the issue gives their points again, so the step
	 * `awaitingIssue` takes them.
	 *
	 * @return array<int, list<int>> run id => driver ids
	 */
	public function stepChangedSheets(Date $today): array
	{
		return array_map(
			static fn (array $changedRun): array => $changedRun['driverIds'],
			$this->changedRuns($today, $today, $today),
		);
	}

	/**
	 * The shared runs of the period from today on where the issued sheet of a driver changed its order
	 * ({@see ChangedSheets}): the issue gives the issued points of such a driver again.
	 *
	 * @return array<int, ChangedRun> run id => the date of the run and the drivers whose sheet changed
	 */
	public function changedRuns(Date $today, ?Date $from = null, ?Date $to = null): array
	{
		if ($from === null || $from->format(self::DATE_FORMAT) < $today->format(self::DATE_FORMAT))
		{
			$from = $today;
		}
		if ($to !== null && $to->format(self::DATE_FORMAT) < $from->format(self::DATE_FORMAT))
		{
			return [];
		}

		$runDates = $this->repository->runDatesWithIssuedStopsFrom($from, $to);
		$changedRuns = [];
		foreach ($this->changedSheets->driverIdsByRun(array_keys($runDates)) as $runId => $driverIds)
		{
			$changedRuns[$runId] = ['date' => $runDates[$runId], 'driverIds' => $driverIds];
		}

		return $changedRuns;
	}

	/**
	 * The issued points of the drivers whose issued sheet changed its order, by the dates of their runs.
	 *
	 * @param array<int, ChangedRun> $changedRuns
	 * @return array<string, int> 'Y-m-d' => number
	 */
	private function changedSheetCounts(array $changedRuns): array
	{
		if ($changedRuns === [])
		{
			return [];
		}

		$issuedPoints = $this->repository->issuedPointsByRunDriver(array_keys($changedRuns));
		$counts = [];
		foreach ($changedRuns as $runId => $changedRun)
		{
			$date = $changedRun['date'];
			foreach ($changedRun['driverIds'] as $driverId)
			{
				$counts[$date] = ($counts[$date] ?? 0) + ($issuedPoints[$runId][$driverId] ?? 0);
			}
		}

		return $counts;
	}
}
