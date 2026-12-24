<?php

declare(strict_types=1);

namespace Bitrix\HumanResources\Public\Service;

use Bitrix\HumanResources\Access\Permission\PermissionDictionary;
use Bitrix\HumanResources\Internals\Service\Container as InternalContainer;
use Bitrix\HumanResources\Type\StructureAction;
use Bitrix\Main\ArgumentException;

/**
 * Public access-related API for external modules.
 */
class AccessService
{
	private const ALL_DEPARTMENTS_ACTIONS = [
		StructureAction::ViewAction,
		StructureAction::UpdateAction,
	];

	/**
	 * Checks whether the user may view (ViewAction) or edit (UpdateAction) every department of the structure.
	 *
	 * Portal admins get true. Other users need the "all" level of the action through their roles; the edit level
	 * is limited by the view level. Access to separate departments or to the structure itself does not count.
	 * A non-positive or nonexistent user ID gets false: the current user is not substituted. Whether the caller
	 * may learn the rights of the given user is not checked.
	 *
	 * Every call reads the current rights: there is no per-process static cache, so revoked groups and roles
	 * count at once, at the price of up to four queries per call with the warm cache of the roles. The answer
	 * equals StructureAccessService::getPermissionValue() === VARIABLE_ALL for the current state of the rights.
	 * To check many users, use filterUserIdsCanDoActionOnAllDepartments().
	 *
	 * @param int $userId
	 * @param StructureAction $action ViewAction or UpdateAction
	 * @return bool
	 * @throws ArgumentException for any other action
	 */
	public function canDoActionOnAllDepartments(int $userId, StructureAction $action): bool
	{
		$this->assertSupportedAction($action);

		if ($userId <= 0)
		{
			return false;
		}

		return InternalContainer::getAccessService()->hasAllDepartmentsAccess($userId, $action);
	}

	/**
	 * Batch form of canDoActionOnAllDepartments(): returns the given users who may view (ViewAction)
	 * or edit (UpdateAction) every department, with the same answer for every user.
	 *
	 * The IDs are cast to int; non-positive IDs and duplicates are dropped. The result keeps the order
	 * of the first occurrence. An empty list gives an empty list without database queries.
	 * The number of queries does not grow with the number of IDs, except for the users whose access
	 * codes are marked for recalculation: their codes are recalculated as for a single check. While another
	 * process recalculates the codes of a user, the call waits for it and recalculates the codes again for
	 * the moment after the wait; a user whose recalculation is still not committed does not pass by roles.
	 *
	 * @param int[] $userIds
	 * @param StructureAction $action ViewAction or UpdateAction
	 * @return list<int>
	 * @throws ArgumentException for any other action
	 */
	public function filterUserIdsCanDoActionOnAllDepartments(array $userIds, StructureAction $action): array
	{
		$this->assertSupportedAction($action);

		$normalizedUserIds = $this->normalizeUserIds($userIds);
		if (empty($normalizedUserIds))
		{
			return [];
		}

		$passedUserIds = array_flip(
			InternalContainer::getAccessService()->filterUserIdsWithAllDepartmentsAccess($normalizedUserIds, $action)
		);

		return array_values(array_filter(
			$normalizedUserIds,
			static fn(int $userId): bool => isset($passedUserIds[$userId]),
		));
	}

	/**
	 * Returns IDs of active users who have the "fire employee" permission
	 * (HUMAN_RESOURCES_FIRE_EMPLOYEE) granted through a role.
	 *
	 * Portal admins are NOT included: their fire access is granted by the
	 * isAdmin() flag (see FireEmployeeRule), not by a role. Use FireEmployeeRule
	 * to check whether a specific user can fire.
	 *
	 * @return int[]
	 */
	public function getUserIdsWithFirePermission(): array
	{
		return InternalContainer::getAccessService()
			->getUserIdsByPermission(
				PermissionDictionary::HUMAN_RESOURCES_FIRE_EMPLOYEE,
				[PermissionDictionary::VALUE_YES],
			)
		;
	}

	/**
	 * @throws ArgumentException
	 */
	private function assertSupportedAction(StructureAction $action): void
	{
		if (!in_array($action, self::ALL_DEPARTMENTS_ACTIONS, true))
		{
			throw new ArgumentException('Unsupported structure action: ' . $action->value, 'action');
		}
	}

	/**
	 * @param array $userIds
	 * @return list<int> positive unique IDs in the order of the first occurrence
	 */
	private function normalizeUserIds(array $userIds): array
	{
		$normalizedUserIds = [];
		foreach ($userIds as $userId)
		{
			$userId = (int)$userId;
			if ($userId > 0)
			{
				$normalizedUserIds[$userId] = $userId;
			}
		}

		return array_values($normalizedUserIds);
	}
}
