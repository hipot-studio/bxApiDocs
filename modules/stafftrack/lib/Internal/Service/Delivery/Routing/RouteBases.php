<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * The visits of the bases on one route (design 10.3, PRD «База» SC-007, AC-016a): a stop takes its goods at the base
 * of its zone, and the route comes to that base before it unless a visit already covers it. The start counts as a
 * visit at the departure from it. A visit covers the stop when it is not earlier than the moment the goods could be
 * loaded: the issue of an issued stop, now for the rest. A route without a start comes to no base.
 *
 * @phpstan-import-type PlanBase from PlanInput
 */
final class RouteBases
{
	/** @var array<int, int> the time of the last visit by base id */
	private array $visits = [];

	/**
	 * @param PlanBase|null $start null — «Без базы»
	 * @param int $startAt the departure from the start
	 */
	public function __construct(
		private readonly ?array $start,
		int $startAt,
	)
	{
		if ($start !== null)
		{
			$this->visit($start, $startAt);
		}
	}

	/**
	 * @param PlanBase $base
	 * @param int $at the arrival at the base: the route takes no time at it
	 */
	public function visit(array $base, int $at): void
	{
		$this->visits[$base['id']] = $at;
	}

	/**
	 * The base of a stop of the route: of the bases of its zones the start, else the first one visited, else the
	 * first one.
	 *
	 * @param list<?PlanBase> $options {@see BaseRules::stopBases()}
	 * @return PlanBase|null null on a route without a start, outside the zones or when that zone has no base
	 */
	public function baseFor(array $options): ?array
	{
		if ($this->start === null || $options === [])
		{
			return null;
		}

		foreach ($options as $base)
		{
			if ($base !== null && $base['id'] === $this->start['id'])
			{
				return $base;
			}
		}

		foreach ($options as $base)
		{
			if ($base !== null && isset($this->visits[$base['id']]))
			{
				return $base;
			}
		}

		return $options[0];
	}

	/**
	 * @param list<?PlanBase> $options {@see BaseRules::stopBases()}
	 * @param int|null $threshold the visit counts from this time: the issue of an issued stop, now for the rest;
	 *     null — any visit
	 * @return PlanBase|null the base to come to right before the stop, again when the route has been there; null when
	 *     a visit covers the stop or it has no base
	 */
	public function gateFor(array $options, ?int $threshold, ?GeometryPlanClock $geometryClock = null): ?array
	{
		$base = $this->baseFor($options);
		if ($base === null)
		{
			return null;
		}

		$at = $this->visits[$base['id']] ?? null;
		if ($geometryClock !== null && $at !== null && $threshold !== null)
		{
			$geometryClock->recordGateCheck($at, $threshold);
		}

		return $at !== null && ($threshold === null || $at >= $threshold) ? null : $base;
	}

	/**
	 * The bases the route finishes at: the start and the bases of its stops, the ones «Старт + финиш».
	 *
	 * @param list<PlanBase> $stopBases the bases of the stops, {@see self::baseFor()}
	 * @return list<PlanBase> each base once; none on a route without a start
	 */
	public function finishSet(array $stopBases): array
	{
		if ($this->start === null)
		{
			return [];
		}

		$finishes = [];
		foreach ([$this->start, ...$stopBases] as $base)
		{
			if ($base['finish'] && !isset($finishes[$base['id']]))
			{
				$finishes[$base['id']] = $base;
			}
		}

		return array_values($finishes);
	}
}
