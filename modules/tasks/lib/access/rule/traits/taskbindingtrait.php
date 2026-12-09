<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Access\Rule\Traits;

use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\Model\TemplateModel;
use Bitrix\Tasks\Access\TaskAccessController;

trait TaskBindingTrait
{
	protected function checkTaskBinding(TemplateModel $oldTemplate, TemplateModel $newTemplate): bool
	{
		$newTaskId = (int)$newTemplate->getTaskId();

		if ($newTaskId <= 0)
		{
			return true;
		}

		$oldTaskId = (int)$oldTemplate->getTaskId();

		if ($newTaskId === $oldTaskId)
		{
			return true;
		}

		if (!$this->canEditTask($newTaskId))
		{
			return false;
		}

		if ($oldTaskId > 0 && !$this->canEditTask($oldTaskId))
		{
			return false;
		}

		return true;
	}

	protected function canEditTask(int $taskId): bool
	{
		return TaskAccessController::can($this->user->getUserId(), ActionDictionary::ACTION_TASK_EDIT, $taskId);
	}
}
