<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Selection;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\Control\Group\StageBoardContext;
use Bitrix\Tasks\Integration\SocialNetwork\Group;
use Bitrix\Tasks\Scrum\Form\EntityForm;
use Bitrix\Tasks\Scrum\Internal\EntityTable;

class TaskSelectionValidator
{
	public const ERROR_INVALID_CONTEXT = 'TASKS_GROUP_ACTION_SELECTION_INVALID_CONTEXT';
	public const ERROR_ACCESS_DENIED = 'TASKS_GROUP_ACTION_SELECTION_ACCESS_DENIED';
	public const ERROR_STAGE_NOT_FOUND = 'TASKS_GROUP_ACTION_SELECTION_STAGE_NOT_FOUND';
	public const ERROR_SPRINT_CLOSED = 'TASKS_GROUP_ACTION_SELECTION_SPRINT_CLOSED';
	public const ERROR_PARENT_NOT_FOUND = 'TASKS_GROUP_ACTION_SELECTION_PARENT_NOT_FOUND';
	public const ERROR_INVALID_PURPOSE = 'TASKS_GROUP_ACTION_SELECTION_INVALID_PURPOSE';

	/**
	 * Validates that the normalized selection belongs to a board available to the acting user.
	 *
	 * @param int $userId
	 * @param TaskSelection $selection
	 * @return Result
	 */
	public function validate(int $userId, TaskSelection $selection): Result
	{
		$result = new Result();
		if ($userId <= 0)
		{
			return $result->addError($this->createError(self::ERROR_ACCESS_DENIED));
		}

		if ($selection->isExplicit())
		{
			$result->setData(['selection' => $selection]);

			return $result;
		}

		$context = $selection->boardContext;
		if (!in_array(
			$selection->purpose,
			[TaskSelection::PURPOSE_GROUP_ACTION, TaskSelection::PURPOSE_DELETE_STAGE],
			true,
		))
		{
			return $result->addError($this->createError(self::ERROR_INVALID_PURPOSE));
		}

		if (
			$context === null
			|| $selection->sourceStageId <= 0
			|| $selection->parentTaskId < 0
			|| !$context->isValidForStageSelection()
		)
		{
			return $result->addError($this->createError(self::ERROR_INVALID_CONTEXT));
		}

		if ($context->isPersonal() && $context->ownerId !== $userId)
		{
			return $result->addError($this->createError(self::ERROR_ACCESS_DENIED));
		}

		if ($context->groupId > 0 && !$this->canReadGroupTasks($userId, $context->groupId))
		{
			return $result->addError($this->createError(self::ERROR_ACCESS_DENIED));
		}

		if (
			$context->groupId > 0
			&& $selection->purpose === TaskSelection::PURPOSE_GROUP_ACTION
			&& !$this->canSortGroupTasks($userId, $context->groupId)
		)
		{
			return $result->addError($this->createError(self::ERROR_ACCESS_DENIED));
		}

		if ($context->isActiveSprint() && !$this->isActiveSprint($context))
		{
			return $result->addError($this->createError(self::ERROR_SPRINT_CLOSED));
		}

		if (!$this->hasStage($context, $selection->sourceStageId))
		{
			return $result->addError($this->createError(self::ERROR_STAGE_NOT_FOUND));
		}

		if (
			$selection->parentTaskId > 0
			&& !$this->canReadParentTask($userId, $selection->parentTaskId)
		)
		{
			return $result->addError($this->createError(self::ERROR_PARENT_NOT_FOUND));
		}

		$result->setData(['selection' => $selection]);

		return $result;
	}

	protected function canReadGroupTasks(int $userId, int $groupId): bool
	{
		return Group::canReadGroupTasks($userId, $groupId);
	}

	protected function canSortGroupTasks(int $userId, int $groupId): bool
	{
		return Group::can($groupId, Group::ACTION_SORT_TASKS, $userId);
	}

	protected function hasStage(StageBoardContext $context, int $stageId): bool
	{
		return isset($context->getStages()[$stageId]);
	}

	protected function isActiveSprint(StageBoardContext $context): bool
	{
		$sprint = EntityTable::getByPrimary($context->sprintId, [
			'select' => ['ID', 'GROUP_ID', 'ENTITY_TYPE', 'STATUS'],
		])->fetch();

		return is_array($sprint)
			&& (int)$sprint['ID'] === $context->sprintId
			&& (int)$sprint['GROUP_ID'] === $context->groupId
			&& $sprint['ENTITY_TYPE'] === EntityForm::SPRINT_TYPE
			&& $sprint['STATUS'] === EntityForm::SPRINT_ACTIVE;
	}

	protected function canReadParentTask(int $userId, int $parentTaskId): bool
	{
		return TaskAccessController::can($userId, ActionDictionary::ACTION_TASK_READ, $parentTaskId);
	}

	private function createError(string $code): Error
	{
		return new Error('Task selection context is invalid.', $code);
	}
}
