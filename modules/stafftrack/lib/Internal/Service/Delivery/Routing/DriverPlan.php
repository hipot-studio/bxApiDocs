<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * The plan of the route of a driver. Times are seconds from midnight, the page rounds them (PRD Д-13).
 */
final class DriverPlan
{
	/**
	 * @param int|null $start the departure from the start base; without one, the start of the work at the first stop;
	 *     the one fixed at the issue for an issued route; null without stops
	 * @param int|null $end the arrival at the last finish base, without one the departure from the last stop
	 *     (PRD Д-2); null without stops
	 * @param int|null $meters by roads from the start to the end; null by the straight line (PRD Д-14)
	 * @param int $travelSeconds the way with the reserve, without the waiting and the time at the stops
	 * @param bool $fits the end is not later than the end of the working day
	 * @param int $lateCount the stops not issued that come after the end of their window
	 * @param bool $incomplete a stop not fixed at the issue, a base or the way to it has no road time: the km, the way
	 *     and the end leave out the way to it and from it (PRD Д-8)
	 * @param list<StopPlan> $stops in the order of the route
	 * @param list<BasePlan> $bases in the order of the route: the start, the gates before their stops, the finishes;
	 *     none without a start base
	 */
	public function __construct(
		public readonly ?int $start,
		public readonly ?int $end,
		public readonly ?int $meters,
		public readonly int $travelSeconds,
		public readonly bool $fits,
		public readonly int $lateCount,
		public readonly bool $incomplete,
		public readonly array $stops,
		public readonly array $bases,
		public readonly string $travelMode = 'car',
		public readonly ?int $dayTo = null,
		public readonly ?int $serviceSeconds = null,
		public readonly string $source = PlanInput::SOURCE_ROADS,
		public readonly ?string $straightReason = null,
	)
	{
	}

	public function keepsReachableFinishesOf(self $before): bool
	{
		$reached = [];
		foreach ($this->bases as $row)
		{
			if ($row->kind === BasePlan::KIND_FINISH && $row->at !== null)
			{
				['id' => $id, 'key' => $key] = $row->base;
				$reached[$id][$key] = ($reached[$id][$key] ?? 0) + 1;
			}
		}

		foreach ($before->bases as $row)
		{
			if ($row->kind !== BasePlan::KIND_FINISH || $row->at === null)
			{
				continue;
			}
			['id' => $id, 'key' => $key] = $row->base;
			if (($reached[$id][$key] ?? 0) === 0)
			{
				return false;
			}
			$reached[$id][$key]--;
		}

		return true;
	}
}
