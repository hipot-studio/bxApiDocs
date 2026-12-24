<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * The route of a driver before and after an order as the page shows it (PRD Д-13) and whether the order is better
 * (AC-17): by the key of harm of Д-10 on the shown values — the stops late or after the end of the day, the minutes
 * after the end of the day, the sum of the minutes late, the end, the time on the way. The page builds the message
 * «Порядок оптимизирован: …» of the differences (AC-19). The issued stops are not counted: their times are the ones
 * of the issue.
 *
 * @phpstan-type Shown array{
 *     start: ?int,
 *     end: ?int,
 *     meters: ?int,
 *     travelMinutes: int,
 *     lateCount: int,
 *     lateMinutes: int,
 * }
 * @phpstan-type Summary array{
 *     before: Shown,
 *     after: Shown,
 *     diff: array{meters: ?int, travelMinutes: int, lateCount: int, lateMinutes: int, endMinutes: ?int},
 *     unplacedStopIds: list<int>,
 * }
 */
final class OptimizationSummary
{
	private const STEP_SECONDS = 300;
	private const SECONDS_IN_MINUTE = 60;
	/** Km are shown to tenths below 10 km and whole above. */
	private const WHOLE_KM_FROM_METERS = 10000;
	private const TENTH_METERS = 100;
	private const KM_METERS = 1000;

	/**
	 * @param list<int> $issuedIds
	 */
	public function __construct(private readonly int $dayTo, private readonly array $issuedIds)
	{
	}

	/**
	 * @return Shown `start` — the departure as it is (the page shows it to the minute), `end` — rounded up to five
	 *     minutes, `meters` — rounded as the km are shown, null by the straight line, `travelMinutes` — rounded to the
	 *     nearest five, `lateCount` — the stops late to their window or ending after the end of the day, as the
	 *     counter «С опозданием» counts them (PRD И-8, AC-07): the return after the end of the day is not one,
	 *     `lateMinutes` — the minutes late to the window of each rounded up to five, summed
	 */
	public function shown(DriverPlan $plan): array
	{
		$lateCount = 0;
		$lateMinutes = 0;
		foreach ($this->counted($plan) as $stop)
		{
			$lateCount += $stop->lateSeconds > 0 || $stop->afterDayEnd ? 1 : 0;
			$lateMinutes += $stop->lateMinutes;
		}

		return [
			'start' => $plan->start,
			'end' => $plan->end === null ? null : $this->ceilToStep($plan->end),
			'meters' => $this->shownMeters($plan->meters),
			'travelMinutes' => intdiv($plan->travelSeconds + intdiv(self::STEP_SECONDS, 2), self::STEP_SECONDS)
				* self::STEP_SECONDS / self::SECONDS_IN_MINUTE,
			'lateCount' => $lateCount,
			'lateMinutes' => $lateMinutes,
		];
	}

	public function isBetter(DriverPlan $before, DriverPlan $after): bool
	{
		$arrivals = array_column($after->stops, 'arrival', 'id');
		foreach ($before->stops as $stop)
		{
			if ($stop->arrival !== null && ($arrivals[$stop->id] ?? null) === null)
			{
				return false;
			}
		}

		return $after->keepsReachableFinishesOf($before) && $this->harm($after) < $this->harm($before);
	}

	/**
	 * @param list<int> $unplacedStopIds the stops VROOM left out, placed by Д-10
	 * @return Summary `diff` — after minus before of the shown values, `endMinutes` and `meters` null when a route
	 *     has none
	 */
	public function of(DriverPlan $before, DriverPlan $after, array $unplacedStopIds): array
	{
		$was = $this->shown($before);
		$is = $this->shown($after);

		return [
			'before' => $was,
			'after' => $is,
			'diff' => [
				'meters' => $was['meters'] === null || $is['meters'] === null ? null : $is['meters'] - $was['meters'],
				'travelMinutes' => $is['travelMinutes'] - $was['travelMinutes'],
				'lateCount' => $is['lateCount'] - $was['lateCount'],
				'lateMinutes' => $is['lateMinutes'] - $was['lateMinutes'],
				'endMinutes' => $was['end'] === null || $is['end'] === null
					? null
					: intdiv($is['end'] - $was['end'], self::SECONDS_IN_MINUTE)
				,
			],
			'unplacedStopIds' => $unplacedStopIds,
		];
	}

	/**
	 * @return array{int, int, int, int, int}
	 */
	private function harm(DriverPlan $plan): array
	{
		$shown = $this->shown($plan);
		$end = $shown['end'] ?? 0;

		return [
			$shown['lateCount'],
			intdiv(max(0, $end - $this->dayTo), self::SECONDS_IN_MINUTE),
			$shown['lateMinutes'],
			$end,
			$shown['travelMinutes'],
		];
	}

	/**
	 * @return list<StopPlan>
	 */
	private function counted(DriverPlan $plan): array
	{
		return array_values(array_filter(
			$plan->stops,
			fn (StopPlan $stop): bool => !in_array($stop->id, $this->issuedIds, true),
		));
	}

	private function shownMeters(?int $meters): ?int
	{
		if ($meters === null)
		{
			return null;
		}

		$step = $meters < self::WHOLE_KM_FROM_METERS ? self::TENTH_METERS : self::KM_METERS;

		return (int)round($meters / $step) * $step;
	}

	private function ceilToStep(int $seconds): int
	{
		return intdiv($seconds + self::STEP_SECONDS - 1, self::STEP_SECONDS) * self::STEP_SECONDS;
	}
}
