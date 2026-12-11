<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Todo;

use Bitrix\Crm\Integration\Calendar;
use Bitrix\Crm\Integration\DiskManager;
use Bitrix\Crm\Integration\StorageType;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\Activity\Activity;
use Bitrix\Crm\V2\Internal\Entity\Activity\ActivityBinding;
use Bitrix\Crm\V2\Internal\Entity\Activity\ActivityCommunication;
use Bitrix\Crm\V2\Internal\Entity\Activity\ActivityStorageElement;
use Bitrix\Crm\V2\Internal\Entity\Activity\Enum\DescriptionType;
use Bitrix\Crm\V2\Internal\Entity\Activity\ProviderPayload;
use Bitrix\Crm\V2\Internal\Entity\Activity\StorageFieldTransit;
use Bitrix\Crm\V2\Internal\Integration\Calendar\ActivityCalendarSync;
use Bitrix\Crm\V2\Internal\Service\Activity\Provider\Native\ToDoProvider;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Crm\V2\Public\Command\Activity\Todo\TodoActivityData;
use Bitrix\Crm\V2\Public\Command\Activity\Todo\TodoCalendarData;
use Bitrix\Crm\V2\Public\OwnerType;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Uri;

/**
 * Builds the input of the activity pipeline from a write of a to-do: the model with the fields the write names,
 * the settings of the provider, the columns without a field of the model and the inputs of the calendar.
 *
 * The rules are the ones of the blocks of the legacy editor of a to-do (lib/activity/provider/todo/block): a field
 * the write does not name is left alone, an empty value given on purpose clears what was stored.
 *
 * Not final: the right to read a client, the clients closed to the user and the links of the files are seams of
 * tests.
 *
 * @internal
 */
class TodoWriteAssembler
{
	/**
	 * The keys of the calendar input of an operation context. They are the legacy ones, which the pipeline
	 * translates into the inputs of the calendar, see
	 * {@see \Bitrix\Crm\V2\Internal\Service\Activity\Pipeline\Step\Shared\CalendarInputOfTheCaller}.
	 */
	public const CALENDAR_SECTION_ID = 'SECTION_ID';
	public const CALENDAR_ATTENDEES_CODES = 'ATTENDEES_CODES';
	public const CALENDAR_IS_MEETING = 'IS_MEETING';
	public const CALENDAR_BOUND_ENTITY_VALUES = 'UF_CRM_CAL_EVENT';
	public const CALENDAR_ADDITIONAL_DESCRIPTION_DATA = 'CALENDAR_ADDITIONAL_DESCRIPTION_DATA';
	public const CALENDAR_PING_OFFSETS = 'CALENDAR_PING_OFFSETS';

	public const SETTING_COLOR = 'COLOR';
	public const SETTING_CLIENTS = 'CLIENTS';
	public const SETTING_ADDRESS = 'ADDRESS_FORMATTED';
	public const SETTING_LINK = 'LINK';
	public const SETTING_SECTION_ID = 'CALENDAR_SECTION_ID';
	public const SETTING_USERS = 'USERS';
	public const SETTING_LOCATION = 'LOCATION';
	public const SETTING_TAGS = 'TAGS';

	/** The tag of a meeting some attendee of which is busy at its time, as the legacy entity of a to-do sets it. */
	public const TAG_OVERLAP_EVENT = 'OVERLAP_EVENT';

	public const DESCRIPTION_LINK = 'LINK';
	public const DESCRIPTION_FILE = 'FILE';
	public const DESCRIPTION_LOCATION = 'CALENDAR_LOCATION';

	private const COLUMN_LOCATION = 'LOCATION';
	private const COLUMN_STORAGE_TYPE_ID = 'STORAGE_TYPE_ID';

	private const PRELOAD_CHUNK = 500;

	public function __construct(
		private readonly ActivityCalendarSync $calendar = new ActivityCalendarSync(),
	)
	{
	}

	/**
	 * @param int[] $newFileIds the elements of the storage the files uploaded by the write became, see
	 *        {@see \Bitrix\Crm\V2\Internal\Integration\Disk\TodoFileStorage::store()}.
	 * @param int $calendarEventId the calendar event the stored to-do is bound to, zero without one.
	 */
	public function assemble(
		TodoActivityData $data,
		?Activity $current,
		?ProviderPayload $currentPayload,
		int $routeEntityTypeId,
		int $userId,
		array $newFileIds = [],
		int $calendarEventId = 0,
	): TodoWriteInput
	{
		$isAdd = $current === null;
		$activity = new Activity();
		$payload = new ProviderPayload();
		$transit = new StorageFieldTransit();
		$calendarInput = [];
		$descriptionData = [];
		$skipCurrentCalendarEvent = true;

		$storedSettings = $currentPayload?->has(ProviderPayload::settings)
			? $currentPayload->get(ProviderPayload::settings)
			: []
		;
		$settings = is_array($storedSettings) ? $storedSettings : [];
		$settingsTouched = false;
		$setSetting = static function (string $key, mixed $value) use (&$settings, &$settingsTouched): void {
			$settingsTouched = true;
			if ($value === null || $value === '' || $value === [])
			{
				unset($settings[$key]);

				return;
			}

			$settings[$key] = $value;
		};

		if ($isAdd)
		{
			$activity
				->setProviderId(ToDoProvider::ID)
				->setProviderTypeId(ToDoProvider::DEFAULT_TYPE_ID)
				->setDescriptionType(DescriptionType::Bbcode)
				->setSubject(
					$data->has(TodoActivityData::SUBJECT) ? (string)$data->getSubject() : self::defaultSubject(),
				)
				->setResponsibleId((int)($data->getAssignedById() ?? $userId))
			;
		}
		elseif ($data->has(TodoActivityData::SUBJECT))
		{
			$activity->setSubject((string)$data->getSubject());
		}

		if ($data->has(TodoActivityData::DESCRIPTION))
		{
			$activity->setDescription((string)$data->getDescription());
		}

		if (!$isAdd && $data->has(TodoActivityData::ASSIGNED_BY_ID))
		{
			$activity->setResponsibleId((int)$data->getAssignedById());
		}

		if ($data->has(TodoActivityData::IS_IMPORTANT))
		{
			$activity->setImportant((bool)$data->isImportant());
		}

		if ($data->has(TodoActivityData::PING_OFFSETS))
		{
			$pingOffsets = TodoWriteRules::collapsedPingOffsets((array)$data->getPingOffsets());
			$activity->setPingOffsets(...$pingOffsets);
			if (!$isAdd)
			{
				$calendarInput[self::CALENDAR_PING_OFFSETS] = $pingOffsets;
			}
		}
		elseif ($isAdd)
		{
			// The defaults are named here rather than left to the pipeline, so that the new event reminds of them.
			$activity->setPingOffsets(...TodoWriteRules::collapsedPingOffsets(
				$this->defaultPingOffsetsOf($routeEntityTypeId, (int)$data->getOwnerId()),
			));
		}

		$this->applyTime($data, $current, $activity);
		$this->applyBindings($data, $isAdd, $routeEntityTypeId, $activity);

		if ($data->has(TodoActivityData::COLOR_ID))
		{
			$setSetting(self::SETTING_COLOR, (string)$data->getColorId());
		}

		if ($data->has(TodoActivityData::CLIENTS))
		{
			$recordsOfAdd = $this->recordsOfAdd($data, $isAdd, $routeEntityTypeId);
			$closedTypeIds = $this->closedClientTypeIdsOf($userId, $current, $recordsOfAdd);
			$readable = $this->readableClientsOf($userId, (array)$data->getClients());
			$clients = [];
			foreach ((array)$data->getClients() as [$entityTypeId, $entityId])
			{
				if (isset($closedTypeIds[$entityTypeId]) || !isset($readable[$entityTypeId][$entityId]))
				{
					continue;
				}

				$clients[$entityTypeId . '_' . $entityId] = [
					'ENTITY_TYPE_ID' => $entityTypeId,
					'ENTITY_ID' => $entityId,
				];
			}

			// The clients closed to the user were never given to him, so the write cannot have taken them off.
			$storedClients = $storedSettings[self::SETTING_CLIENTS] ?? null;
			foreach (is_array($storedClients) ? $storedClients : [] as $client)
			{
				$entityTypeId = (int)($client['ENTITY_TYPE_ID'] ?? 0);
				$entityId = (int)($client['ENTITY_ID'] ?? 0);
				if ($entityId > 0 && isset($closedTypeIds[$entityTypeId]))
				{
					$clients[$entityTypeId . '_' . $entityId] ??= [
						'ENTITY_TYPE_ID' => $entityTypeId,
						'ENTITY_ID' => $entityId,
					];
				}
			}

			$clients = array_values($clients);
			$boundEntityValues = array_map(
				static fn(array $client): string => \CCrmOwnerTypeAbbr::ResolveByTypeID($client['ENTITY_TYPE_ID'])
					. '_' . $client['ENTITY_ID'],
				$clients,
			);

			$setSetting(self::SETTING_CLIENTS, $clients);
			$calendarInput[self::CALENDAR_BOUND_ENTITY_VALUES] = $boundEntityValues;
			// A client is a communication without a channel, as the client block of the legacy editor writes it.
			$activity->setCommunications(...array_map(
				static fn(array $client): ActivityCommunication => new ActivityCommunication(
					'',
					'',
					OwnerType::fromId($client['ENTITY_TYPE_ID']),
					$client['ENTITY_ID'],
				),
				$clients,
			));
		}

		if ($data->has(TodoActivityData::ADDRESS))
		{
			$setSetting(self::SETTING_ADDRESS, trim((string)$data->getAddress()));
		}

		if ($data->has(TodoActivityData::LINK))
		{
			$link = trim((string)$data->getLink());
			$setSetting(self::SETTING_LINK, $link);
			if ($link !== '')
			{
				$descriptionData[self::DESCRIPTION_LINK] = [
					'TITLE' => self::phraseOf('CRM_ACTIVITY_PROVIDER_TODO_LINK', 'link.php'),
					'ITEMS' => ['[URL=' . $link . ']' . $link . '[/URL]'],
				];
			}
		}

		$calendar = $data->has(TodoActivityData::CALENDAR) ? $data->getCalendar() : null;
		if ($calendar !== null)
		{
			$skipCurrentCalendarEvent = false;

			if ($calendar->has(TodoCalendarData::SECTION_ID))
			{
				$calendarInput[self::CALENDAR_SECTION_ID] = (int)$calendar->getSectionId();
				$setSetting(self::SETTING_SECTION_ID, (int)$calendar->getSectionId());
			}

			if ($calendar->has(TodoCalendarData::ATTENDEES_ID))
			{
				$attendees = array_values(array_unique((array)$calendar->getAttendeesId()));
				$calendarInput[self::CALENDAR_ATTENDEES_CODES] = array_map(
					static fn(int $id): string => 'U' . $id,
					$attendees,
				);
				$calendarInput[self::CALENDAR_IS_MEETING] = $attendees !== [];
				$setSetting(self::SETTING_USERS, $attendees);
			}

			if ($calendar->has(TodoCalendarData::LOCATION_ID))
			{
				$location = trim((string)$calendar->getLocationId());
				$transit->set(self::COLUMN_LOCATION, $location);
				$setSetting(self::SETTING_LOCATION, $location);

				$room = $location === '' ? null : $this->calendar->parsedLocationOf($location);
				if ($room !== null && $room[ActivityCalendarSync::LOCATION_ROOM_ID] > 0)
				{
					$descriptionData[self::DESCRIPTION_LOCATION] = [
						'TITLE' => self::phraseOf('CRM_ACTIVITY_PROVIDER_TODO_CALENDAR_LOCATION', 'calendar.php'),
						'ITEMS' => [$room[ActivityCalendarSync::LOCATION_TEXT]],
					];
				}
			}
		}

		if ($data->has(TodoActivityData::FILES))
		{
			$ids = array_values(array_unique(array_merge(
				(array)$data->getFiles()?->getKeptIds(),
				array_map('intval', $newFileIds),
			)));
			$activity->setFiles(...array_map(static fn(int $id) => new ActivityStorageElement($id), $ids));
			$transit->set(self::COLUMN_STORAGE_TYPE_ID, StorageType::Disk);

			$descriptionData[self::DESCRIPTION_FILE] = [
				'TITLE' => self::phraseOf('CRM_ACTIVITY_PROVIDER_TODO_FILE_CALENDAR_DESCRIPTION_TITLE', 'file.php'),
				'ITEMS' => $this->fileLinksOf($ids, $current?->getId()),
			];
		}

		$this->tagOverlap($data, $isAdd, $current, $activity, $calendarEventId, $settings, $setSetting);

		if ($settingsTouched)
		{
			$payload->set(ProviderPayload::settings, $settings);
		}

		if ($descriptionData !== [])
		{
			$calendarInput[self::CALENDAR_ADDITIONAL_DESCRIPTION_DATA] = $descriptionData;
		}

		return new TodoWriteInput($activity, $payload, $transit, $calendarInput, $skipCurrentCalendarEvent);
	}

	/**
	 * The clients the user may read, asked for all of them at once. A client he may not read is dropped, as the
	 * legacy editor drops it.
	 *
	 * @param array<array{0: int, 1: int}> $clients the type and the id of each client.
	 * @return array<int, array<int, true>> entity type id => entity id => true
	 */
	protected function readableClientsOf(int $userId, array $clients): array
	{
		$idsByType = [];
		foreach ($clients as [$entityTypeId, $entityId])
		{
			$idsByType[(int)$entityTypeId][(int)$entityId] = (int)$entityId;
		}
		if ($idsByType === [])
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
	 * The ping offsets a new to-do of the owner gets when the write names none: the ones of its funnel.
	 *
	 * @return int[]
	 */
	protected function defaultPingOffsetsOf(int $entityTypeId, int $ownerId): array
	{
		$categoryId = $ownerId > 0
			? Container::getInstance()->getFactory($entityTypeId)?->getItemCategoryId($ownerId)
			: null
		;

		return (new ToDoProvider())->getDefaultPingOffsets($entityTypeId, $categoryId);
	}

	/**
	 * The attendees of the meeting busy in the calendar at its time, the event of the to-do aside.
	 *
	 * @param int[] $userIds
	 * @return int[]
	 */
	protected function busyUserIdsOf(array $userIds, int $fromTimestamp, int $toTimestamp, ?int $eventId): array
	{
		return Calendar::getBusyUsersIds($userIds, $fromTimestamp, $toTimestamp, $eventId);
	}

	/**
	 * Tags a meeting some attendee of which is busy at its time, as the legacy entity of a to-do does on a save; the
	 * tag is asked again whenever the write names the time or the attendees, and taken off once nobody is busy.
	 *
	 * @param array<string, mixed> $settings the settings the write leaves.
	 * @param \Closure(string, mixed): void $setSetting
	 */
	private function tagOverlap(
		TodoActivityData $data,
		bool $isAdd,
		?Activity $current,
		Activity $activity,
		int $calendarEventId,
		array $settings,
		\Closure $setSetting,
	): void
	{
		$calendar = $data->has(TodoActivityData::CALENDAR) ? $data->getCalendar() : null;
		$isAsked = $isAdd
			|| $data->has(TodoActivityData::DEADLINE_TIME)
			|| $calendar?->has(TodoCalendarData::ATTENDEES_ID)
			|| $calendar?->has(TodoCalendarData::END_TIME)
		;
		if (!$isAsked)
		{
			return;
		}

		$tags = is_array($settings[self::SETTING_TAGS] ?? null) ? $settings[self::SETTING_TAGS] : [];
		$userIds = array_values(array_filter(
			array_map('intval', (array)($settings[self::SETTING_USERS] ?? [])),
			static fn(int $id): bool => $id > 0,
		));
		$start = $activity->getStartTime() ?? $current?->getStartTime();
		$end = $activity->getEndTime() ?? $current?->getEndTime();

		$isBusy = $userIds !== [] && $start !== null && $end !== null
			&& $this->busyUserIdsOf(
				$userIds,
				$start->getTimestamp(),
				$end->getTimestamp(),
				$calendarEventId > 0 ? $calendarEventId : null,
			) !== []
		;

		if ($isBusy)
		{
			$setSetting(self::SETTING_TAGS, [self::TAG_OVERLAP_EVENT => true] + $tags);
		}
		elseif (isset($tags[self::TAG_OVERLAP_EVENT]))
		{
			unset($tags[self::TAG_OVERLAP_EVENT]);
			$setSetting(self::SETTING_TAGS, $tags);
		}
	}

	/**
	 * The types of the clients (a contact, a company) closed to the user in the records the to-do is bound to, the
	 * way a reading cuts them ({@see FormActivityConcealment::closedClientTypeIdsOfActivities()}): a client of such
	 * a type is neither taken from the write nor taken off by it, as the client block of the legacy editor does.
	 *
	 * @param list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}> $recordsOfAdd the records a new to-do is bound to.
	 * @return array<int, true>
	 */
	protected function closedClientTypeIdsOf(int $userId, ?Activity $current, array $recordsOfAdd): array
	{
		$concealment = FormActivityConcealment::forHitReader($userId);
		$activityId = (int)$current?->getId();
		if ($activityId > 0)
		{
			return $concealment->closedClientTypeIdsOfActivities([$activityId])[$activityId] ?? [];
		}

		if ($recordsOfAdd === [] || !$concealment->mayClose() || !$concealment->isClientClosedSomewhere())
		{
			return [];
		}

		$guard = new LegacyHistoryGuard();
		$closed = [];
		foreach ([\CCrmOwnerType::Contact, \CCrmOwnerType::Company] as $clientTypeId)
		{
			if ($guard->isClientClosedInSomeRecord($recordsOfAdd, $clientTypeId, 0, $userId))
			{
				$closed[$clientTypeId] = true;
			}
		}

		return $closed;
	}

	/**
	 * The links to the files a calendar event describes them with.
	 *
	 * @param int[] $ids the elements of the storage.
	 * @return string[]
	 */
	protected function fileLinksOf(array $ids, ?int $activityId): array
	{
		$options = ['OWNER_TYPE_ID' => \CCrmOwnerType::Activity, 'OWNER_ID' => $activityId];

		$links = [];
		foreach ($ids as $id)
		{
			$info = DiskManager::getFileInfo($id, false, $options);
			if (is_array($info) && !empty($info['VIEW_URL']))
			{
				$links[] = '[URL=' . (new Uri($info['VIEW_URL']))->toAbsolute() . ']' . $info['NAME'] . '[/URL]';
			}
		}

		return $links;
	}

	/**
	 * The start of a to-do is its deadline. The end is the one of the calendar, otherwise the deadline moved by
	 * the length the to-do had.
	 */
	private function applyTime(TodoActivityData $data, ?Activity $current, Activity $activity): void
	{
		$calendar = $data->has(TodoActivityData::CALENDAR) ? $data->getCalendar() : null;
		$calendarEnd = $calendar?->has(TodoCalendarData::END_TIME) ? $calendar->getEndTime() : null;

		if ($data->has(TodoActivityData::DEADLINE_TIME))
		{
			$deadline = $data->getDeadlineTime();
			$activity->setStartTime(clone $deadline);

			if ($calendarEnd !== null)
			{
				$activity->setEndTime(clone $calendarEnd);

				return;
			}

			$end = clone $deadline;
			$length = self::lengthOf($current);
			if ($length > 0)
			{
				$end->add('PT' . $length . 'S');
			}
			$activity->setEndTime($end);

			return;
		}

		if ($calendarEnd !== null)
		{
			$activity->setEndTime(clone $calendarEnd);
		}
	}

	private static function lengthOf(?Activity $current): int
	{
		$start = $current?->getStartTime();
		$end = $current?->getEndTime();
		if ($start === null || $end === null)
		{
			return 0;
		}

		return max(0, $end->getTimestamp() - $start->getTimestamp());
	}

	/**
	 * A new to-do is bound to the owner of the route and to the bindings of the write; an update replaces the
	 * bindings with the ones of the write.
	 */
	private function applyBindings(
		TodoActivityData $data,
		bool $isAdd,
		int $routeEntityTypeId,
		Activity $activity,
	): void
	{
		$pairs = $data->has(TodoActivityData::BINDINGS) ? (array)$data->getBindings() : null;
		if ($isAdd)
		{
			$pairs = array_merge([[$routeEntityTypeId, (int)$data->getOwnerId()]], $pairs ?? []);
		}

		if ($pairs === null)
		{
			return;
		}

		$bindings = [];
		foreach ($pairs as [$entityTypeId, $entityId])
		{
			$bindings[$entityTypeId . '_' . $entityId] = new ActivityBinding(
				OwnerType::fromId($entityTypeId),
				$entityId,
			);
		}

		$activity->setBindings(...array_values($bindings));
	}

	/**
	 * The records a new to-do is bound to: the owner of the route and the bindings of the write.
	 *
	 * @return list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>
	 */
	private function recordsOfAdd(TodoActivityData $data, bool $isAdd, int $routeEntityTypeId): array
	{
		if (!$isAdd)
		{
			return [];
		}

		$pairs = [[$routeEntityTypeId, (int)$data->getOwnerId()]];
		if ($data->has(TodoActivityData::BINDINGS))
		{
			array_push($pairs, ...(array)$data->getBindings());
		}

		$records = [];
		foreach ($pairs as [$entityTypeId, $entityId])
		{
			if ((int)$entityId > 0)
			{
				$records[] = ['ENTITY_TYPE_ID' => (int)$entityTypeId, 'ENTITY_ID' => (int)$entityId];
			}
		}

		return $records;
	}

	private static function defaultSubject(): string
	{
		Loc::loadLanguageFile(dirname(__DIR__, 5) . '/activity/entity/baseactivity.php');

		return (string)Loc::getMessage('CRM_TODO_ENTITY_ACTIVITY_DEFAULT_SUBJECT');
	}

	/**
	 * A phrase of a block of the legacy editor, kept in the file of the block instead of a copy of its own.
	 */
	private static function phraseOf(string $code, string $blockFile): string
	{
		Loc::loadLanguageFile(dirname(__DIR__, 5) . '/activity/provider/todo/block/' . $blockFile);

		return (string)Loc::getMessage($code);
	}
}
