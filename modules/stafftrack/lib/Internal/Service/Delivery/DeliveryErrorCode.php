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
	public const RUN_NOT_FOUND = 'STAFFTRACK_DELIVERY_RUN_NOT_FOUND';
	public const DATE_PAST = 'STAFFTRACK_DELIVERY_DATE_PAST';
	public const STOP_ISSUED = 'STAFFTRACK_DELIVERY_STOP_ISSUED';
	public const CRM_ACCESS_DENIED = 'STAFFTRACK_DELIVERY_CRM_ACCESS_DENIED';
	public const STOPS_WITHOUT_DRIVER = 'STAFFTRACK_DELIVERY_STOPS_WITHOUT_DRIVER';
	/** Another operation holds the runs or the adding of stops longer than the wait allows; nothing is changed. */
	public const BUSY = 'STAFFTRACK_DELIVERY_BUSY';
}
