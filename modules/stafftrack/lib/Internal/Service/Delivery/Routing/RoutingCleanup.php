<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\LegRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\MatrixRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\OptimizationRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteBaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteFixRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverGroupOrder;

/**
 * The daily cleanup of the routing of the deliveries (PRD Р39, design 5.3): the travel matrix of a past date is not
 * counted again and goes, a date without stops keeps no legs, and a past date keeps the legs of its final routes only
 * — from the start of the issued route through its stops in the final order, with the gates before their stops, to its
 * finish. A date is past from the day before yesterday on, so no time zone of the portal still plans it. A past date
 * is pruned while it is among the last {@see PRUNE_DAYS} past dates only: its routes no longer change, so the cost of
 * a run does not grow with the history of the portal. The calculations of the order of every past date (PRD Д-17) go
 * at once, neither undone nor read any more: a date the runs missed does not keep them.
 *
 * Each step and each date stands alone: one that fails is logged with the date and the others go on.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type RouteBaseRow from RouteBaseRepository
 */
class RoutingCleanup
{
	/** The last past dates a run prunes: a run missed or a date failed is caught up by the next runs. */
	public const PRUNE_DAYS = 3;
	public const ORPHAN_CURSOR_OPTION = 'delivery_orphan_leg_scan_cursor';

	private const MODULE_ID = 'stafftrack';
	private const DATE_FORMAT = 'Y-m-d';

	public function __construct(
		private readonly MatrixRepository $matrices = new MatrixRepository(),
		private readonly LegRepository $legs = new LegRepository(),
		private readonly RunRepository $runs = new RunRepository(),
		private readonly StopRepository $stops = new StopRepository(),
		private readonly RouteBaseRepository $routeBases = new RouteBaseRepository(),
		private readonly OptimizationRepository $optimizations = new OptimizationRepository(),
	)
	{
	}

	/**
	 * @param Date $today the day of the server
	 */
	public function run(Date $today): void
	{
		$past = $this->shifted($today, -1);

		try
		{
			$this->matrices->deleteBefore($past);
		}
		catch (\Throwable $exception)
		{
			$this->log('the matrices before ' . $past->format(self::DATE_FORMAT) . ' are not deleted', $exception);
		}

		$this->deleteLegsWithoutStops();

		try
		{
			$this->optimizations->deleteBefore($past);
		}
		catch (\Throwable $exception)
		{
			$this->log('the calculations before ' . $past->format(self::DATE_FORMAT) . ' are not deleted', $exception);
		}

		try
		{
			$dates = $this->legs->listDates($this->shifted($past, -self::PRUNE_DAYS), $past);
		}
		catch (\Throwable $exception)
		{
			$this->log('the past dates are not read', $exception);

			return;
		}

		foreach ($dates as $date)
		{
			try
			{
				$this->prunePast($date);
			}
			catch (\Throwable $exception)
			{
				$this->log('the legs of ' . $date->format(self::DATE_FORMAT) . ' are not pruned', $exception);
			}
		}
	}

	private function deleteLegsWithoutStops(): void
	{
		try
		{
			$cursor = Option::get(self::MODULE_ID, self::ORPHAN_CURSOR_OPTION, '0');
			$bounds = explode(':', $cursor, 2);
			// Legs inserted after the sweep starts belong to the next sweep.
			$throughId = isset($bounds[1]) ? (int)$bounds[1] : $this->legs->lastId();
			$page = $this->legs->orphanDatePage((int)$bounds[0], $throughId);
		}
		catch (\Throwable $exception)
		{
			$this->log('the dates without stops are not read', $exception);

			return;
		}

		foreach ($page['dates'] as $date)
		{
			try
			{
				$this->legs->deleteByDate($date);
			}
			catch (\Throwable $exception)
			{
				$this->log('the legs of ' . $date->format(self::DATE_FORMAT) . ' are not deleted', $exception);
			}
		}
		$nextCursor = $page['nextId'] === 0 ? '0' : $page['nextId'] . ':' . $throughId;
		if ($nextCursor !== $cursor)
		{
			try
			{
				Option::set(self::MODULE_ID, self::ORPHAN_CURSOR_OPTION, $nextCursor);
			}
			catch (\Throwable $exception)
			{
				$this->log('the orphan leg scan cursor is not saved', $exception);
			}
		}
	}

	private function prunePast(Date $date): void
	{
		$run = $this->runs->findShared($date);
		if ($run === null)
		{
			return;
		}

		$stops = $this->stops->listByRun($run['id']);
		$snapshots = $this->routeBases->listByRuns([$run['id']])[$run['id']] ?? [];
		$driverIds = array_unique(array_filter(
			array_column($stops, 'driverId'),
			static fn(?int $driverId): bool => $driverId !== null,
		));

		$fixes = (new RouteFixRepository())->listByRun($run['id']);
		$untimedIds = $fixes === [] ? [] : FixedStopTimes::untimedIds($stops, $this->stops->listPlanTimesByRun($run['id']));
		$kept = [];
		$order = new DriverGroupOrder();
		foreach ($driverIds as $driverId)
		{
			$chain = $this->finalChain(
				$order->current($stops, $driverId),
				array_filter($snapshots[$driverId] ?? [], static fn (array $row): bool =>
					!isset($fixes[$driverId]) || $row['kind'] !== BasePlan::KIND_GATE || $row['planAt'] !== null
				),
				isset($fixes[$driverId]) ? $untimedIds : [],
			);
			foreach (LegGeometryService::legKeysOf($chain) as $legKey)
			{
				$kept[$fixes[$driverId]['mode'] ?? 'car'][$legKey] = true;
			}
		}

		foreach (DistributionSettingsRepository::TRAVEL_MODES as $mode)
		{
			$this->legs->forMode($mode)->deleteExcept($date, $kept[$mode] ?? []);
		}
	}

	/**
	 * @param list<StoredStop> $stops in the final order
	 * @param array<int, RouteBaseRow> $rows the bases of the issued route
	 * @param array<int, true> $untimedIds issued stops passed over by the planner
	 * @return list<string>
	 */
	private function finalChain(array $stops, array $rows, array $untimedIds): array
	{
		$chain = [];
		$gates = [];
		$finish = [];
		foreach ($rows as $row)
		{
			$key = PlaceKey::of($row['latitude'], $row['longitude']);
			if ($row['kind'] === 'start')
			{
				$chain[] = $key;
			}
			elseif ($row['kind'] === 'gate')
			{
				$gates[(int)$row['beforeStopId']][] = $key;
			}
			else
			{
				$finish[] = $key;
			}
		}

		foreach ($stops as $stop)
		{
			foreach ($gates[$stop['id']] ?? [] as $key)
			{
				$chain[] = $key;
			}

			if (!isset($untimedIds[$stop['id']]) && $stop['latitude'] !== null && $stop['longitude'] !== null)
			{
				$chain[] = PlaceKey::of($stop['latitude'], $stop['longitude']);
			}
		}

		return [...$chain, ...$finish];
	}

	private function shifted(Date $date, int $days): Date
	{
		return (new Date($date->format(self::DATE_FORMAT), self::DATE_FORMAT))->add($days . ' days');
	}

	/**
	 * The date and the class of the error only: the rows of a date hold coordinates.
	 */
	private function log(string $what, \Throwable $exception): void
	{
		AddMessage2Log(
			'RoutingCleanup: ' . $what . ': ' . $exception::class . ' at ' . $exception->getFile()
			. ':' . $exception->getLine(),
			self::MODULE_ID,
		);
	}
}
