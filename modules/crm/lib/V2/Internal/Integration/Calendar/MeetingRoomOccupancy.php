<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Calendar;

use Bitrix\Calendar\Rooms\AccessibilityManager;
use Bitrix\Calendar\Rooms\Util as RoomUtil;
use Bitrix\Calendar\Util as CalendarUtil;
use Bitrix\Crm\Activity\ToDo\CalendarEventOccupancyFields;
use Bitrix\Crm\Integration\Calendar;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;

/**
 * Whether a meeting room of the calendar is free for the event of an activity, the check the legacy entity of a
 * to-do makes before a save (`checkLocationOccupancy` of {@see \Bitrix\Crm\Activity\Entity\ToDo}).
 *
 * A place that is no room, a portal without the calendar and an event that keeps its room and its time are free:
 * only a new booking or a moved one can overlap another.
 *
 * Not final: a seam of tests.
 *
 * @internal
 */
class MeetingRoomOccupancy
{
	private const MODULE_ID = 'calendar';

	/**
	 * @param string $location the place of the event, `calendar_<room id>` for a meeting room.
	 * @param int $calendarEventId the event the activity is bound to, zero without one: its own booking does not
	 *        count.
	 */
	public function isFree(
		string $location,
		DateTime $start,
		DateTime $end,
		int $responsibleId,
		int $calendarEventId,
	): bool
	{
		if ($location === '' || !Loader::includeModule(self::MODULE_ID))
		{
			return true;
		}

		$occupancy = CalendarEventOccupancyFields::build(
			[
				'LOCATION' => $location,
				// The string of a moment is in the time of the user, the one the legacy fields carry.
				'START_TIME' => $start->toString(),
				'END_TIME' => $end->toString(),
			],
			$responsibleId,
			$calendarEventId > 0 ? $calendarEventId : null,
		);
		if ($occupancy === null)
		{
			return true;
		}

		if ($calendarEventId > 0 && $this->isSameAsStoredBooking($occupancy, $calendarEventId))
		{
			return true;
		}

		return (bool)AccessibilityManager::checkAccessibility(
			$occupancy->getLocation(),
			['fields' => $occupancy->getFields()],
		);
	}

	/**
	 * Whether the event already books the room for the same time. Anything that cannot be compared is not the same.
	 */
	private function isSameAsStoredBooking(CalendarEventOccupancyFields $occupancy, int $calendarEventId): bool
	{
		$storedEvent = Calendar::getEvent($calendarEventId, true);
		if (!is_array($storedEvent))
		{
			return false;
		}

		$requestedRoom = RoomUtil::parseLocation($occupancy->getLocation());
		$storedRoom = RoomUtil::parseLocation((string)($storedEvent['LOCATION'] ?? ''));
		if (
			(int)$requestedRoom['room_id'] !== (int)$storedRoom['room_id']
			|| (int)$requestedRoom['mrid'] !== (int)$storedRoom['mrid']
		)
		{
			return false;
		}

		$requested = $occupancy->getFields();
		$requestedInterval = self::intervalUtcOf(
			$requested['DATE_FROM'] ?? null,
			$requested['DATE_TO'] ?? null,
			$requested['TZ_FROM'] ?? null,
		);
		$storedInterval = self::intervalUtcOf(
			$storedEvent['DATE_FROM'] ?? null,
			$storedEvent['DATE_TO'] ?? null,
			$storedEvent['TZ_FROM'] ?? null,
		);

		return $requestedInterval !== null && $requestedInterval === $storedInterval;
	}

	/**
	 * @return array{0: int, 1: int}|null
	 */
	private static function intervalUtcOf(?string $dateFrom, ?string $dateTo, ?string $timezone): ?array
	{
		if (($dateFrom ?? '') === '' || ($dateTo ?? '') === '' || ($timezone ?? '') === '')
		{
			return null;
		}

		return [
			CalendarUtil::getDateTimestampUtc(new DateTime($dateFrom), $timezone),
			CalendarUtil::getDateTimestampUtc(new DateTime($dateTo), $timezone),
		];
	}
}
