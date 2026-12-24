<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\Main\UserTable;

class ScheduledTaskOwnerProvider
{
	public function findById(int $userId): ?array
	{
		$user = UserTable::query()
			->setSelect(['ACTIVE'])
			->where('ID', $userId)
			->setLimit(1)
			->fetch()
		;

		return $user === false ? null : $user;
	}
}
