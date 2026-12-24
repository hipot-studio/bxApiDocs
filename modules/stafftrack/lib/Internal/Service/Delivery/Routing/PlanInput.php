<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * What the plan of a date is counted from. Times are seconds from midnight of the date, durations are seconds.
 *
 * @phpstan-type PlanBase array{id: int, key: string, finish: bool}
 * @phpstan-type PlanBaseRow array{kind: string, base: PlanBase, beforeStopId: ?int, at: ?int}
 * @phpstan-type PlanFixed array{
 *     dayTo?: ?int,
 *     start: ?int,
 *     end: int,
 *     travelSeconds: int,
 *     meters: ?int,
 *     bases: list<PlanBaseRow>,
 * }
 * @phpstan-type PlanStop array{
 *     id: int,
 *     key: ?string,
 *     from: ?int,
 *     to: ?int,
 *     serviceSeconds: ?int,
 *     issued: bool,
 *     issuing?: bool,
 *     issuedNumber?: ?int,
 *     issuedAt: ?int,
 *     fixedArrival: ?int,
 *     fixedDeparture: ?int,
 *     untimed: bool,
 *     bases: list<?PlanBase>,
 * }
 * @phpstan-type PlanDriver array{
 *     driverId: int,
 *     mode?: string,
 *     source?: string,
 *     straightReason?: ?string,
 *     dayFrom?: int,
 *     dayTo?: int,
 *     scheduleFrom?: ?int,
 *     scheduleTo?: ?int,
 *     notBefore?: ?int,
 *     timeZone?: ?string,
 *     serviceSeconds?: int,
 *     travel?: TravelTimes,
 *     start: ?PlanBase,
 *     fixed: ?PlanFixed,
 *     stops: list<PlanStop>,
 * }
 */
final class PlanInput
{
	public const SOURCE_ROADS = 'roads';
	public const SOURCE_STRAIGHT = 'straight';

	/**
	 * @param int $dayFrom the start of the working day
	 * @param int $dayTo the end of the working day
	 * @param int $serviceSeconds the time at a stop of the portal, for a stop without its own
	 * @param int|null $notBefore today: the current time, the plan rounds it up to five minutes (PRD Д-7); null for
	 *     another date
	 * @param TravelTimes $travel the way between the places
	 * @param string $source {@see self::SOURCE_ROADS} or {@see self::SOURCE_STRAIGHT}: by the straight line the plan
	 *     has no km
	 * @param list<PlanDriver> $drivers the routes of the drivers:
	 *     - start: the base the route starts from, null — «Без базы»: the route starts at the first stop and comes to
	 *       no base (PRD Д-3, AC-014). A base is its id, the key of its place and whether the route finishes at it
	 *       (the mode «Старт + финиш»);
	 *     - fixed: the fixation of the issue, null — the route is not issued: its departure from the start, end, way
	 *       and km, and the rows of its bases (`route_base`) as they were issued — the kind (start, gate, finish),
	 *       the base, the stop a gate comes before and the time at it. The start and the finishes of an issued route
	 *       are the ones of its rows, not the start above;
	 *     - stops: in the order of the visits, the issued ones first.
	 *     A stop:
	 *     - key: the key of its place, null — the stop has no coordinates;
	 *     - from, to: its window, null — open on that side;
	 *     - serviceSeconds: its time at the stop, null — the one of the portal;
	 *     - issued, issuedAt: the stop is issued, and when, in seconds from the midnight of the date: issued the day
	 *       before it is below zero, null — unknown; issuing distinguishes stops being issued by the current command;
	 *     - fixedArrival, fixedDeparture: the times fixed at the issue (PRD Д-11). The issued stops that have them
	 *       keep them while their sheet positions match (Р40), including known times after an untimed stop;
	 *     - untimed: the place is far from a road ({@see StoredMatrix::isFarFromRoad()}) and has no road time, by the
	 *       straight line too (PRD Д-8);
	 *     - bases: the bases of the zones of its point, {@see BaseRules::stopBases()}; null for a zone without one.
	 */
	public function __construct(
		public readonly int $dayFrom,
		public readonly int $dayTo,
		public readonly int $serviceSeconds,
		public readonly ?int $notBefore,
		public readonly TravelTimes $travel,
		public readonly string $source,
		public readonly array $drivers,
	)
	{
	}

	/** @param PlanDriver $driver */
	public function forDriver(array $driver): self
	{
		return new self(
			dayFrom: $driver['dayFrom'] ?? $this->dayFrom,
			dayTo: $driver['dayTo'] ?? $this->dayTo,
			serviceSeconds: $driver['serviceSeconds'] ?? $this->serviceSeconds,
			notBefore: array_key_exists('notBefore', $driver) ? $driver['notBefore'] : $this->notBefore,
			travel: $driver['travel'] ?? $this->travel,
			source: $driver['source'] ?? $this->source,
			drivers: [$driver],
		);
	}
}
