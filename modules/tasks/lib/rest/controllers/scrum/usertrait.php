<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage tasks
 * @copyright 2001-2021 Bitrix
 */

namespace Bitrix\Tasks\Rest\Controllers\Scrum;

use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\UserTable;
use Bitrix\Socialnetwork\FeatureTable;
use Bitrix\Socialnetwork\UserToGroupTable;
use Bitrix\Socialnetwork\V2\Public\Provider\ProjectAccessProvider;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\Model\TaskModel;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\Integration\SocialNetwork\Group;

trait UserTrait
{
	/**
	 * The right of the project only. It takes no task on purpose: a fallback to the right on the task
	 * here would silently open every action of the family to a stakeholder of a single task.
	 */
	private function checkAccess(int $groupId): bool
	{
		return Group::canReadGroupTasks($this->getUserId(), $groupId);
	}

	private function checkTaskReadAccess(int $taskId): bool
	{
		$userId = $this->getUserId();

		$accessController = TaskAccessController::getInstance($userId);
		$model = TaskModel::createFromId($taskId);

		return $accessController->check(ActionDictionary::ACTION_TASK_READ, $model);
	}

	private function canViewGroup(int $groupId): bool
	{
		if (!Loader::includeModule('socialnetwork'))
		{
			return false;
		}

		return (new ProjectAccessProvider())->canView($groupId, $this->getUserId());
	}

	/**
	 * Projects the user is a member of and may read the tasks of, among the ones $groupIds selects.
	 * A list action puts them into its filter, so the page is counted over readable rows only.
	 *
	 * @param Query $groupIds Query that selects GROUP_ID.
	 * @return int[]
	 */
	private function getReadableGroupIds(Query $groupIds): array
	{
		$userId = $this->getUserId();
		if ($userId <= 0 || !Loader::includeModule('socialnetwork'))
		{
			return [];
		}

		try
		{
			$queryResult = UserToGroupTable::query()
				->setSelect(['GROUP_ID'])
				->where('USER_ID', $userId)
				->whereIn('ROLE', UserToGroupTable::getRolesMember())
				->whereIn('GROUP_ID', $groupIds)
				->exec()
			;
		}
		catch (\Exception)
		{
			$this->errorCollection->add([new Error('Could not load list')]);

			return [];
		}

		$memberGroupIds = [];
		while ($row = $queryResult->fetch())
		{
			$memberGroupIds[] = (int)$row['GROUP_ID'];
		}

		if (empty($memberGroupIds))
		{
			return [];
		}

		$allowedFeatures = \CSocNetAllowed::getAllowedFeatures();
		if (!in_array(SONET_ENTITY_GROUP, $allowedFeatures['tasks']['allowed'] ?? [], true))
		{
			return [];
		}

		// A missing feature row means that tasks use their default active state.
		$inactiveGroupIds = [];
		foreach (array_chunk($memberGroupIds, 300) as $groupIdsChunk)
		{
			$inactiveFeatures = FeatureTable::query()
				->setSelect(['ENTITY_ID'])
				->where('ENTITY_TYPE', SONET_ENTITY_GROUP)
				->whereIn('ENTITY_ID', $groupIdsChunk)
				->where('FEATURE', 'tasks')
				->where('ACTIVE', 'N')
				->exec()
			;
			while ($feature = $inactiveFeatures->fetch())
			{
				$inactiveGroupIds[(int)$feature['ENTITY_ID']] = true;
			}
		}

		$readableGroupIds = [];
		foreach (array_chunk($memberGroupIds, 300) as $groupIdsChunk)
		{
			$activeGroupIds = array_values(array_filter(
				$groupIdsChunk,
				static fn(int $groupId): bool => !isset($inactiveGroupIds[$groupId]),
			));
			if (empty($activeGroupIds))
			{
				continue;
			}

			$canViewAll = \CSocNetFeaturesPerms::CurrentUserCanPerformOperation(
				SONET_ENTITY_GROUP,
				$activeGroupIds,
				'tasks',
				'view_all',
			);
			$canViewAll = is_array($canViewAll) ? $canViewAll : [];
			$needsView = array_values(array_filter(
				$activeGroupIds,
				static fn(int $groupId): bool => !($canViewAll[$groupId] ?? false),
			));
			$canView = empty($needsView) ? [] : \CSocNetFeaturesPerms::CurrentUserCanPerformOperation(
				SONET_ENTITY_GROUP,
				$needsView,
				'tasks',
				'view',
			);
			$canView = is_array($canView) ? $canView : [];

			foreach ($activeGroupIds as $groupId)
			{
				if (($canViewAll[$groupId] ?? false) || ($canView[$groupId] ?? false))
				{
					$readableGroupIds[] = $groupId;
				}
			}
		}

		return $readableGroupIds;
	}

	private function checkEditAccess(int $groupId): bool
	{
		return (bool)Group::can($groupId, Group::ACTION_EDIT_TASKS, $this->getUserId());
	}

	private function checkTaskEditAccess(int $taskId): bool
	{
		$userId = $this->getUserId();

		$accessController = TaskAccessController::getInstance($userId);
		$model = TaskModel::createFromId($taskId);

		return $accessController->check(ActionDictionary::ACTION_TASK_EDIT, $model);
	}

	/**
	 * Project of the task, zero when there is none or the task does not exist.
	 * TaskModel is memoized by task id, so the task read by checkTaskEditAccess() is reused.
	 */
	private function getTaskGroupId(int $taskId): int
	{
		return TaskModel::createFromId($taskId)->getGroupId();
	}

	private function existsUser(int $userId): bool
	{
		$queryObject = UserTable::getList([
			'select' => ['ID'],
			'filter' => ['ID' => $userId]
		]);

		return (bool) $queryObject->fetch();
	}
}
