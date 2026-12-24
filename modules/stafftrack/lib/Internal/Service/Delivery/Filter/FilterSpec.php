<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Filter;

use Bitrix\StaffTrack\Internal\Repository\Delivery\DeliveryCounterRepository;

final class FilterSpec
{
	public const FIELD_DRIVER = 'DRIVER';
	public const FIELD_ZONE = 'ZONE';
	public const FIELD_STEP = 'STEP';
	public const FIELD_SLOT = 'SLOT';
	public const FIELD_COMPANY = 'COMPANY';
	public const FIELD_CONTACT = 'CONTACT';
	public const FIELD_DEAL = 'DEAL';
	public const FIELD_RESPONSIBLE = 'RESPONSIBLE';
	public const FIELD_PROBLEM = 'PROBLEM';
	public const FIELD_ASSIGN_METHOD = 'ASSIGN_METHOD';
	public const FIELD_PRODUCT = 'PRODUCT';
	public const FIELD_CHECKIN = 'CHECKIN';
	public const FIELD_UNMARKED = 'UNMARKED';
	public const FIELD_VISIT_DATE = 'VISIT_DATE';

	public const LIST_FIELDS = [
		self::FIELD_DRIVER,
		self::FIELD_ZONE,
		self::FIELD_STEP,
		self::FIELD_SLOT,
		self::FIELD_COMPANY,
		self::FIELD_CONTACT,
		self::FIELD_DEAL,
		self::FIELD_RESPONSIBLE,
		self::FIELD_PROBLEM,
		self::FIELD_ASSIGN_METHOD,
		self::FIELD_CHECKIN,
	];

	public const VALUE_NONE = 'none';
	public const VALUE_OUTSIDE = 'outside';

	public const STEP_UNASSIGNED = DeliveryCounterRepository::STEP_UNASSIGNED;
	public const STEP_AWAITING_ISSUE = DeliveryCounterRepository::STEP_AWAITING_ISSUE;
	public const STEP_AWAITING_MARKS = DeliveryCounterRepository::STEP_AWAITING_MARKS;
	public const STEP_UNISSUED_AFTER_ISSUE = 'unissuedAfterIssue';
	public const STEP_ISSUED = 'issued';
	public const STEP_DELIVERED = 'delivered';
	public const STEP_FAILED = 'failed';
	public const STEP_CANCELLED = 'cancelled';

	public const PROBLEM_ADDRESS_NOT_FOUND = 'address_not_found';
	public const PROBLEM_OUTSIDE_ZONES = 'outside_zones';
	public const PROBLEM_NO_DRIVERS = 'no_drivers';
	public const PROBLEM_ACTIVITY_DELETED = 'activity_deleted';
	public const PROBLEM_ACTIVITY_CLOSED = 'activity_closed';
	public const PROBLEM_ORDER_CHANGED = 'order_changed';
	public const PROBLEM_LATE = 'late';
	public const PROBLEM_AFTER_DAY_END = 'after_day_end';
	public const PROBLEM_FAR_FROM_ROAD = 'far_from_road';
	/** The problems of the routes: they exist only with the routing on. */
	public const ROUTING_PROBLEMS = [
		self::PROBLEM_LATE,
		self::PROBLEM_AFTER_DAY_END,
		self::PROBLEM_FAR_FROM_ROAD,
	];

	public const ASSIGN_MANUAL = 'manual';
	public const ASSIGN_AUTO = 'auto';

	public const CHECKIN_YES = 'yes';
	public const CHECKIN_NO = 'no';
	public const UNMARKED_Y = 'Y';
}
