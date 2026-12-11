<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Todo;

use Bitrix\Crm\V2\Internal\Entity\Activity\Activity;
use Bitrix\Crm\V2\Internal\Integration\Bitrix24\CalendarLocationFeature;
use Bitrix\Crm\V2\Internal\Integration\Calendar\MeetingRoomOccupancy;
use Bitrix\Crm\V2\Internal\Service\Activity\ActivityOperationContext;
use Bitrix\Crm\V2\Internal\Service\Activity\Provider\Native\ToDoProvider;
use Bitrix\Crm\V2\Public\Command\Activity\ActivityCommandError;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

/**
 * A write of a to-do may not book a meeting room that is taken at the time of its event, as the legacy entity of a
 * to-do refuses it. Only a write the event of which is saved books the room: without the event nothing is reserved.
 *
 * The room checked is the one the event is to carry. While the feature of the portal keeps the location off the
 * calendar, an add books no room at all and an update keeps the stored one, as the steps of the calendar sync do.
 *
 * A busy room is reported as {@see ActivityCommandError::INVALID_FIELD} of the field `calendar.locationId`.
 *
 * @internal
 */
class TodoMeetingRoomCheck
{
	private const FIELD_CALENDAR_LOCATION = 'calendar.locationId';

	private const COLUMN_LOCATION = 'LOCATION';

	public function __construct(
		private readonly MeetingRoomOccupancy $rooms = new MeetingRoomOccupancy(),
	)
	{
	}

	/**
	 * @param Activity|null $current the stored to-do, null for an add.
	 * @param int $calendarEventId the event the stored to-do is bound to, zero without one.
	 * @param string $storedLocation the location of the stored to-do, empty for an add.
	 */
	public function check(
		TodoWriteInput $input,
		ActivityOperationContext $context,
		?Activity $current,
		int $calendarEventId,
		string $storedLocation,
	): Result
	{
		$result = new Result();

		$location = $this->locationOfTheEvent($input, $current !== null, $storedLocation);
		if ($location === '' || $context->shouldSkipCalendarEvent())
		{
			return $result;
		}

		$start = $input->activity->getStartTime() ?? $current?->getStartTime();
		$end = $input->activity->getEndTime() ?? $current?->getEndTime();
		if ($start === null || $end === null)
		{
			return $result;
		}

		if ((new ToDoProvider())->skipCalendarSync($input->activity, $context))
		{
			return $result;
		}

		$responsibleId = (int)($input->activity->getResponsibleId() ?? $current?->getResponsibleId());
		if ($this->rooms->isFree($location, $start, $end, $responsibleId, $calendarEventId))
		{
			return $result;
		}

		Loc::loadLanguageFile(dirname(__DIR__, 5) . '/activity/entity/todo.php');

		return $result->addError(new Error(
			(string)Loc::getMessage('CRM_TODO_ENTITY_ACTIVITY_LOCATION_BUSY'),
			ActivityCommandError::INVALID_FIELD,
			[TodoWriteRules::ERROR_FIELD => self::FIELD_CALENDAR_LOCATION],
		));
	}

	/**
	 * The location the calendar sync writes into the event: the given one while the feature allows it; otherwise
	 * none on an add and the stored one on an update.
	 */
	private function locationOfTheEvent(TodoWriteInput $input, bool $isUpdate, string $storedLocation): string
	{
		$transit = $input->transit;
		if (!$transit->has(self::COLUMN_LOCATION))
		{
			return '';
		}

		if (CalendarLocationFeature::getInstance()->isEnabled())
		{
			return trim((string)$transit->get(self::COLUMN_LOCATION));
		}

		return $isUpdate ? trim($storedLocation) : '';
	}
}
