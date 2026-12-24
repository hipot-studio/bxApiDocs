<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Repository;

use Bitrix\Main\UserTable;

class UserRepository
{
	public function getUsersByIds(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		$result = UserTable::getList([
			'filter' => ['=ID' => $userIds],
			'select' => ['ID', 'NAME', 'LAST_NAME', 'PERSONAL_PHOTO'],
		]);

		$rows = [];
		while ($row = $result->fetch())
		{
			$rows[] = $row;
		}

		return $rows;
	}
}
