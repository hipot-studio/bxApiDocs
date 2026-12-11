<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Calendar;

use Bitrix\Crm\Activity\CalendarEventEditPermissionChecker;

/**
 * The right of a user on the calendar event bound to an activity, the way the domain entity of a to-do asks it
 * ({@see \Bitrix\Crm\Activity\Entity\BaseActivity::save()}): without it the deadline of the to-do is not moved,
 * since the deadline is the date of the event.
 *
 * Without the calendar module, and for an event that is gone, there is nothing to guard and the answer is yes.
 *
 * Not final: the right on an event is the seam of a test.
 *
 * @internal
 */
class CalendarEventEditAccess
{
	public function canChangeDeadline(int $userId, int $eventId): bool
	{
		if ($eventId <= 0)
		{
			return true;
		}

		return (new CalendarEventEditPermissionChecker())->canChangeDeadline($userId, $eventId);
	}
}
