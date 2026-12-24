<?php

namespace Bitrix\StaffTrack\Internal\Integration\Main;

use Bitrix\Main\UserTable;

class ActiveUserFilter
{
	/**
	 * @param int[] $userIds
	 * @return int[]
	 */
	public function filter(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		$rows = UserTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $userIds)
			->where('ACTIVE', 'Y')
			->fetchAll()
		;

		return array_map(static fn (array $row): int => (int)$row['ID'], $rows);
	}
}
