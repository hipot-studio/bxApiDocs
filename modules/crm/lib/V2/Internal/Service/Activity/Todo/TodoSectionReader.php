<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Todo;

use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Model\ActivityPingOffsetsTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\Activity\Activity;
use Bitrix\Crm\V2\Internal\Integration\Calendar\ActivityCalendarSync;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use CCrmOwnerType;

/**
 * Reads the section of a to-do ({@see TodoSection}) for a page of activities at once: the settings and the columns
 * of the calendar in one query, the ping offsets the models do not carry in one more, the events of the calendar
 * in one call and the rights to the clients per type of a client. The queries do not grow with the page.
 *
 * The sources are the ones the editor of a to-do writes: the settings (`COLOR`, `CLIENTS`, `ADDRESS_FORMATTED`,
 * `LINK`, `CALENDAR_SECTION_ID`, `USERS`, `TAGS.OVERLAP_EVENT`), the columns `CALENDAR_EVENT_ID` and `LOCATION`,
 * and the host the event names. Only a contact and a company are clients on a read, as in the editor, and only
 * those the reader may read are given; a client of a type closed to the reader in the records the to-do is bound
 * to is not given either ({@see FormActivityConcealment::closedClientTypeIdsOfActivities()}).
 *
 * Whether the reader may read the activities is decided by the caller: nothing here asks it.
 *
 * @internal
 */
final class TodoSectionReader
{
	private const SETTING_COLOR = 'COLOR';
	private const SETTING_CLIENTS = 'CLIENTS';
	private const SETTING_ADDRESS = 'ADDRESS_FORMATTED';
	private const SETTING_LINK = 'LINK';
	private const SETTING_SECTION_ID = 'CALENDAR_SECTION_ID';
	private const SETTING_USERS = 'USERS';
	private const SETTING_TAGS = 'TAGS';
	private const TAG_OVERLAP_EVENT = 'OVERLAP_EVENT';

	private const CLIENT_TYPE_IDS = [CCrmOwnerType::Contact, CCrmOwnerType::Company];

	private const PRELOAD_CHUNK = 500;

	private readonly ActivityCalendarSync $calendar;

	public function __construct(?ActivityCalendarSync $calendar = null)
	{
		$this->calendar = $calendar ?? new ActivityCalendarSync();
	}

	/**
	 * @param Activity ...$activities stored activities: one without an id is passed over, as one whose row is gone.
	 * @return array<int, TodoSection> by the id of the activity
	 */
	public function readMany(int $userId, Activity ...$activities): array
	{
		$byId = [];
		foreach ($activities as $activity)
		{
			$activityId = (int)$activity->getId();
			if ($activityId > 0)
			{
				$byId[$activityId] = $activity;
			}
		}
		if ($byId === [])
		{
			return [];
		}

		$rows = self::readRows(array_keys($byId));
		$pingOffsets = self::readPingOffsets(array_keys(array_filter(
			$byId,
			static fn(Activity $activity): bool => $activity->getPingOffsets() === null,
		)));

		$eventIds = array_filter(array_map(static fn(array $row): int => $row['calendarEventId'] ?? 0, $rows));
		$events = $this->calendar->eventsOf(array_values($eventIds));
		$readableClients = $this->readableClients($userId, $rows);
		$closedClientTypeIds = FormActivityConcealment::forHitReader($userId)
			->closedClientTypeIdsOfActivities(array_keys($rows))
		;

		$sections = [];
		foreach ($byId as $activityId => $activity)
		{
			if (!isset($rows[$activityId]))
			{
				continue;
			}

			$row = $rows[$activityId];
			$settings = $row['settings'];
			$calendarEventId = $row['calendarEventId'];
			$closedTypeIds = $closedClientTypeIds[$activityId] ?? [];

			$sections[$activityId] = new TodoSection(
				colorId: self::stringOrNull($settings[self::SETTING_COLOR] ?? null),
				pingOffsets: $activity->getPingOffsets() ?? ($pingOffsets[$activityId] ?? []),
				clients: array_values(array_filter(
					self::clientsOf($settings),
					static fn(array $client): bool
						=> !isset($closedTypeIds[$client['entityTypeId']])
							&& isset($readableClients[$client['entityTypeId']][$client['entityId']]),
				)),
				address: self::stringOrNull($settings[self::SETTING_ADDRESS] ?? null),
				link: self::stringOrNull($settings[self::SETTING_LINK] ?? null),
				calendarEventId: $calendarEventId,
				isOverlappingEvent: !empty($settings[self::SETTING_TAGS][self::TAG_OVERLAP_EVENT]),
				calendar: $calendarEventId === null
					? null
					: new TodoCalendar(
						sectionId: self::positiveIntOrNull($settings[self::SETTING_SECTION_ID] ?? null),
						startTime: $activity->getStartTime(),
						endTime: $activity->getEndTime(),
						attendeesId: self::idsOf($settings[self::SETTING_USERS] ?? null),
						locationId: $row['location'],
						hostId: self::positiveIntOrNull($events[$calendarEventId]['hostId'] ?? null),
					),
			);
		}

		return $sections;
	}

	/**
	 * @param int[] $activityIds
	 * @return array<int, array{settings: array<string, mixed>, calendarEventId: int|null, location: string|null}>
	 */
	private static function readRows(array $activityIds): array
	{
		$rows = [];
		$query = ActivityTable::query()
			->setSelect(['ID', 'SETTINGS', 'CALENDAR_EVENT_ID', 'LOCATION'])
			->whereIn('ID', $activityIds)
			->exec()
		;
		while ($row = $query->fetch())
		{
			$rows[(int)$row['ID']] = [
				'settings' => is_array($row['SETTINGS'] ?? null) ? $row['SETTINGS'] : [],
				'calendarEventId' => self::positiveIntOrNull($row['CALENDAR_EVENT_ID'] ?? null),
				'location' => self::stringOrNull($row['LOCATION'] ?? null),
			];
		}

		return $rows;
	}

	/**
	 * @param int[] $activityIds
	 * @return array<int, int[]> by the id of the activity, in the order the offsets were stored
	 */
	private static function readPingOffsets(array $activityIds): array
	{
		if ($activityIds === [])
		{
			return [];
		}

		$offsets = [];
		$query = ActivityPingOffsetsTable::query()
			->setSelect(['ACTIVITY_ID', 'OFFSET'])
			->whereIn('ACTIVITY_ID', $activityIds)
			->setOrder(['ID' => 'ASC'])
			->exec()
		;
		while ($row = $query->fetch())
		{
			$offsets[(int)$row['ACTIVITY_ID']][] = (int)$row['OFFSET'];
		}

		return $offsets;
	}

	/**
	 * The clients of the page the user may read, asked per type of a client rather than per client.
	 *
	 * @param array<int, array{settings: array<string, mixed>}> $rows
	 * @return array<int, array<int, true>> entity type id => entity id => true
	 */
	private function readableClients(int $userId, array $rows): array
	{
		$idsByType = [];
		foreach ($rows as $row)
		{
			foreach (self::clientsOf($row['settings']) as $client)
			{
				$idsByType[$client['entityTypeId']][$client['entityId']] = $client['entityId'];
			}
		}
		if ($idsByType === [] || $userId <= 0)
		{
			return [];
		}

		$permissions = Container::getInstance()->getUserPermissions($userId)->item();
		$permissions->startPermissionAttributesBatch();
		try
		{
			$readable = [];
			foreach ($idsByType as $entityTypeId => $ids)
			{
				foreach (array_chunk(array_values($ids), self::PRELOAD_CHUNK) as $chunk)
				{
					$permissions->preloadPermissionAttributes($entityTypeId, $chunk);
				}
				foreach ($ids as $entityId)
				{
					if ($permissions->canRead($entityTypeId, $entityId))
					{
						$readable[$entityTypeId][$entityId] = true;
					}
				}
			}

			return $readable;
		}
		finally
		{
			$permissions->stopPermissionAttributesBatch();
		}
	}

	/**
	 * The stored clients that are clients on a read: a contact or a company, named by positive ids, each once.
	 *
	 * @param array<string, mixed> $settings
	 * @return array{entityTypeId: int, entityId: int}[]
	 */
	private static function clientsOf(array $settings): array
	{
		$stored = $settings[self::SETTING_CLIENTS] ?? null;
		if (!is_array($stored))
		{
			return [];
		}

		$clients = [];
		foreach ($stored as $client)
		{
			$entityTypeId = (int)($client['ENTITY_TYPE_ID'] ?? 0);
			$entityId = (int)($client['ENTITY_ID'] ?? 0);
			if ($entityId > 0 && in_array($entityTypeId, self::CLIENT_TYPE_IDS, true))
			{
				$clients[$entityTypeId . '|' . $entityId] = ['entityTypeId' => $entityTypeId, 'entityId' => $entityId];
			}
		}

		return array_values($clients);
	}

	/**
	 * @return int[]
	 */
	private static function idsOf(mixed $value): array
	{
		if (!is_array($value))
		{
			return [];
		}

		$ids = [];
		foreach ($value as $id)
		{
			$id = (int)$id;
			if ($id > 0)
			{
				$ids[$id] = $id;
			}
		}

		return array_values($ids);
	}

	private static function stringOrNull(mixed $value): ?string
	{
		if (!is_scalar($value))
		{
			return null;
		}

		$value = (string)$value;

		return $value === '' ? null : $value;
	}

	private static function positiveIntOrNull(mixed $value): ?int
	{
		$value = is_numeric($value) ? (int)$value : 0;

		return $value > 0 ? $value : null;
	}
}
