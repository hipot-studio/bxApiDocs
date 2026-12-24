<?php

declare(strict_types=1);

namespace Bitrix\HumanResources\Internals\Service\Structure;

use Bitrix\HumanResources\Access\Permission\PermissionDictionary;
use Bitrix\HumanResources\Access\Permission\PermissionVariablesDictionary;
use Bitrix\HumanResources\Access\StructureAccessController;
use Bitrix\HumanResources\Access\StructureActionDictionary;
use Bitrix\HumanResources\Config\Storage;
use Bitrix\HumanResources\Enum\Access\RoleCategory;
use Bitrix\HumanResources\Service\Container;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\HumanResources\Type\StructureAction;
use Bitrix\Main\Access\AccessCode;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserAccessTable;
use Bitrix\Main\UserGroupTable;
use Bitrix\Main\UserTable;

final class AccessService
{
	private const USER_ID_CHUNK_SIZE = 1000;
	private const ADMIN_GROUP_ID = 1;
	private const CHAT_ACCESS_CODE_PROVIDER_ID = 'imchat';
	private const ALL_EMPLOYEES_ACCESS_CODE = AccessCode::ACCESS_EMPLOYEE . '0';
	// seconds; another process recalculates the codes of one user in milliseconds
	private const ACCESS_CODES_UPDATE_LOCK_TIMEOUT = 2;

	public function checkAccessToEditPermissions(
		RoleCategory $category,
		?int $userId = null,
		bool $checkTariffRestriction = true,
	): bool
	{
		if ($checkTariffRestriction && !Storage::canUsePermissionConfig())
		{
			return false;
		}

		return
			$this->isSupportedRoleCategory($category)
			&& $this->checkAccessToEditRoleCategory($category, $userId)
		;
	}

	/**
	 * Returns IDs of active users who, through a role, have the given permission set to
	 * any of the given values. Admins are NOT included (their access comes from the
	 * isAdmin() flag, not a role).
	 *
	 * The caller must pass the set of values that count as "granted":
	 * - toggler permissions (e.g. FIRE_EMPLOYEE): [PermissionDictionary::VALUE_YES];
	 * - variables permissions: the full set of non-NONE values.
	 *
	 * Note: for variables permissions this answers "has the permission at capability
	 * level" (the role grants it), NOT "may act on a specific target user" — scope and
	 * subtree are not evaluated here.
	 *
	 * @param string $permissionId
	 * @param int[] $values values that count as "permission granted"
	 * @return int[]
	 */
	public function getUserIdsByPermission(string $permissionId, array $values): array
	{
		$roleIds = Container::getAccessPermissionRepository()->getRoleIdsByPermissionValues($permissionId, $values);
		if (empty($roleIds))
		{
			return [];
		}

		$relationCodes = Container::getAccessRoleRelationRepository()->getRelationCodesByRoleIds($roleIds);
		if (empty($relationCodes))
		{
			return [];
		}

		$userIds = [];
		foreach (
			UserAccessTable::query()
				->addSelect('USER_ID')
				->whereIn('ACCESS_CODE', $relationCodes)
				->fetchAll() as $row
		)
		{
			$userIds[(int)$row['USER_ID']] = (int)$row['USER_ID'];
		}

		if (empty($userIds))
		{
			return [];
		}

		$activeUserIds = [];
		foreach (
			UserTable::query()
				->addSelect('ID')
				->whereIn('ID', array_values($userIds))
				->where('ACTIVE', 'Y')
				->fetchAll() as $row
		)
		{
			$activeUserIds[] = (int)$row['ID'];
		}

		return $activeUserIds;
	}

	/**
	 * Checks whether the user has the "all" level of the action on departments: the batch calculation
	 * for one user. Every call reads the current rights, without per-process static caches, and gives
	 * StructureAccessService::getPermissionValue() === VARIABLE_ALL for the current state of the rights.
	 *
	 * @param int $userId the checked user; the current user is never substituted for a non-positive ID
	 * @param StructureAction $action
	 * @return bool
	 */
	public function hasAllDepartmentsAccess(int $userId, StructureAction $action): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		return $this->filterUserIdsWithAllDepartmentsAccess([$userId], $action) !== [];
	}

	/**
	 * Returns the users who have the "all" level of the action on departments, as
	 * StructureAccessService::getPermissionValue() gives it, calculated by sets from the current rights.
	 * Admins pass without roles; the other users need a role with the "all" level of every required
	 * permission (the action and, for actions other than view, the view). Outdated access codes of the
	 * users are recalculated first, as CAccess::GetUserCodesArray() does for a single user; a user whose
	 * recalculation is not committed even after the wait does not pass by roles. While the structure is not
	 * converted, the employees also have the code of all employees, as in UserModel::getAccessCodes().
	 *
	 * @param list<int> $userIds positive unique user IDs
	 * @param StructureAction $action
	 * @return list<int> the passed users, in any order
	 */
	public function filterUserIdsWithAllDepartmentsAccess(array $userIds, StructureAction $action): array
	{
		$roleCodesByPermission = $this->getAllLevelRoleCodesByPermission($action);
		$isEmployeeCodeAddedInMemory = $this->isEmployeeCodeAddedInMemory($roleCodesByPermission);

		$passedUserIds = [];
		foreach (array_chunk($userIds, self::USER_ID_CHUNK_SIZE) as $chunkUserIds)
		{
			$adminIds = $this->filterAdminUserIds($chunkUserIds);
			array_push($passedUserIds, ...$adminIds);

			$restUserIds = array_values(array_diff($chunkUserIds, $adminIds));
			if (empty($roleCodesByPermission) || empty($restUserIds))
			{
				continue;
			}

			$unconfirmedUserIds = $this->refreshOutdatedAccessCodes($restUserIds);
			$restUserIds = array_values(array_diff($restUserIds, $unconfirmedUserIds));
			if (empty($restUserIds))
			{
				continue;
			}

			$employeeUserIds = $isEmployeeCodeAddedInMemory ? $this->filterEmployeeUserIds($restUserIds) : [];
			array_push(
				$passedUserIds,
				...$this->filterUserIdsByAccessCodes($restUserIds, $roleCodesByPermission, $employeeUserIds),
			);
		}

		return $passedUserIds;
	}

	/**
	 * Returns the access codes of the roles with the "all" level, one list per required permission,
	 * or an empty array when some required permission is not granted at this level by any role.
	 *
	 * @return list<list<string>>
	 */
	private function getAllLevelRoleCodesByPermission(StructureAction $action): array
	{
		$permissionIds = array_unique([
			$action->getAccessInfoByEntityType(NodeEntityType::DEPARTMENT)->permissionId,
			PermissionDictionary::HUMAN_RESOURCES_STRUCTURE_VIEW,
		]);

		$codesByPermission = [];
		foreach ($permissionIds as $permissionId)
		{
			$roleIds = Container::getAccessPermissionRepository()->getRoleIdsByPermissionValues(
				$permissionId,
				[PermissionVariablesDictionary::VARIABLE_ALL],
			);
			$codes = Container::getAccessRoleRelationRepository()->getRelationCodesByRoleIds($roleIds);
			if (empty($codes))
			{
				return [];
			}

			$codesByPermission[] = $codes;
		}

		return $codesByPermission;
	}

	/**
	 * Tells whether a required role is given to the code of all employees, which UserModel::getAccessCodes()
	 * adds to the employees in memory only while the structure is not converted: b_user_access has not got it.
	 *
	 * @param list<list<string>> $codesByPermission
	 */
	private function isEmployeeCodeAddedInMemory(array $codesByPermission): bool
	{
		foreach ($codesByPermission as $codes)
		{
			if (in_array(self::ALL_EMPLOYEES_ACCESS_CODE, $codes, true))
			{
				return
					ModuleManager::isModuleInstalled('intranet')
					&& !Storage::instance()->isCompanyStructureConverted()
				;
			}
		}

		return false;
	}

	/**
	 * Returns the admins by the active membership in the active admin group, as CUser::GetUserGroupEx() reads it,
	 * with one query on every call. The current user is checked in the database too, not by the groups of the
	 * session that UserModel::isAdmin() uses: the session keeps a revoked admin group until the auth actions
	 * of the user are processed. The answers differ only while the session is outdated, and then this one is fresher.
	 *
	 * @param list<int> $userIds
	 * @return list<int>
	 */
	private function filterAdminUserIds(array $userIds): array
	{
		$now = new SqlExpression(Application::getConnection()->getSqlHelper()->getCurrentDateTimeFunction());
		$rows = UserGroupTable::query()
			->setSelect(['USER_ID'])
			->where('GROUP_ID', self::ADMIN_GROUP_ID)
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
			->where('GROUP.ACTIVE', 'Y')
			->fetchAll()
		;

		$adminIds = [];
		foreach ($rows as $row)
		{
			$adminIds[] = (int)$row['USER_ID'];
		}

		return $adminIds;
	}

	/**
	 * Recalculates the access codes of the users marked for recalculation, the same way
	 * CAccess::UpdateCodes() does before the codes of a single user are read. Only the marks of the providers
	 * that recalculate codes count: nobody removes the marks of the others, and CAccess reads their codes
	 * as they are. CAccess::UpdateCodes() skips a pair of the user and the provider at once while another process
	 * holds its lock: then the method waits for the locks of the skipped pairs and repeats the whole pass
	 * for a fresh moment, without waiting, as the marks and the codes may change during the wait.
	 *
	 * @param list<int> $userIds
	 * @return list<int> the users whose recalculation is not committed: their stored codes must not be read
	 */
	private function refreshOutdatedAccessCodes(array $userIds): array
	{
		// loading CAccess adds the handler that gives the providers of main
		$access = new \CAccess();
		$providerIds = $this->getRecalculatingAccessCodeProviderIds();
		if (empty($providerIds))
		{
			return [];
		}

		$skippedPairs = $this->updateMarkedAccessCodes($access, $userIds, $providerIds);
		if (empty($skippedPairs))
		{
			return [];
		}

		$this->waitForAccessCodesUpdates($skippedPairs);

		$unrecalculatedUserIds = [];
		foreach ($this->updateMarkedAccessCodes($access, $userIds, $providerIds) as [$userId])
		{
			$unrecalculatedUserIds[$userId] = $userId;
		}

		return array_values($unrecalculatedUserIds);
	}

	/**
	 * Recalculates the marked access codes of the users for the current moment. Every marked pair of the user
	 * and the provider costs one more query: the recalculation is requested again before the codes are updated.
	 * When there are marked users, one more query finds the pairs whose marks are left. Only a committed
	 * recalculation removes a mark, in the transaction that writes the codes: the codes of such a pair are not
	 * recalculated.
	 *
	 * @param list<int> $userIds
	 * @param list<string> $providerIds the providers that recalculate codes
	 * @return list<array{0: int, 1: string}> the marked pairs of the user and the provider whose marks are left
	 */
	private function updateMarkedAccessCodes(\CAccess $access, array $userIds, array $providerIds): array
	{
		$now = new DateTime();
		$markedUserIds = [];
		foreach ($this->findDueRecalculationPairs($userIds, $providerIds, $now) as [$userId, $providerId])
		{
			// CAccess::$arChecked of a long process may miss a mark of another process: the request resets it
			\CAccess::RecalculateForUser($userId, $providerId);
			$markedUserIds[$userId] = $userId;
		}

		if (empty($markedUserIds))
		{
			return [];
		}

		foreach ($markedUserIds as $userId)
		{
			$access->UpdateCodes(['USER_ID' => $userId]);
		}

		return $this->findDueRecalculationPairs(array_values($markedUserIds), $providerIds, $now);
	}

	/**
	 * Returns the providers whose codes CAccess::UpdateCodes() recalculates, collected as the constructor
	 * of CAccess collects them: CAccess gives the classes of its providers to nobody.
	 *
	 * @return list<string>
	 */
	private function getRecalculatingAccessCodeProviderIds(): array
	{
		$classesByProviderId = [];
		foreach (GetModuleEvents('main', 'OnAuthProvidersBuildList', true) as $event)
		{
			$providers = ExecuteModuleEventEx($event);
			if (!is_array($providers))
			{
				continue;
			}

			if (!is_array($providers[0] ?? null))
			{
				$providers = [$providers];
			}

			foreach ($providers as $provider)
			{
				if (isset($provider['ID'], $provider['CLASS']))
				{
					$classesByProviderId[$provider['ID']] = (string)$provider['CLASS'];
				}
			}
		}

		$providerIds = [];
		foreach ($classesByProviderId as $providerId => $className)
		{
			if (class_exists($className) && is_callable([new $className(), 'UpdateCodes']))
			{
				$providerIds[] = (string)$providerId;
			}
		}

		return $providerIds;
	}

	/**
	 * Waits for the other processes that hold the locks CAccess::UpdateCodes() takes for the pairs of the user
	 * and the provider. Every lock is released at once and is not held during CAccess::UpdateCodes():
	 * on MySQL 5.6 GET_LOCK() releases the previous lock of the session.
	 *
	 * @param list<array{0: int, 1: string}> $pairs
	 */
	private function waitForAccessCodesUpdates(array $pairs): void
	{
		$connection = Application::getConnection();
		foreach ($pairs as [$userId, $providerId])
		{
			// the lock name of CAccess::UpdateCodes()
			$lockName = "update_codes.{$providerId}.{$userId}";
			if ($connection->lock($lockName, self::ACCESS_CODES_UPDATE_LOCK_TIMEOUT))
			{
				$connection->unlock($lockName);
			}
		}
	}

	/**
	 * Returns the pairs of the user and the provider with a mark for recalculation that is due by the given moment.
	 *
	 * @param list<int> $userIds
	 * @param list<string> $providerIds
	 * @return list<array{0: int, 1: string}>
	 */
	private function findDueRecalculationPairs(array $userIds, array $providerIds, DateTime $now): array
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$sqlUserIds = implode(',', array_map('intval', $userIds));
		$sqlProviderIds = implode(
			',',
			array_map(static fn($providerId): string => "'" . $helper->forSql((string)$providerId) . "'", $providerIds),
		);

		// b_user_access_check has no ORM entity
		$rows = $connection->query(
			'SELECT DISTINCT USER_ID, PROVIDER_ID FROM b_user_access_check'
			. ' WHERE USER_ID IN (' . $sqlUserIds . ')'
			. ' AND PROVIDER_ID IN (' . $sqlProviderIds . ')'
			. ' AND DATE_CHECK <= ' . $helper->convertToDbDateTime($now)
		);

		$pairs = [];
		while ($row = $rows->fetch())
		{
			$pairs[] = [(int)$row['USER_ID'], (string)$row['PROVIDER_ID']];
		}

		return $pairs;
	}

	/**
	 * Returns the employees by the rule of UserModel::isEmployee(): the first department of the user is set.
	 *
	 * @param list<int> $userIds
	 * @return list<int>
	 */
	private function filterEmployeeUserIds(array $userIds): array
	{
		$rows = UserTable::query()
			->setSelect(['ID', 'UF_DEPARTMENT'])
			->whereIn('ID', $userIds)
			->fetchAll()
		;

		$employeeUserIds = [];
		foreach ($rows as $row)
		{
			$departmentIds = $row['UF_DEPARTMENT'];
			if (is_array($departmentIds) && !empty($departmentIds) && !empty(array_values($departmentIds)[0]))
			{
				$employeeUserIds[] = (int)$row['ID'];
			}
		}

		return $employeeUserIds;
	}

	/**
	 * Returns the users who have a code of every given list in b_user_access; chat codes do not count,
	 * as in CAccess::GetUserCodesArray(). The given employees also have the code of all employees.
	 *
	 * @param list<int> $userIds
	 * @param list<list<string>> $codesByPermission
	 * @param list<int> $employeeUserIds
	 * @return list<int>
	 */
	private function filterUserIdsByAccessCodes(
		array $userIds,
		array $codesByPermission,
		array $employeeUserIds,
	): array
	{
		$employeeUserIdMap = array_flip($employeeUserIds);
		foreach ($codesByPermission as $codes)
		{
			if (empty($userIds))
			{
				break;
			}

			$rows = UserAccessTable::query()
				->setSelect(['USER_ID'])
				->whereIn('USER_ID', $userIds)
				->whereIn('ACCESS_CODE', $codes)
				->whereNot('PROVIDER_ID', self::CHAT_ACCESS_CODE_PROVIDER_ID)
				->fetchAll()
			;

			$foundUserIds = array_flip(array_map('intval', array_column($rows, 'USER_ID')));
			if (in_array(self::ALL_EMPLOYEES_ACCESS_CODE, $codes, true))
			{
				$foundUserIds += $employeeUserIdMap;
			}
			$userIds = array_values(array_filter(
				$userIds,
				static fn(int $userId): bool => isset($foundUserIds[$userId]),
			));
		}

		return $userIds;
	}

	private function isSupportedRoleCategory(RoleCategory $category): bool
	{
		return in_array($category, [
			RoleCategory::Department,
			RoleCategory::Team,
		], true);
	}

	private function checkAccessToEditRoleCategory(RoleCategory $roleCategory, ?int $userId = null): bool
	{
		$structureAction = $roleCategory === RoleCategory::Department
			? StructureActionDictionary::ACTION_USERS_ACCESS_EDIT
			: StructureActionDictionary::ACTION_TEAM_ACCESS_EDIT
		;

		return StructureAccessController::can(
			$userId ?? (int)CurrentUser::get()->getId(),
			$structureAction,
		);
	}
}