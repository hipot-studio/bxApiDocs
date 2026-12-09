<?php

namespace Bitrix\Tasks\Access;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserAccessTable;
use Bitrix\Main\UserGroupTable;
use Bitrix\Socialnetwork\Internals\Registry\FeaturePermRegistry;
use Bitrix\Socialnetwork\Integration\Extranet\User;
use Bitrix\Socialnetwork\UserToGroupTable;
use Bitrix\Tasks\Access\Model\TaskModel;
use Bitrix\Tasks\Access\Model\UserModel;
use Bitrix\Tasks\Access\Role\RoleDictionary;
use Bitrix\Tasks\Access\Role\TasksRoleRelationTable;
use Bitrix\Tasks\Internals\Registry\TagRegistry;
use Bitrix\Tasks\Internals\Registry\TaskRegistry;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Integration\HumanResources\Facade\UserDepartmentsInMemoryFacade;
use Bitrix\Tasks\V2\Public\Service\Access\MembersDepartmentsPreloaderInterface;

class AccessCacheLoader implements MembersDepartmentsPreloaderInterface
{
	private const MEMBERS_DEPARTMENTS_ROLES = [
		RoleDictionary::ROLE_RESPONSIBLE,
		RoleDictionary::ROLE_DIRECTOR,
		RoleDictionary::ROLE_ACCOMPLICE,
	];
	private const ADMIN_GROUP_ID = 1;

	public function preload(int $userId, array $taskIds): void
	{
		$this->preloadTasks($taskIds);
		$registry = $this->getTaskRegistry();

		if (!Loader::includeModule('socialnetwork'))
		{
			return;
		}

		$groupIds = [];
		foreach ($taskIds as $id)
		{
			$task = $registry->get($id);
			if (
				!$task
				|| !$task['GROUP_ID']
			)
			{
				continue;
			}
			$groupIds[] = (int)$task['GROUP_ID'];
		}

		if (empty($groupIds))
		{
			return;
		}

		$groupIds = array_values(array_unique($groupIds));
		if (User::isCollaber($userId))
		{
			\CSocNetUserToGroup::GetUserRole($userId, $groupIds);
		}

		$sonetRegistry = FeaturePermRegistry::getInstance();
		$sonetRegistry->load($groupIds, 'tasks', 'edit_tasks', $userId);
		$sonetRegistry->load($groupIds, 'tasks', 'create_tasks', $userId);
		$sonetRegistry->load($groupIds, 'tasks', 'delete_tasks', $userId);
		$sonetRegistry->load($groupIds, 'tasks', 'view_all', $userId);
	}

	public function preloadTasks(array $taskIds): void
	{
		$this->getTaskRegistry()->load($taskIds, true);
	}

	public function preloadForUsers(array $userIdsByTaskId): void
	{
		$taskIds = array_values(array_unique(array_filter(
			array_map('intval', array_keys($userIdsByTaskId)),
			static fn (int $taskId): bool => $taskId > 0,
		)));
		if (empty($taskIds))
		{
			return;
		}

		$this->preloadTasks($taskIds);
		$this->preloadDepartments($taskIds, $userIdsByTaskId);
	}

	/**
	 * Warms what the read rule asks about a batch of tasks and the users to check on them, so that
	 * checking every pair afterwards does not cost a query per pair.
	 *
	 * @param array<int, int[]> $userIdsByTaskId
	 */
	public function preloadForUsersReadAccess(array $userIdsByTaskId): void
	{
		$userIdsByTaskId = $this->normalizeUserIdsByTaskId($userIdsByTaskId);
		if (empty($userIdsByTaskId))
		{
			return;
		}

		$taskIds = array_keys($userIdsByTaskId);
		$this->preloadTasks($taskIds);
		$this->preloadDepartments($taskIds, $userIdsByTaskId);

		$registry = $this->getTaskRegistry();
		$tasks = [];
		foreach ($taskIds as $taskId)
		{
			$taskData = $registry->get($taskId);
			if ($taskData)
			{
				$tasks[$taskId] = $this->preloadTaskModel($taskId, $taskData);
			}
		}

		$this->preloadAdmins(array_values(array_unique(array_merge(...array_values($userIdsByTaskId)))));

		// only a user who is neither an administrator nor a member of the task goes past the first checks
		$groupIdsByOutsiderId = [];
		foreach ($userIdsByTaskId as $taskId => $userIds)
		{
			$task = $tasks[$taskId] ?? null;
			if ($task === null || $task->isDeleted())
			{
				continue;
			}

			$groupId = $task->getGroupId();
			foreach ($userIds as $userId)
			{
				if ($task->isMember($userId) || $this->getUserModel($userId)->isAdmin())
				{
					continue;
				}

				$groupIdsByOutsiderId[$userId] ??= [];
				if ($groupId > 0)
				{
					$groupIdsByOutsiderId[$userId][$groupId] = $groupId;
				}
			}
		}

		$this->preloadRoles(array_keys($groupIdsByOutsiderId));
		if (Loader::includeModule('socialnetwork'))
		{
			$this->preloadProjectReadAccess(array_filter($groupIdsByOutsiderId));
		}
	}

	public function preloadForReadAccess(int $userId, array $taskIds): void
	{
		$this->preload($userId, $taskIds);

		if (empty($taskIds))
		{
			return;
		}

		$user = $this->getUserModel($userId);
		if ($user->isAdmin())
		{
			return;
		}

		$registry = $this->getTaskRegistry();
		$userIds = [];
		$subordinateIds = null;
		$isSocialNetworkAvailable = Loader::includeModule('socialnetwork');
		foreach ($taskIds as $taskId)
		{
			$taskId = (int)$taskId;
			$taskData = $registry->get($taskId);
			if (!$taskData)
			{
				continue;
			}

			$task = $this->preloadTaskModel($taskId, $taskData);
			if ($task->isDeleted() || $task->isMember($userId))
			{
				continue;
			}

			$groupId = $task->getGroupId();
			if (
				$groupId > 0
				&& $isSocialNetworkAvailable
				&& FeaturePermRegistry::getInstance()->get($groupId, 'tasks', 'view_all', $userId)
			)
			{
				continue;
			}

			$memberIds = [];
			foreach ($task->getMembers() as $roleMemberIds)
			{
				foreach ($roleMemberIds as $memberId)
				{
					$memberIds[$memberId] = $memberId;
				}
			}

			$subordinateIds ??= array_flip($user->getAllSubordinates());
			if (!empty(array_intersect_key($memberIds, $subordinateIds)))
			{
				continue;
			}

			if ($userId > 0)
			{
				$userIds[$userId] = $userId;
			}
			$userIds += $memberIds;
		}

		if (!empty($userIds))
		{
			$this->getUserDepartmentsInMemoryFacade()->getByUsersIds(array_values($userIds));
		}
	}

	public function preloadMembersDepartments(int $userId, array $taskIds): void
	{
		if (empty($taskIds))
		{
			return;
		}

		$registry = $this->getTaskRegistry();
		$registry->load($taskIds, true);

		if ($this->getUserModel($userId)->isAdmin())
		{
			return;
		}

		$memberIds = [];
		foreach ($taskIds as $taskId)
		{
			$taskData = $registry->get((int) $taskId);
			foreach ($taskData['MEMBER_LIST'] ?? [] as $member)
			{
				$memberId = (int) $member['USER_ID'];
				if (
					$memberId <= 0
					|| !in_array($member['TYPE'], self::MEMBERS_DEPARTMENTS_ROLES, true)
				)
				{
					continue;
				}

				$memberIds[$memberId] = $memberId;
			}
		}

		if (empty($memberIds))
		{
			return;
		}

		$userIds = [];
		if ($userId > 0)
		{
			$userIds[$userId] = $userId;
		}
		$userIds += $memberIds;

		$this->getUserDepartmentsInMemoryFacade()->getByUsersIds(array_values($userIds));
	}

	protected function getTaskRegistry(): TaskRegistry
	{
		return TaskRegistry::getInstance();
	}

	protected function getUserModel(int $userId): UserModel
	{
		return UserModel::createFromId($userId);
	}

	protected function getUserDepartmentsInMemoryFacade(): UserDepartmentsInMemoryFacade
	{
		return Container::getInstance()->getUserDepartmentsInMemoryFacade();
	}

	/**
	 * The same membership CUser::GetUserGroup() counts for the model: the administrators group is
	 * active, and the membership period, when it is set, has begun and has not ended yet.
	 *
	 * @param int[] $userIds
	 * @return int[]
	 */
	protected function getAdminIds(array $userIds): array
	{
		$now = new DateTime();
		$rows = UserGroupTable::query()
			->setSelect(['USER_ID'])
			->where('GROUP_ID', self::ADMIN_GROUP_ID)
			->where('GROUP.ACTIVE', 'Y')
			->whereIn('USER_ID', $userIds)
			->where(
				Query::filter()
					->logic('or')
					->whereNull('DATE_ACTIVE_FROM')
					->where('DATE_ACTIVE_FROM', '<=', $now)
			)
			->where(
				Query::filter()
					->logic('or')
					->whereNull('DATE_ACTIVE_TO')
					->where('DATE_ACTIVE_TO', '>=', $now)
			)
			->fetchAll()
		;

		return array_map(static fn (array $row): int => (int)$row['USER_ID'], $rows);
	}

	/**
	 * The rows of b_user_access that UserModel::buildAccessCodes() reads for one user at a time.
	 *
	 * @param int[] $userIds
	 * @return array<int, string[]>
	 */
	protected function getUserAccessCodes(array $userIds): array
	{
		$rows = UserAccessTable::query()
			->setSelect(['USER_ID', 'ACCESS_CODE'])
			->whereIn('USER_ID', $userIds)
			->whereNot('PROVIDER_ID', 'imchat')
			->fetchAll()
		;

		$accessCodes = [];
		foreach ($rows as $row)
		{
			$accessCodes[(int)$row['USER_ID']][] = (string)$row['ACCESS_CODE'];
		}

		return $accessCodes;
	}

	/**
	 * @param string[] $accessCodes
	 * @return array<string, int[]>
	 */
	protected function getRoleIdsByRelation(array $accessCodes): array
	{
		if (empty($accessCodes))
		{
			return [];
		}

		$rows = TasksRoleRelationTable::query()
			->setSelect(['ROLE_ID', 'RELATION'])
			->whereIn('RELATION', $accessCodes)
			->fetchAll()
		;

		$roleIds = [];
		foreach ($rows as $row)
		{
			$roleIds[(string)$row['RELATION']][] = (int)$row['ROLE_ID'];
		}

		return $roleIds;
	}

	private function preloadTaskModel(int $taskId, array $taskData): TaskModel
	{
		$members = [];
		foreach ($taskData['MEMBER_LIST'] ?? [] as $member)
		{
			$memberId = (int)$member['USER_ID'];
			if ($memberId <= 0)
			{
				continue;
			}

			$members[$member['TYPE']][] = $memberId;
		}

		return TaskModel::createFromId($taskId)->preloadMembers($members);
	}

	/**
	 * @param int[] $userIds
	 */
	private function preloadAdmins(array $userIds): void
	{
		// the model takes the groups of the current user from the session rather than from the database
		$userIds = array_values(array_diff($userIds, [(int)CurrentUser::get()->getId()]));
		if (empty($userIds))
		{
			return;
		}

		$adminIds = array_flip($this->getAdminIds($userIds));
		foreach ($userIds as $userId)
		{
			$this->getUserModel($userId)->preloadAdmin(isset($adminIds[$userId]));
		}
	}

	/**
	 * The department rule reads the access codes of the user and the roles given to them.
	 *
	 * @param int[] $userIds
	 */
	private function preloadRoles(array $userIds): void
	{
		if (empty($userIds))
		{
			return;
		}

		$userAccessCodes = $this->getUserAccessCodes($userIds);
		$accessCodesByUserId = [];
		foreach ($userIds as $userId)
		{
			$accessCodesByUserId[$userId] = $this->getUserModel($userId)
				->preloadUserAccessCodes($userAccessCodes[$userId] ?? [])
				->getAccessCodes()
			;
		}

		$roleIdsByRelation = $this->getRoleIdsByRelation(array_values(array_unique(array_merge(
			...array_values($accessCodesByUserId),
		))));
		foreach ($accessCodesByUserId as $userId => $accessCodes)
		{
			$roleIds = [];
			foreach ($accessCodes as $accessCode)
			{
				foreach ($roleIdsByRelation[$accessCode] ?? [] as $roleId)
				{
					$roleIds[$roleId] = $roleId;
				}
			}

			$this->getUserModel($userId)->preloadRoles(array_values($roleIds));
		}
	}

	/**
	 * For a project task the read rule asks the role of a collaber in the project, then the view_all
	 * permission of the user. Both are loaded once per user for all the projects of the batch.
	 *
	 * @param array<int, int[]> $groupIdsByUserId
	 */
	private function preloadProjectReadAccess(array $groupIdsByUserId): void
	{
		foreach ($groupIdsByUserId as $userId => $groupIds)
		{
			$groupIds = array_values($groupIds);
			if (User::isCollaber($userId))
			{
				$roles = \CSocNetUserToGroup::GetUserRole($userId, $groupIds);
				// the rule refuses a collaber outside the project before it gets to view_all
				$groupIds = array_values(array_filter(
					$groupIds,
					static fn (int $groupId): bool => in_array(
						is_array($roles) ? ($roles[$groupId] ?? false) : false,
						UserToGroupTable::getRolesMember(),
						true,
					),
				));
			}

			if (!empty($groupIds))
			{
				FeaturePermRegistry::getInstance()->load($groupIds, 'tasks', 'view_all', $userId);
			}
		}
	}

	/**
	 * @return array<int, int[]>
	 */
	private function normalizeUserIdsByTaskId(array $userIdsByTaskId): array
	{
		$normalized = [];
		foreach ($userIdsByTaskId as $taskId => $userIds)
		{
			$taskId = (int)$taskId;
			$userIds = array_values(array_unique(array_filter(
				array_map('intval', (array)$userIds),
				static fn (int $userId): bool => $userId > 0,
			)));
			if ($taskId > 0 && !empty($userIds))
			{
				$normalized[$taskId] = $userIds;
			}
		}

		return $normalized;
	}

	private function preloadDepartments(array $taskIds, array $userIdsByTaskId): void
	{
		$registry = $this->getTaskRegistry();
		$userIds = [];
		foreach ($taskIds as $taskId)
		{
			foreach ((array)($userIdsByTaskId[$taskId] ?? []) as $userId)
			{
				$userId = (int)$userId;
				if ($userId > 0)
				{
					$userIds[$userId] = $userId;
				}
			}

			// preloadTasks() already pulled relations for the whole batch; asking again re-queries
			// every task whose relation is empty, because the registry keeps no marker for that
			$task = $registry->get($taskId);
			foreach ((array)($task['MEMBER_LIST'] ?? []) as $member)
			{
				$userId = (int)($member['USER_ID'] ?? 0);
				if ($userId > 0)
				{
					$userIds[$userId] = $userId;
				}
			}
		}
		if (empty($userIds))
		{
			return;
		}

		$this->getUserDepartmentsInMemoryFacade()->getByUsersIds(array_values($userIds));
	}

	public function isLoaded(int $taskId): bool
	{
		return TaskRegistry::getInstance()->isLoaded($taskId);
	}

	public function isLoadedAndExists(int $taskId): bool
	{
		return TaskRegistry::getInstance()->isLoadedAndExists($taskId);
	}

	public function preloadTags(array $tagsIds): void
	{
		$registry = TagRegistry::getInstance();
		$registry->load($tagsIds);
	}
}
