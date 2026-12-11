<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Template\Task\Add;

use Bitrix\Tasks\Access\Model\UserModel;

class TaskCreatorPolicy
{
	public function resolveCreatorId(
		int $userId,
		int $templateCreatorId,
		int $responsibleId,
		bool $hasSeveralResponsibles,
	): int
	{
		if ($templateCreatorId <= 0)
		{
			return $userId;
		}

		$assignsToSelf = $responsibleId === $userId && !$hasSeveralResponsibles;
		if ($templateCreatorId === $userId || $assignsToSelf || $this->isAdmin($userId))
		{
			return $templateCreatorId;
		}

		return $userId;
	}

	protected function isAdmin(int $userId): bool
	{
		return UserModel::createFromId($userId)->isAdmin();
	}
}
