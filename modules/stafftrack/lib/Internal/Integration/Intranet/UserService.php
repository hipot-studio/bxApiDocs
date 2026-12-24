<?php

namespace Bitrix\StaffTrack\Internal\Integration\Intranet;

use Bitrix\Intranet\Util;
use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\IdNormalizer;

/** On portals without intranet, company membership is assumed unless the caller requires the module. */
class UserService
{
	private const USER_BATCH_SIZE = 500;

	public static function isIntranetUser(int $userId, bool $requireIntranetModule = false): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		return Loader::includeModule('intranet') ? Util::isIntranetUser($userId) : !$requireIntranetModule;
	}

	/**
	 * @param list<int> $userIds
	 * @return list<int>
	 */
	public static function filterIntranetUsers(array $userIds): array
	{
		$userIds = IdNormalizer::normalize($userIds);
		if ($userIds === [] || !Loader::includeModule('intranet'))
		{
			return $userIds;
		}

		return array_values(array_filter($userIds, Util::isIntranetUser(...)));
	}

	/**
	 * @param list<int> $employeeIds
	 * @return list<int>
	 */
	public static function filterActiveRealUsers(array $employeeIds): array
	{
		$employeeIds = IdNormalizer::normalize($employeeIds);
		$activeIds = [];
		foreach (array_chunk($employeeIds, self::USER_BATCH_SIZE) as $batch)
		{
			$rows = UserTable::query()
				->setSelect(['ID'])
				->whereIn('ID', $batch)
				->where('ACTIVE', 'Y')
				->where('IS_REAL_USER', 'Y')
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$activeIds[(int)$row['ID']] = true;
			}
		}

		return array_values(array_filter($employeeIds, static fn (int $id): bool => isset($activeIds[$id])));
	}
}
