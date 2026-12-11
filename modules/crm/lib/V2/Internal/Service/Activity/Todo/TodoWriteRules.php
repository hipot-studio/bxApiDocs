<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Todo;

use Bitrix\Crm\Activity\ToDo\ColorSettings\ColorSettingsProvider;
use Bitrix\Crm\Integration\Calendar;
use Bitrix\Crm\V2\Internal\Entity\Activity\Activity;
use Bitrix\Crm\V2\Internal\Integration\Intranet\IntranetUserGateway;
use Bitrix\Crm\V2\Public\Command\Activity\ActivityCommandError;
use Bitrix\Crm\V2\Public\Command\Activity\Todo\TodoActivityData;
use Bitrix\Crm\V2\Public\Command\Activity\Todo\TodoCalendarData;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;

/**
 * The rules a write of a to-do obeys beyond what the pipeline of an activity checks: the rules the editor of a
 * to-do and its domain entity enforce in legacy.
 *
 * Every broken rule is reported, not only the first one, as an error carrying the code
 * {@see ActivityCommandError::INVALID_FIELD} and the REST name of the field under the `field` key of its custom data.
 * A write without a stored activity is an add, with one - an update.
 *
 * Not final: the availability of a module, the sections of the calendar and the kind of a user are seams of tests.
 *
 * @internal
 */
class TodoWriteRules
{
	/** The key of the custom data of an error naming the field it is about. */
	public const ERROR_FIELD = 'field';

	/** The prefix of the phrases of the broken rules; the message of an error reaches the client of REST. */
	public const PHRASE_PREFIX = 'CRM_TODO_WRITE_RULES_ERROR_';

	private const FIELD_CALENDAR_ATTENDEES = 'calendar.attendeesId';
	private const FIELD_CALENDAR_SECTION = 'calendar.sectionId';
	private const FIELD_CALENDAR_START = 'calendar.startTime';
	private const FIELD_CALENDAR_END = 'calendar.endTime';
	private const FIELD_CALENDAR_LOCATION = 'calendar.locationId';

	private const USER_CHUNK = 500;

	/** @var array<int, bool> */
	private array $employees = [];

	public function __construct(
		private readonly IntranetUserGateway $intranetUsers = new IntranetUserGateway(),
	)
	{
	}

	/**
	 * The ping offsets the way a to-do keeps them: each one once, in ascending order.
	 *
	 * @param int[] $offsets
	 * @return int[]
	 */
	public static function collapsedPingOffsets(array $offsets): array
	{
		$offsets = array_values(array_unique(array_map('intval', $offsets)));
		sort($offsets);

		return $offsets;
	}

	/**
	 * @param array<string, mixed> $storedSettings the settings of the provider the stored to-do carries.
	 * @param string $storedLocation the place the stored to-do keeps in its column, a meeting room among others.
	 */
	public function check(
		TodoActivityData $data,
		int $userId,
		?Activity $current,
		array $storedSettings = [],
		string $storedLocation = '',
	): Result
	{
		$result = new Result();
		$isAdd = $current === null;

		if ($isAdd && !$data->has(TodoActivityData::DEADLINE_TIME))
		{
			self::refuse($result, TodoActivityData::DEADLINE_TIME, 'DEADLINE_REQUIRED');
		}

		if (
			$data->has(TodoActivityData::COLOR_ID)
			&& !(new ColorSettingsProvider())->isAvailableColorId((string)$data->getColorId())
		)
		{
			self::refuse($result, TodoActivityData::COLOR_ID, 'COLOR_UNKNOWN');
		}

		$this->checkPingOffsets($data, $result);

		if (
			$data->has(TodoActivityData::ASSIGNED_BY_ID)
			&& !$this->isActiveEmployee((int)$data->getAssignedById())
		)
		{
			self::refuse($result, TodoActivityData::ASSIGNED_BY_ID, 'RESPONSIBLE_NOT_EMPLOYEE');
		}

		$this->checkPlace($data, $storedSettings, $storedLocation, $result);
		$this->checkCalendar($data, $userId, $current, $result);
		$this->checkFiles($data, $current, $result);

		return $result;
	}

	private function checkPingOffsets(TodoActivityData $data, Result $result): void
	{
		if (!$data->has(TodoActivityData::PING_OFFSETS))
		{
			return;
		}

		foreach ((array)$data->getPingOffsets() as $offset)
		{
			if ($offset < 0)
			{
				self::refuse($result, TodoActivityData::PING_OFFSETS, 'PING_OFFSET_NEGATIVE');

				return;
			}
		}
	}

	private function checkCalendar(TodoActivityData $data, int $userId, ?Activity $current, Result $result): void
	{
		$calendar = $data->has(TodoActivityData::CALENDAR) ? $data->getCalendar() : null;
		if ($calendar === null)
		{
			return;
		}

		if (!$this->isModuleAvailable('calendar'))
		{
			self::refuse($result, TodoActivityData::CALENDAR, 'CALENDAR_UNAVAILABLE');

			return;
		}

		$deadline = $data->has(TodoActivityData::DEADLINE_TIME)
			? $data->getDeadlineTime()
			: $current?->getStartTime()
		;

		$start = $deadline;
		if ($calendar->has(TodoCalendarData::START_TIME))
		{
			$start = $calendar->getStartTime();
			if ($deadline === null || !self::isSameMoment($start, $deadline))
			{
				self::refuse($result, self::FIELD_CALENDAR_START, 'CALENDAR_START_NOT_DEADLINE');
			}
		}

		if (
			$calendar->has(TodoCalendarData::END_TIME)
			&& $start !== null
			&& $calendar->getEndTime()->getTimestamp() < $start->getTimestamp()
		)
		{
			self::refuse($result, self::FIELD_CALENDAR_END, 'CALENDAR_END_BEFORE_START');
		}

		if (
			$calendar->has(TodoCalendarData::SECTION_ID)
			&& !in_array((int)$calendar->getSectionId(), $this->availableSectionIds($userId), true)
		)
		{
			self::refuse($result, self::FIELD_CALENDAR_SECTION, 'CALENDAR_SECTION_UNAVAILABLE');
		}

		if ($calendar->has(TodoCalendarData::ATTENDEES_ID))
		{
			$attendeeIds = array_map('intval', (array)$calendar->getAttendeesId());
			$this->preloadEmployees($attendeeIds);
			foreach ($attendeeIds as $attendeeId)
			{
				if (!$this->isActiveEmployee((int)$attendeeId))
				{
					self::refuse($result, self::FIELD_CALENDAR_ATTENDEES, 'ATTENDEE_NOT_EMPLOYEE');

					break;
				}
			}
		}
	}

	/**
	 * A to-do takes place either at an address or in a place of the calendar, a meeting room among others, never at
	 * both: the write may not leave both of them, whether it names them or one of them is stored.
	 *
	 * @param array<string, mixed> $storedSettings
	 */
	private function checkPlace(
		TodoActivityData $data,
		array $storedSettings,
		string $storedLocation,
		Result $result,
	): void
	{
		$calendar = $data->has(TodoActivityData::CALENDAR) ? $data->getCalendar() : null;
		$namesAddress = $data->has(TodoActivityData::ADDRESS);
		$namesLocation = (bool)$calendar?->has(TodoCalendarData::LOCATION_ID);
		if (!$namesAddress && !$namesLocation)
		{
			return;
		}

		$address = $namesAddress
			? trim((string)$data->getAddress())
			: trim((string)($storedSettings[TodoWriteAssembler::SETTING_ADDRESS] ?? ''))
		;
		$location = $namesLocation ? trim((string)$calendar->getLocationId()) : trim($storedLocation);
		if (!$namesLocation && $location === '')
		{
			$location = trim((string)($storedSettings[TodoWriteAssembler::SETTING_LOCATION] ?? ''));
		}

		if ($address !== '' && $location !== '')
		{
			self::refuse(
				$result,
				$namesAddress ? TodoActivityData::ADDRESS : self::FIELD_CALENDAR_LOCATION,
				'ADDRESS_WITH_LOCATION',
			);
		}
	}

	private function checkFiles(TodoActivityData $data, ?Activity $current, Result $result): void
	{
		if (!$data->has(TodoActivityData::FILES))
		{
			return;
		}

		if (!$this->isModuleAvailable('disk'))
		{
			self::refuse($result, TodoActivityData::FILES, 'DISK_UNAVAILABLE');

			return;
		}

		$stored = [];
		foreach ($current?->getFiles() ?? [] as $file)
		{
			$stored[$file->getElementId()] = true;
		}

		foreach ($data->getFiles()?->getKeptIds() ?? [] as $keptId)
		{
			if (!isset($stored[$keptId]))
			{
				self::refuse($result, TodoActivityData::FILES, 'KEPT_FILE_FOREIGN');

				return;
			}
		}
	}

	protected function isModuleAvailable(string $moduleId): bool
	{
		return Loader::includeModule($moduleId);
	}

	/**
	 * The sections of the calendar the user may put an event into.
	 *
	 * @return int[]
	 */
	protected function availableSectionIds(int $userId): array
	{
		return array_values(array_map(
			static fn(array $section): int => (int)($section['ID'] ?? 0),
			Calendar::getSectionListAvailableForUser($userId),
		));
	}

	protected function isActiveEmployee(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if (!isset($this->employees[$userId]))
		{
			$user = UserTable::getRow([
				'select' => ['ID'],
				'filter' => ['=ID' => $userId, '=ACTIVE' => 'Y'],
			]);

			$this->employees[$userId] = $user !== null && $this->intranetUsers->isIntranetUser($userId);
		}

		return $this->employees[$userId];
	}

	/**
	 * Asks whether the users are active for all of them at once; whether an active one is an employee of the
	 * intranet is asked of each.
	 *
	 * @param int[] $userIds
	 */
	private function preloadEmployees(array $userIds): void
	{
		$unknown = [];
		foreach ($userIds as $userId)
		{
			if ($userId > 0 && !isset($this->employees[$userId]))
			{
				$unknown[$userId] = $userId;
			}
		}

		foreach (array_chunk(array_values($unknown), self::USER_CHUNK) as $chunk)
		{
			$active = [];
			$rows = UserTable::getList([
				'select' => ['ID'],
				'filter' => ['@ID' => $chunk, '=ACTIVE' => 'Y'],
			]);
			while ($row = $rows->fetch())
			{
				$active[(int)$row['ID']] = true;
			}

			foreach ($chunk as $userId)
			{
				$this->employees[$userId] = isset($active[$userId]) && $this->intranetUsers->isIntranetUser($userId);
			}
		}
	}

	private static function isSameMoment(DateTime $one, DateTime $other): bool
	{
		return $one->getTimestamp() === $other->getTimestamp();
	}

	/**
	 * @param string $reason the suffix of the phrase telling the user what is wrong with the field.
	 */
	private static function refuse(Result $result, string $field, string $reason): void
	{
		$result->addError(new Error(
			(string)Loc::getMessage(self::PHRASE_PREFIX . $reason),
			ActivityCommandError::INVALID_FIELD,
			[self::ERROR_FIELD => $field],
		));
	}
}
