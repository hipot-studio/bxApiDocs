<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\PlanInput;

/**
 * The working day of a driver for the goals that build routes, in minutes from midnight: the day starts at the first
 * stop of the route and fits when the driver leaves the last stop no later than its end. Today the day starts no
 * earlier than now, rounded up to five minutes.
 *
 * With the time of the way of a date ({@see RouteTimeline}) the day also has the bases of the route of the driver
 * (design 10.3): the start, the finishes of an issued route and the bases the goods of each stop may come from.
 *
 * @phpstan-import-type PlanBase from PlanInput
 * @phpstan-import-type PlanFixed from PlanInput
 * @phpstan-import-type PlanTimes from StopRepository
 */
final class DayParams
{
	private const START_STEP_MINUTES = 5;

	/**
	 * @param int|null $notBefore the current time for today's date, in minutes from midnight; null for another date
	 * @param PlanBase|null $start the base the route leaves at the start of the day; null — «Без базы»: the route
	 *     starts at its first stop and comes to no base
	 * @param list<PlanBase>|null $finishes the finishes of an issued route as they were issued; null — the ones of the
	 *     start and of the bases of the stops
	 * @param (\Closure(int): list<?PlanBase>)|null $stopBases the bases the goods of a stop may come from by the
	 *     identifier of the stop, {@see \Bitrix\StaffTrack\Internal\Service\Delivery\Routing\BaseRules::stopBases()}
	 * @param array<int, int> $issuedAt when an issued stop was issued, in seconds from the midnight of the date, by
	 *     the identifier of the stop
	 * @param PlanFixed|null $fixed the route snapshot of the last issue
	 * @param array<int, PlanTimes> $planTimes the times fixed when the stops were issued, by stop id
	 */
	public function __construct(
		public readonly int $dayFrom,
		public readonly int $dayTo,
		public readonly int $serviceMinutes,
		public readonly ?int $notBefore = null,
		public readonly ?array $start = null,
		public readonly ?array $finishes = null,
		private readonly ?\Closure $stopBases = null,
		public readonly array $issuedAt = [],
		public readonly ?array $fixed = null,
		public readonly array $planTimes = [],
	)
	{
	}

	/**
	 * Returns the time the route starts at its first stop.
	 */
	public function start(): int
	{
		return max($this->dayFrom, $this->notBeforeRounded() ?? $this->dayFrom);
	}

	public function notBeforeRounded(): ?int
	{
		if ($this->notBefore === null)
		{
			return null;
		}

		return intdiv($this->notBefore + self::START_STEP_MINUTES - 1, self::START_STEP_MINUTES)
			* self::START_STEP_MINUTES;
	}

	/**
	 * @return list<?PlanBase> the bases of the zones of the point of the stop, null for a zone without one; none
	 *     outside the zones or without the bases
	 */
	public function stopBases(int $stopId): array
	{
		return $this->stopBases === null ? [] : ($this->stopBases)($stopId);
	}
}
