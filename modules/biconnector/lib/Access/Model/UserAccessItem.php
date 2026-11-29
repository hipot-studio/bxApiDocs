<?php

namespace Bitrix\BIConnector\Access\Model;

use Bitrix\BIConnector\Access\Permission\PermissionTable;
use Bitrix\BIConnector\Access\Role\RoleRelationTable;
use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Role\RoleUtil;
use Bitrix\Main;

final class UserAccessItem extends Main\Access\User\UserModel
{
	private ?array $permissions = null;
	/** @var array<int, array{groups: array<int, int[]>, cells: array<string, int[]>}>|null */
	private ?array $tableRightsByRole = null;
	private ?bool $isAdminResolved = null;

	/**
	 * Drops the model kept for the rest of the request, so the next access check reads roles and permissions anew.
	 */
	public static function forget(int $userId): void
	{
		// The key repeats the one of UserModel::createFromId.
		unset(static::$cache['USER_' . static::class . '_' . $userId]);
	}

	public function isAdmin(): bool
	{
		if ($this->isAdminResolved !== null)
		{
			return $this->isAdminResolved;
		}

		if ($this->userId <= 0)
		{
			$this->isAdminResolved = false;

			return $this->isAdminResolved;
		}

		$this->isAdminResolved =
			parent::isAdmin()
			|| (
				Main\Loader::includeModule('bitrix24')
				&& (
					\CBitrix24::IsPortalAdmin($this->userId)
					|| \Bitrix\Bitrix24\Integrator::isIntegrator($this->userId)
				)
			)
		;

		return $this->isAdminResolved;
	}

	public function getRoles(): array
	{
		if ($this->roles === null)
		{
			$this->roles = [];
			if ($this->userId === 0 || empty($this->getAccessCodes()))
			{
				return $this->roles;
			}

			$relationRows = RoleRelationTable::query()
				->addSelect('ROLE_ID')
				->whereIn('RELATION', $this->getAccessCodes())
				->exec()
				->fetchAll()
			;

			$this->roles = array_unique(
				array_column($relationRows, 'ROLE_ID')
			);
		}

		return $this->roles;
	}

	public function getPermission(string $permissionId): ?int
	{
		$permissions = $this->getPermissions();

		$permissions[$permissionId] = $permissions[$permissionId] ?? null;

		if (is_array($permissions[$permissionId]))
		{
			$permissions[$permissionId] =
				isset($permissions[$permissionId][0])
					? (int)$permissions[$permissionId][0]
					: null
			;
		}

		return $permissions[$permissionId];
	}

	/**
	 * Returns multiple permission if exists.
	 *
	 * @param string $permissionId String identificatior of permission.
	 *
	 * @return array|null
	 */
	public function getPermissionMulti(string $permissionId): ?array
	{
		if ($this->isAdmin())
		{
			return [PermissionDictionary::VALUE_VARIATION_ALL];
		}

		$permissions = $this->getPermissions();
		$permissions[$permissionId] = $permissions[$permissionId] ?? null;

		return is_array($permissions[$permissionId]) ? $permissions[$permissionId] : null;
	}

	/**
	 * Makes the next check read the rights of the roles again, after they were saved within the same hit.
	 *
	 * @return void
	 */
	public function forgetPermissions(): void
	{
		$this->permissions = null;
		$this->tableRightsByRole = null;
	}

	/**
	 * Returns the rights of the table axis split by the roles of the user.
	 *
	 * A cell of a role replaces the group rights of that very role only, and the united map has forgotten
	 * which role gave which value. The split is gathered by the same query as the map.
	 *
	 * The links of the cells to row rules go to "rules": the ids of the rules by the code of the table.
	 *
	 * @return array<int, array{groups: array<int, int[]>, cells: array<string, int[]>, rules: array<string, int[]>}>
	 */
	public function getTableRightsByRole(): array
	{
		$this->getPermissions();

		return $this->tableRightsByRole ?? [];
	}

	/**
	 * Returns permission list in format ['permission_id' => 1 or 0].
	 *
	 * @return array
	 */
	private function getPermissions(): array
	{
		if ($this->permissions !== null)
		{
			return $this->permissions;
		}

		$this->permissions = [];
		$this->tableRightsByRole = [];
		$roles = $this->getRoles();

		if (empty($roles))
		{
			return $this->permissions;
		}

		$query = PermissionTable::query();

		$permissions = $query
			->addSelect('ROLE_ID')
			->addSelect('PERMISSION_ID')
			->addSelect('VALUE')
			->whereIn('ROLE_ID', $roles)
			->exec()
		;
		while ($permission = $permissions->fetch())
		{
			$permissionId = $permission['PERMISSION_ID'];
			// Links of the cells to row rules are extra data of a table right, not a part of this map.
			$ruleTableCode = PermissionDictionary::getTableCodeFromRulePermission($permissionId);
			if ($ruleTableCode !== null)
			{
				// a link with a spoiled value still restricts the cell: the resolver finds no rule for it
				$this->addTableRight((int)$permission['ROLE_ID'], 'rules', $ruleTableCode, (int)$permission['VALUE']);

				continue;
			}

			$value = (int)$permission['VALUE'];

			// Overrides of a role for a table are answered by the table rule, not through this map.
			$tableCode = PermissionDictionary::getTableCodeFromCellPermission($permissionId);
			if ($tableCode !== null)
			{
				$this->addTableRight((int)$permission['ROLE_ID'], 'cells', $tableCode, $value);

				continue;
			}

			if (PermissionDictionary::isTableGroupPermission($permissionId))
			{
				$groupId = PermissionDictionary::getTableGroupIdFromPermission($permissionId);
				$this->addTableRight((int)$permission['ROLE_ID'], 'groups', $groupId, $value);
			}

			$permissionDescription = PermissionDictionary::getPermission($permissionId);

			if (
				$permissionDescription['type'] === PermissionDictionary::TYPE_MULTIVARIABLES
				|| $permissionDescription['type'] === PermissionDictionary::TYPE_DEPENDENT_VARIABLES
			)
			{
				$this->permissions[$permissionId] = $this->permissions[$permissionId] ?? [];
				if (in_array(PermissionDictionary::VALUE_VARIATION_ALL, $this->permissions[$permissionId], true))
				{
					continue;
				}

				if ($value === PermissionDictionary::VALUE_VARIATION_ALL)
				{
					$this->permissions[$permissionId] = [$value];
				}
				elseif (!in_array($value, $this->permissions[$permissionId], true))
				{
					$this->permissions[$permissionId][] = $value;
				}
			}
			else
			{
				$this->permissions[$permissionId] = $this->permissions[$permissionId] ?? 0;
				if ($value > $this->permissions[$permissionId])
				{
					$this->permissions[$permissionId] = $value;
				}
			}
		}

		return $this->permissions;
	}

	private function addTableRight(int $roleId, string $kind, int|string $key, int $value): void
	{
		$this->tableRightsByRole[$roleId] ??= ['groups' => [], 'cells' => [], 'rules' => []];
		$this->tableRightsByRole[$roleId][$kind][$key][] = $value;
	}

	public function canDeleteRestApp(): bool
	{
		$currentUser = Main\Engine\CurrentUser::get();

		return $this->isAdmin() || $currentUser->canDoOperation('bitrix24_config');
	}

	/**
	 * Grants the rows of a new group of dashboards to the roles that manage the rights of that axis.
	 *
	 * The receiver is a role of the creator holding the right of the dashboard section: the screen is
	 * one and the roles are common to it, so the role that may edit the rows of this axis is the role
	 * that gets them. A group granted to nobody would show the creator "granted to nobody" over an
	 * access he has just opened.
	 *
	 * @return bool Whether anything was granted.
	 *
	 * @throws \Bitrix\Main\Db\SqlQueryException
	 */
	public function fillDefaultGroupAccess(int $groupId): bool
	{
		$roles = $this->getRoles();

		if (empty($roles))
		{
			return false;
		}

		$accessibleRoles = $this->getRolesManagingDashboardRights($roles);
		if (empty($accessibleRoles))
		{
			return false;
		}

		$permissionGroupId = PermissionDictionary::getDashboardGroupPermissionId($groupId);
		$defaultPermissionValues = PermissionDictionary::getDefaultPermissionGroupValues();

		$dashboardPermissions = [];
		foreach ($accessibleRoles as $roleId)
		{
			foreach ($defaultPermissionValues as $defaultValue)
			{
				$dashboardPermissions[] = [
					'ROLE_ID' => $roleId,
					'PERMISSION_ID' => $permissionGroupId,
					'VALUE' => $defaultValue,
				];
			}
		}

		RoleUtil::insertPermissions($dashboardPermissions);

		return true;
	}

	/**
	 * Roles of the person that may edit the rights of the dashboard section.
	 *
	 * @param int[] $roles
	 *
	 * @return int[]
	 */
	private function getRolesManagingDashboardRights(array $roles): array
	{
		$rows = PermissionTable::query()
			->addSelect('ROLE_ID')
			->whereIn('ROLE_ID', $roles)
			->where('PERMISSION_ID', PermissionDictionary::BIC_SECTION_EDIT_DASHBOARD_RIGHTS)
			->where('VALUE', 1)
			->exec()
			->fetchAll()
		;

		return array_unique(array_map('intval', array_column($rows, 'ROLE_ID')));
	}

	/**
	 * Fills default table group access permissions for roles that have edit rights.
	 *
	 * The operations come from the table axis: the codes of the dashboard axis would mean something
	 * else under a table group permission id.
	 *
	 * @param int $groupId
	 *
	 * @return bool Whether anything was granted.
	 *
	 * @throws \Bitrix\Main\Db\SqlQueryException
	 *
	 * @deprecated No caller left: a new table group is opened to nobody. The role that holds the
	 *             rights of the table axis carries no right 4, so the selection below would find no
	 *             role anyway. Kept as the counterpart of fillDefaultGroupAccess() until the axis
	 *             decides how a new table group is opened.
	 */
	public function fillDefaultTableGroupAccess(int $groupId): bool
	{
		$roles = $this->getRoles();

		if (empty($roles))
		{
			return false;
		}

		$roleEditableRights = PermissionTable::query()
			->addSelect('ROLE_ID')
			->whereIn('ROLE_ID', $roles)
			->where('PERMISSION_ID', PermissionDictionary::BIC_SETTINGS_EDIT_TABLE_RIGHTS)
			->where('VALUE', 1)
			->exec()
		;

		$accessibleRoles = array_column($roleEditableRights->fetchAll(), 'ROLE_ID');
		if (empty($accessibleRoles))
		{
			return false;
		}

		$permissionGroupId = PermissionDictionary::getTableGroupPermissionId($groupId);
		$permissionCodes = PermissionDictionary::getTablePermissionCodes();

		$tablePermissions = [];
		foreach ($accessibleRoles as $roleId)
		{
			foreach ($permissionCodes as $permissionCode)
			{
				$tablePermissions[] = [
					'ROLE_ID' => $roleId,
					'PERMISSION_ID' => $permissionGroupId,
					'VALUE' => $permissionCode,
				];
			}
		}

		RoleUtil::insertPermissions($tablePermissions);

		return true;
	}
}
