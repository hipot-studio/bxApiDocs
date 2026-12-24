<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * A base on the route of a driver (design 10.3): where it starts, where it comes for the goods of a zone and where it
 * finishes. The route takes no time at a base. Times are seconds from midnight, the page rounds them (PRD Д-13).
 *
 * @phpstan-import-type PlanBase from PlanInput
 */
final class BasePlan
{
	public const KIND_START = 'start';
	public const KIND_GATE = 'gate';
	public const KIND_FINISH = 'finish';

	/**
	 * @param string $kind {@see self::KIND_START}, {@see self::KIND_GATE} before the first stop of a zone and before
	 *     a stop whose goods were not loaded at the last visit, {@see self::KIND_FINISH} after the last stop
	 * @param PlanBase $base
	 * @param int|null $beforeStopId the stop a gate comes before; null for the start and a finish
	 * @param int|null $at the departure from the start, the arrival at a gate or a finish; null — no way to it
	 */
	public function __construct(
		public readonly string $kind,
		public readonly array $base,
		public readonly ?int $beforeStopId,
		public readonly ?int $at,
	)
	{
	}
}
