<?php

namespace Bitrix\Tasks\Access\Rule;

use Bitrix\Main\Access\Rule\AbstractRule;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Socialnetwork\Internals\Registry\FeaturePermRegistry;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Main\Access\AccessibleItem;
use Bitrix\Tasks\Access\Model\TaskModel;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Socialnetwork\Integration\Extranet\User;
use Bitrix\Socialnetwork\UserToGroupTable;

/**
 * @property TaskAccessController $controller
 */
class TaskReadRule extends AbstractRule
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

		if ($item->isMember($this->user->getUserId()))
		{
			return true;
		}

		$groupId = $item->getGroupId();
		$userId = $this->user->getUserId();
		if ($groupId && Loader::includeModule('socialnetwork'))
		{
			if (
				User::isCollaber($userId)
				&& !in_array(
					\CSocNetUserToGroup::GetUserRole($userId, $groupId),
					UserToGroupTable::getRolesMember(),
					true,
				)
			)
			{
				$this->controller->addError(static::class, 'Access to read task denied');
				$this->controller->addUserError(new Error(Loc::getMessage('TASKS_TASK_READ_RULE_DENIED')));

				return false;
			}

			if (FeaturePermRegistry::getInstance()->get($groupId, 'tasks', 'view_all', $userId))
			{
				return true;
			}
		}

		if (!$this->controller->check(ActionDictionary::ACTION_TASK_DEPARTMENT, $item, $params))
		{
			$this->controller->addError(static::class, 'Access to read task denied');
			$this->controller->addUserError(new Error(Loc::getMessage('TASKS_TASK_READ_RULE_DENIED')));

			return false;
		}

		return true;
	}
}
