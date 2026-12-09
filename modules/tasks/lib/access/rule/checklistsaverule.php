<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage tasks
 * @copyright 2001-2021 Bitrix
 */

namespace Bitrix\Tasks\Access\Rule;

use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\ChecklistMutationAccessChecker;
use Bitrix\Tasks\Access\Model\TemplateModel;
use Bitrix\Main\Access\AccessibleItem;
use Bitrix\Tasks\Access\Rule\Traits\ChecklistTrait;

class ChecklistSaveRule extends \Bitrix\Main\Access\Rule\AbstractRule
{
	use ChecklistTrait;

	/**
	 * @param AccessibleItem|null $task
	 * @param null $params
	 * @return bool
	 */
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

		if (!$this->controller->check(ActionDictionary::ACTION_TASK_READ, $task, $params))
		{
			return false;
		}

		if ($task instanceof TemplateModel)
		{
			if ($this->controller->check(ActionDictionary::ACTION_CHECKLIST_EDIT, $task, $params))
			{
				return true;
			}

			$this->controller->addError(static::class, 'Unable to works with template');

			return false;
		}

		if (!is_array($params))
		{
			return $this->checkSingleItem($params, $task);
		}

		$checker = new ChecklistMutationAccessChecker($this->controller, $task);
		$isAllowed = $checker->check(
			$task->getChecklist(),
			$this->prepareParams($params),
			$task->getId(),
			$this->user->getUserId(),
		);

		if (!$isAllowed)
		{
			$this->controller->addError(static::class, 'Access to checklist save denied');
		}

		return $isAllowed;
	}

	/**
	 * @param $params
	 * @param AccessibleItem $task
	 * @return bool
	 */
	private function checkSingleItem($params, AccessibleItem $task): bool
	{
		$checklist = $this->getModelFromParams($params, $task);

		$action = $checklist->getId()
			? ActionDictionary::ACTION_CHECKLIST_EDIT
			: ActionDictionary::ACTION_CHECKLIST_ADD;

		return $this->controller->check($action, $task, $checklist);
	}
}
