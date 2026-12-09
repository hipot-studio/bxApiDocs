<?php

namespace Bitrix\Tasks\Access;

class TaskStageAccessService
{
	public function canMove(int $userId, int $taskId, bool $isPersonal = false): bool
	{
		if ($isPersonal)
		{
			return true;
		}

		return TaskAccessController::getInstance($userId)->checkByItemId(
			ActionDictionary::ACTION_TASK_SORT,
			$taskId,
		);
	}
}
