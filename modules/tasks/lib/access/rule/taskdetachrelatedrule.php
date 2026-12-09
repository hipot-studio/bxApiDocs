<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Access\Rule;

use Bitrix\Main\Access\AccessibleItem;
use Bitrix\Main\Access\Rule\AbstractRule;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\Model\TaskModel;
use Bitrix\Tasks\Access\TaskAccessController;

/**
 * @property TaskAccessController $controller
 */
class TaskDetachRelatedRule extends AbstractRule
{
	public function execute(AccessibleItem $item = null, $params = null): bool
	{
		if (!$item instanceof TaskModel)
		{
			$this->controller->addError(static::class, 'Incorrect task');

			return false;
		}

		if ($this->user->isAdmin())
		{
			return true;
		}

		// The link is undirected, so the sides are told apart by the card, not by the stored row:
		// $item is the task of the list row, params['relatedId'] is the task whose card is open.
		// Detaching changes the open task and only reads the other one.
		$currentTaskId = (int)($params['relatedId'] ?? 0);
		if ($currentTaskId <= 0)
		{
			return true;
		}

		if (!$this->controller->checkByItemId(ActionDictionary::ACTION_TASK_READ, $item->getId()))
		{
			$this->controller->addError(static::class, 'Access to related task denied');

			return false;
		}

		if (!$this->controller->checkByItemId(ActionDictionary::ACTION_TASK_EDIT, $currentTaskId))
		{
			$this->controller->addError(static::class, 'Access to edit current task denied');

			return false;
		}

		return true;
	}
}
