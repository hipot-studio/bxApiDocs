<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

/**
 * The codes of the reason a driver is chosen for a stop (REASON_CODE), written by the distribution and the storage of
 * the stops.
 */
class DriverAssigner
{
	public const REASON_ADDRESS_NOT_FOUND = 'address_not_found';
	/** The place has no time of the way by roads: the logist decides on it (PRD Р34). */
	public const REASON_FAR_FROM_ROAD = 'far_from_road';
	public const REASON_OUTSIDE_ZONES = 'outside_zones';
	public const REASON_SINGLE = 'single';
	public const REASON_FEWER_POINTS = 'fewer_points';
	public const REASON_QUEUE = 'queue';
}
