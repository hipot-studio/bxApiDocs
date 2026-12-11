<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Bizproc;

/**
 * Contract of the booking trigger nodes, held once for both sides of it: the parameters of the event
 * the journal dispatcher raises and a node reads back, and the prefix of the codes a node refuses a
 * booking with, which the dispatcher tells apart from a failure of the launch.
 *
 * Parameter values are flat scalars and snapshot arrays only, never entities: they are serialized
 * into the apply rules of a trigger and into the start parameters of a workflow.
 */
final class BookingTriggerEvent
{
	/**
	 * A code is the class of the trigger node without the CBP prefix: the launcher raises an event
	 * under it, the node publishes its trigger row under the same one.
	 */
	public const CODE_CREATED = 'BookingCreatedTrigger';
	public const CODE_UPDATED = 'BookingUpdatedTrigger';
	public const CODE_STATUS_CHANGED = 'BookingStatusChangedTrigger';
	public const CODE_CANCELED = 'BookingCanceledTrigger';

	public const PARAM_BOOKING_ID = 'bookingId';
	public const PARAM_BOOKING = 'booking';
	public const PARAM_PREVIOUS_BOOKING = 'previousBooking';
	public const PARAM_STATUS = 'status';
	public const PARAM_SOURCE = 'source';
	public const PARAM_IS_OVERBOOKING = 'isOverbooking';

	/**
	 * Statuses of {@see \Bitrix\Booking\Internals\Service\Journal\EventProcessor\Booking\BookingStatusEnum}
	 * are used by their own names; the two values below stand outside that enum, which crm mirrors, so
	 * they live here instead of widening a cross-module contract.
	 */
	public const STATUS_UNCONFIRMED = 'unconfirmed';
	public const SOURCE_REMOVED = 'removed';

	public const FILTER_REFUSAL_CODE_PREFIX = 'BOOKING_TRIGGER_';
}
