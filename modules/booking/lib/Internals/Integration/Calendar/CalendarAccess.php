<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Calendar;

use Bitrix\Calendar\Rooms\Manager;
use Bitrix\Intranet\Integration\HumanResources\HrUserService;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Loader;
use Bitrix\Main\UserGroupTable;
use Bitrix\Main\UserTable;
use CExtranet;

class CalendarAccess
{
	private const LOGGER_ID = 'booking.resource.calendar';

	// One calendar never carries that many employees; the calendar cuts its own selections by 500.
	private const MAX_USER_IDS = 500;

	/**
	 * The service holding this one is a ServiceLocator singleton, so the answers live for the hit -
	 * the very span the replaced CCalendarSect::CanDo kept them for.
	 *
	 * @var array<string, bool>
	 */
	private array $roomAccess = [];

	/**
	 * Keyed by the list already normalized and cut, so the same set written differently still hits.
	 *
	 * @var array<string, int[]>
	 */
	private array $employeeSets = [];

	/**
	 * Users whose calendar may be linked: existing, active users outside the extranet, employees of
	 * the portal wherever the portal is able to tell one.
	 *
	 * @param int[] $userIds
	 * @return int[]
	 */
	public function filterEmployees(array $userIds): array
	{
		$userIds = $this->cutToUpperBound($this->normalizeUserIds($userIds));
		if ($userIds === [])
		{
			return [];
		}

		// The order of the key is kept: the answer follows the order of the list it was asked about.
		return $this->employeeSets[implode(',', $userIds)] ??= $this->askPortalAboutEmployees($userIds);
	}

	/**
	 * @param int[] $userIds
	 * @return int[]
	 */
	private function askPortalAboutEmployees(array $userIds): array
	{
		$employeeIds = $this->filterPortalEmployees($userIds);
		$employeeIds = $employeeIds === [] ? [] : $this->filterActive($employeeIds);
		$employeeIds = $employeeIds === [] ? [] : array_diff($employeeIds, $this->getExtranetUserIds($employeeIds));

		return array_values(array_intersect($userIds, $employeeIds));
	}

	/**
	 * The same measure the calendar applies before it reserves a room.
	 */
	public function canBookRoom(int $sectionId, int $userId): bool
	{
		if ($sectionId <= 0 || $userId <= 0 || !Loader::includeModule('calendar'))
		{
			return false;
		}

		if (!$this->hasBookableRoomQuery())
		{
			return true;
		}

		return $this->roomAccess["$userId:$sectionId"] ??= $this->askCalendarAboutRoom($sectionId, $userId);
	}

	private function askCalendarAboutRoom(int $sectionId, int $userId): bool
	{
		$result = Manager::getBookableRoomForUser($userId, $sectionId);

		return $result->isSuccess() && ($result->getData()['room'] ?? null) !== null;
	}

	protected function hasBookableRoomQuery(): bool
	{
		return method_exists(Manager::class, 'getBookableRoomForUser');
	}

	/**
	 * @param int[] $userIds
	 * @return int[]
	 */
	private function normalizeUserIds(array $userIds): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $userIds),
			static fn(int $userId): bool => $userId > 0,
		)));
	}

	/**
	 * @param int[] $userIds
	 * @return int[]
	 */
	private function cutToUpperBound(array $userIds): array
	{
		$droppedCount = count($userIds) - self::MAX_USER_IDS;
		if ($droppedCount <= 0)
		{
			return $userIds;
		}

		(new LoggerFactory())->createById(self::LOGGER_ID, isCheckEnabledFromRegistry: false)?->warning(
			'Booking: the list of users to link a calendar to was cut to the upper bound, {droppedCount} dropped',
			['droppedCount' => $droppedCount],
		);

		return array_slice($userIds, 0, self::MAX_USER_IDS);
	}

	/**
	 * `humanresources` knows an employee; without it the department stands in as the mark, and a
	 * portal without `intranet` carries no such mark at all, so there the list passes untouched.
	 *
	 * @param int[] $userIds
	 * @return int[]
	 */
	private function filterPortalEmployees(array $userIds): array
	{
		if (!Loader::includeModule('intranet'))
		{
			return $userIds;
		}

		if (Loader::includeModule('humanresources'))
		{
			return array_map('intval', (new HrUserService())->filterEmployeesByUserIds($userIds));
		}

		return $this->filterUsersOfADepartment($userIds);
	}

	/**
	 * @param int[] $userIds
	 * @return int[]
	 */
	private function filterUsersOfADepartment(array $userIds): array
	{
		$rows = UserTable::getList([
			'select' => ['ID', 'UF_DEPARTMENT'],
			'filter' => ['@ID' => $userIds],
		])->fetchAll();

		$employeeIds = [];
		foreach ($rows as $row)
		{
			if (array_filter((array)($row['UF_DEPARTMENT'] ?? [])))
			{
				$employeeIds[] = (int)$row['ID'];
			}
		}

		return $employeeIds;
	}

	/**
	 * Stricter than the platform helper, which does not look at activity at all.
	 *
	 * @param int[] $userIds
	 * @return int[]
	 */
	private function filterActive(array $userIds): array
	{
		$rows = UserTable::getList([
			'select' => ['ID'],
			'filter' => [
				'@ID' => $userIds,
				'=ACTIVE' => 'Y',
				'=IS_REAL_USER' => 'Y',
			],
		])->fetchAll();

		return array_map(static fn(array $row): int => (int)$row['ID'], $rows);
	}

	/**
	 * Being external on the portal means membership in the extranet group, the very measure
	 * \Bitrix\Extranet\User::isExtranet() applies, asked here for the whole list at once.
	 *
	 * @param int[] $userIds
	 * @return int[]
	 */
	private function getExtranetUserIds(array $userIds): array
	{
		if (!Loader::includeModule('extranet'))
		{
			return [];
		}

		$extranetGroupId = (int)CExtranet::GetExtranetUserGroupID();
		if ($extranetGroupId <= 0)
		{
			return [];
		}

		$rows = UserGroupTable::getList([
			'select' => ['USER_ID'],
			'filter' => [
				'@USER_ID' => $userIds,
				'=GROUP_ID' => $extranetGroupId,
			],
		])->fetchAll();

		return array_map(static fn(array $row): int => (int)$row['USER_ID'], $rows);
	}
}
