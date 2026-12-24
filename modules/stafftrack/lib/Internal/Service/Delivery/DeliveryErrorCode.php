<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

/**
 * The wire codes of the refusals of the deliveries section. A client tells one refusal from another by the
 * value alone and takes the text for the user from its own phrases.
 */
final class DeliveryErrorCode
{
	public const UNAVAILABLE = 'STAFFTRACK_DELIVERIES_UNAVAILABLE';
	public const ZONE_INVALID = 'STAFFTRACK_DELIVERY_ZONE_INVALID';
	public const ZONE_NOT_FOUND = 'STAFFTRACK_DELIVERY_ZONE_NOT_FOUND';
	public const BASE_INVALID = 'STAFFTRACK_DELIVERY_BASE_INVALID';
	public const BASE_NOT_FOUND = 'STAFFTRACK_DELIVERY_BASE_NOT_FOUND';
	/** An issued route of the base is open: the base is not deleted. The error carries `routes`. */
	public const BASE_IN_ROUTES = 'STAFFTRACK_DELIVERY_BASE_IN_ROUTES';
	/** The nearest road is farther than the limit; the code has no prefix, as the clients know it that way. */
	public const BASE_FAR_FROM_ROAD = 'BASE_FAR_FROM_ROAD';
	/**
	 * The date has no time of the way by roads yet: «Распределить» waits for «Повторить» or goes by the straight line
	 * on the choice of the user (PRD Р27). No prefix, as the clients know it that way.
	 */
	public const ROADS_NOT_READY = 'ROADS_NOT_READY';
	/**
	 * A calculation of the order of a driver is running on the portal: another one waits for it, not longer than
	 * 20 s (PRD Д-17). No prefix, as the clients know it that way.
	 */
	public const OPTIMIZATION_BUSY = 'OPTIMIZATION_BUSY';
	/** The order of a driver is not calculated: the portal has no routing by roads or no VROOM (PRD Д-17, Б8). */
	public const ROUTING_UNAVAILABLE = 'ROUTING_UNAVAILABLE';
	/** There is no such calculation of the order of a driver or it changed nothing. */
	public const OPTIMIZATION_NOT_FOUND = 'OPTIMIZATION_NOT_FOUND';
	/** The route of the driver changed since the order was applied: it is not undone (PRD AC-19). */
	public const OPTIMIZATION_ROUTE_CHANGED = 'OPTIMIZATION_ROUTE_CHANGED';
	public const RUN_NOT_FOUND = 'STAFFTRACK_DELIVERY_RUN_NOT_FOUND';
	public const DATE_PAST = 'STAFFTRACK_DELIVERY_DATE_PAST';
	public const STOP_ISSUED = 'STAFFTRACK_DELIVERY_STOP_ISSUED';
	public const CRM_ACCESS_DENIED = 'STAFFTRACK_DELIVERY_CRM_ACCESS_DENIED';
	/** Another operation holds the runs longer than the wait allows; nothing is changed. */
	public const BUSY = 'STAFFTRACK_DELIVERY_BUSY';
	public const STOP_CHANGED = 'STAFFTRACK_DELIVERY_STOP_CHANGED';
	public const ROUTE_SETTINGS_CHANGED = 'STAFFTRACK_DELIVERY_ROUTE_SETTINGS_CHANGED';
	public const ISSUE_CHANGED = 'STAFFTRACK_DELIVERY_ISSUE_CHANGED';
	public const ACTIVITY_DELETED = 'STAFFTRACK_DELIVERY_ACTIVITY_DELETED';
	public const ACTIVITY_WRITE_FAILED = 'STAFFTRACK_DELIVERY_ACTIVITY_WRITE_FAILED';
	public const DRIVER_INVALID = 'STAFFTRACK_DELIVERY_DRIVER_INVALID';
	public const POSITION_UNAVAILABLE = 'STAFFTRACK_DELIVERY_POSITION_UNAVAILABLE';
	public const FIELD_INVALID = 'STAFFTRACK_DELIVERY_FIELD_INVALID';
	public const STOP_RESTRICTED = 'STAFFTRACK_DELIVERY_STOP_RESTRICTED';
	public const COLOR_INVALID = 'STAFFTRACK_DELIVERY_COLOR_INVALID';
	public const VISIT_NOT_FOUND = 'STAFFTRACK_DELIVERY_VISIT_NOT_FOUND';
	/** CRM refused the activity of a new visit; the draft of the visit is deleted. */
	public const VISIT_ACTIVITY_NOT_CREATED = 'STAFFTRACK_DELIVERY_VISIT_ACTIVITY_NOT_CREATED';
	public const VISIT_ISSUED = 'STAFFTRACK_DELIVERY_VISIT_ISSUED';
	/** The manager cancelled the visit while it stays in its run: its date is not moved. */
	public const VISIT_CANCELLED = 'STAFFTRACK_DELIVERY_VISIT_CANCELLED';
	/** The visit is neither a draft without an activity nor cancelled, so no activity can be tied to it. */
	public const VISIT_NOT_AWAITING_ACTIVITY = 'STAFFTRACK_DELIVERY_VISIT_NOT_AWAITING_ACTIVITY';
	/** The user may not change the deal of the visit in CRM (ERR-006). */
	public const ACCESS_DENIED = 'STAFFTRACK_DELIVERY_ACCESS_DENIED';
	/** The date has more stops than a distribution calculates in the time it is given; nothing is changed. */
	public const TOO_MANY_STOPS = 'STAFFTRACK_DELIVERY_TOO_MANY_STOPS';
	public const CRM_READ_FAILED = 'STAFFTRACK_DELIVERY_CRM_READ_FAILED';
}
