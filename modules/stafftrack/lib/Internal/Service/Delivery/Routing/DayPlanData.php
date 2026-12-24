<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteBaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteFixRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/**
 * What the plan of a date is read from ({@see DayPlanInputReader}): the input of {@see DayPlanner}, the bases of the
 * date and the routes as their issues fixed them.
 *
 * @phpstan-import-type PlanDriver from PlanInput
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type PlanTimes from StopRepository
 * @phpstan-import-type RouteBaseRow from RouteBaseRepository
 * @phpstan-import-type RouteFix from RouteFixRepository
 * @phpstan-type RoadInputs array{placeKeys: list<string>, modes: list<string>}
 */
final class DayPlanData
{
	/** The roads of the date are not counted yet: the plan waits for them. */
	public const SOURCE_PENDING = 'pending';
	/** A date by roads goes by the straight line: the roads did not answer or were not waited for (PRD Д-9). */
	public const STRAIGHT_OUTAGE = 'outage';
	/** A date by roads goes by the straight line: it has more places than the roads count (PRD Д-9, А-14). */
	public const STRAIGHT_LIMIT = 'limit';

	/**
	 * @param PlanInput|null $input null while the plan is {@see self::SOURCE_PENDING}
	 * @param string $source {@see PlanInput::SOURCE_ROADS}, {@see PlanInput::SOURCE_STRAIGHT} or
	 *     {@see self::SOURCE_PENDING}
	 * @param list<StoredStop> $stops the stops planned, as they are planned
	 * @param array<int, RouteFix> $fixes the fixation of each issued route by driver id
	 * @param array<int, list<RouteBaseRow>> $snapshots the bases of each issued route as it was issued, by driver id
	 * @param array<int, PlanTimes> $planTimes the times the issues fixed, by stop id
	 * @param string $settingsVersion the version of the route settings used by the plan
	 * @param string|null $straightReason why a date by roads goes by the straight line: {@see self::STRAIGHT_OUTAGE}
	 *     or {@see self::STRAIGHT_LIMIT}; null otherwise, and for a portal without routing
	 * @param RoadInputs|null $roadInputs the place keys and travel modes required by a stored road plan
	 * @param array<int, DriverPlan>|null $readyPlans plans already calculated from stored roads by driver id
	 * @param list<PlanDriver> $plannedDriverInputs driver inputs of the ready plans
	 */
	public function __construct(
		public readonly ?PlanInput $input,
		public readonly string $source,
		public readonly DayBaseFacts $facts,
		public readonly array $stops,
		public readonly array $fixes,
		public readonly array $snapshots,
		public readonly array $planTimes,
		public readonly string $settingsVersion,
		public readonly ?string $straightReason = null,
		public readonly ?array $roadInputs = null,
		public readonly ?array $readyPlans = null,
		public readonly array $plannedDriverInputs = [],
	)
	{
	}
}
