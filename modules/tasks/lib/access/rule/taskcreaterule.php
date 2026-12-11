<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage tasks
 * @copyright 2001-2021 Bitrix
 */

namespace Bitrix\Tasks\Access\Rule;

use Bitrix\Main\Access\AccessibleItem;
use Bitrix\Main\Access\Rule\AbstractRule;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Socialnetwork\Internals\Registry\FeaturePermRegistry;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\Model\TaskModel;
use Bitrix\Tasks\Access\Rule\Traits\FlowTrait;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity\CheckList\Type;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListNotFoundException;
use Bitrix\Tasks\V2\Internal\Repository\CheckListEntityRepositoryInterface;

/**
 * @property TaskAccessController $controller
 */
class TaskCreateRule extends AbstractRule
{
	use FlowTrait;

	public function execute(AccessibleItem $task = null, $params = null): bool
	{
		if (!$task)
		{
			$this->controller->addError(static::class, 'Incorrect task');

			return false;
		}

		if ($this->user->isAdmin())
		{
			return true;
		}

		// task from a checklist item
		if ($task instanceof TaskModel && $task->getCheckListItemId() > 0)
		{
			return $this->checkCheckListItemPermission($task);
		}

		$groupId = $task->getGroupId();

		// task in group
		if ($groupId)
		{
			return $this->checkGroupPermission($task);
		}

		return true;
	}

	/**
	 * A task born of a checklist item requires permission to edit that specific item.
	 *
	 * The group is judged by the request alone, as it is for every other task: the pipeline assembles no group
	 * of its own, so there is nothing here to predict. A request that names no group asks for a personal task
	 * and gets one, whatever the project of the source task allows.
	 */
	private function checkCheckListItemPermission(TaskModel $task): bool
	{
		$sourceTaskId = $this->resolveCheckListSourceTaskId($task->getCheckListItemId());
		if ($sourceTaskId <= 0)
		{
			$this->controller->addError(static::class, 'Unable to find the task of the checklist item');

			return false;
		}

		if (!$this->controller->checkByItemId(
			ActionDictionary::ACTION_CHECKLIST_EDIT,
			$sourceTaskId,
			['ID' => $task->getCheckListItemId()],
		))
		{
			$this->controller->addError(static::class, 'Access to the checklist of the source task denied');

			return false;
		}

		if ($task->getGroupId())
		{
			return $this->checkGroupPermission($task);
		}

		return true;
	}

	private function resolveCheckListSourceTaskId(int $itemId): int
	{
		try
		{
			return Container::getInstance()
				->get(CheckListEntityRepositoryInterface::class)
				->getIdByCheckListId($itemId, Type::Task)
			;
		}
		catch (CheckListNotFoundException)
		{
			return 0;
		}
	}

	private function checkGroupPermission(AccessibleItem $task): bool
	{
		/** @var TaskModel $task */
		$group = $task->getGroup();
		if (!$group)
		{
			$this->controller->addError(static::class, 'Unable to load group info');

			return false;
		}

		// tasks disabled for group
		// the group is archived
		if (
			!$group['TASKS_ENABLED']
			|| $group['CLOSED'] === 'Y'
		)
		{
			$this->controller->addUserError(new Error(Loc::getMessage('TASKS_TASK_CREATE_RULE_GROUP_DENIED')));
			$this->controller->addError(static::class, 'Unable to create task bc group is closed or tasks disabled');

			return false;
		}

		// default access for group
		if (!Loader::includeModule('socialnetwork'))
		{
			$this->controller->addError(static::class, 'Unable to load socialnetwork');
			return false;
		}

		if (!FeaturePermRegistry::getInstance()->get(
			$task->getGroupId(),
			'tasks',
			'create_tasks',
			$this->user->getUserId()
		))
		{
			if ($task->getFlowId() > 0)
			{
				if ($this->checkFlowPermissions($task->getFlowId()))
				{
					return true;
				}

				$this->controller->addUserError(new Error(Loc::getMessage('TASKS_TASK_CREATE_RULE_FLOW_DENIED')));
				$this->controller->addError(static::class, 'Access to create task denied by flow permissions');

				return false;
			}

			$this->controller->addUserError(new Error(Loc::getMessage('TASKS_TASK_CREATE_RULE_GROUP_DENIED')));
			$this->controller->addError(static::class, 'Access to create task denied by group permissions');

			return false;
		}

		return true;
	}
}