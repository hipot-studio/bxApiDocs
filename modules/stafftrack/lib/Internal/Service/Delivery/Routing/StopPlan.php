<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/**
 * The plan of a stop. Times are seconds from midnight, the page rounds them (PRD Д-13).
 */
final class StopPlan
{
	public const STATE_OK = 'ok';
	public const STATE_NO_COORDS = 'no_coords';
	public const STATE_FAR = 'far';
	public const STATE_PENDING = 'pending';

	/**
	 * @param int|null $arrival null for a stop without road time
	 * @param int $waitSeconds from the arrival to the start of the window
	 * @param int|null $departure the end of the work at the stop; without road time it counts the time at the stop
	 *     but not the way to it
	 * @param int $lateMinutes the arrival after the end of the window, rounded up to five minutes (PRD Д-6)
	 * @param bool $afterDayEnd the work at the stop ends after the end of the working day (PRD Д-2)
	 * @param string $state the road time of the stop (PRD Д-8): {@see self::STATE_OK}; without coordinates
	 *     {@see self::STATE_NO_COORDS}; far from a road or no way to it from the place before
	 *     {@see self::STATE_FAR}; the matrix has no row of the place yet {@see self::STATE_PENDING}
	 * @param int $lateSeconds the arrival after the end of the window, as it is
	 * @param int|null $baseId the base the goods of the stop are taken from: the gate of its zone; null on a route
	 *     without a base or for a stop outside the zones with a base
	 * @param bool $fixed the stop keeps the times its issue fixed (PRD Д-11, Р40): it is one of the issued stops of a
	 *     fixed route before the first change of sheet position
	 * @param array{key: ?string, time: int}|null $resumeAfter internal anchor after service at an untimed issued stop
	 */
	public function __construct(
		public readonly int $id,
		public readonly ?int $arrival,
		public readonly int $waitSeconds,
		public readonly ?int $departure,
		public readonly int $lateMinutes,
		public readonly bool $afterDayEnd,
		public readonly string $state,
		public readonly int $lateSeconds,
		public readonly ?int $baseId,
		public readonly bool $fixed,
		public readonly ?array $resumeAfter = null,
	)
	{
	}
}
