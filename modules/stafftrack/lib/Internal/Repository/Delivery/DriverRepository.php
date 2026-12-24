<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\StaffTrack\Internal\Model\Delivery\DriverTable;

class DriverRepository
{
	/**
	 * @param list<int> $userIds
	 * @return array<int, string> user id => color, in the order the drivers got their colors
	 */
	public function listColors(array $userIds): array
	{
		$userIds = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
		if ($userIds === [])
		{
			return [];
		}

		$rows = DriverTable::query()
			->setSelect(['USER_ID', 'COLOR'])
			->whereIn('USER_ID', $userIds)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		$colors = [];
		foreach ($rows as $row)
		{
			$colors[(int)$row['USER_ID']] = (string)$row['COLOR'];
		}

		return $colors;
	}

	public function setColor(int $userId, string $color): void
	{
		$this->merge($userId, $color, ['COLOR' => $color]);
	}

	public function addColorIfAbsent(int $userId, string $color): void
	{
		$this->merge($userId, $color, ['USER_ID' => $userId]);
	}

	/**
	 * @param array<string, int|string> $updateFields
	 */
	private function merge(int $userId, string $color, array $updateFields): void
	{
		$connection = $this->connection();
		$queries = $connection->getSqlHelper()->prepareMerge(
			DriverTable::getTableName(),
			['USER_ID'],
			['USER_ID' => $userId, 'COLOR' => $color],
			$updateFields,
		);

		foreach ($queries as $query)
		{
			$connection->queryExecute($query);
		}
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}
}
