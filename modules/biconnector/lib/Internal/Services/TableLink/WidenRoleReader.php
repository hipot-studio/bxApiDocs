<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Permission\PermissionTable;
use Bitrix\BIConnector\Access\Role\RoleDictionary;
use Bitrix\BIConnector\Access\Role\RoleTable;
use Bitrix\BIConnector\Access\Rule\TableRule;
use Bitrix\BIConnector\Access\TableGroup\TableGroupBindingTable;
use Bitrix\BIConnector\Access\TableGroup\TableGroupTable;
use Bitrix\BIConnector\Public\Provider\TableCell\CellRuleProvider;

/**
 * The roles that lose the restriction of the rows of a table when its link to a parent is removed or changed.
 *
 * A role loses it when it views the child table and on the parent either does not view it or views it with at least
 * one valid row rule: such a role now sees the rows of the child the parent hid from it. A role that views the parent
 * without rules loses nothing. Whether a role views a table is decided by TableRule on the rows read here.
 *
 * Nothing is read from a cache: inside the transaction of a save the reader sees the rights and the groups the same
 * transaction has just written; outside of it, the saved ones.
 */
class WidenRoleReader
{
	public const PARENT_ACCESS_RULES = 'RULES';
	public const PARENT_ACCESS_NO_VIEW = 'NO_VIEW';

	private readonly CellRuleProvider $rules;

	public function __construct(?CellRuleProvider $rules = null)
	{
		$this->rules = $rules ?? new CellRuleProvider();
	}

	/**
	 * @param string $tableCode The child table of the link.
	 * @param string $parentTableCode The parent of the link that is removed or changed.
	 *
	 * @return list<array{id: int, name: string, parentAccess: string, ruleCount: int}> By name.
	 */
	public function read(string $tableCode, string $parentTableCode): array
	{
		return $this->readMany([$tableCode => $parentTableCode])[$tableCode];
	}

	/**
	 * The roles of read() for several links at once: the bindings, the groups, the rights, the rules and the names of
	 * the roles are read by one query each, whatever the number of the links.
	 *
	 * @param array<string, string> $parentByTable The parent of the link that is removed or changed, by the code of
	 *     its child table.
	 *
	 * @return array<string, list<array{id: int, name: string, parentAccess: string, ruleCount: int}>> The roles of
	 *     read(), by the code of the child table, in the order of the argument.
	 */
	public function readMany(array $parentByTable): array
	{
		$result = [];
		$pairs = [];
		foreach ($parentByTable as $tableCode => $parentTableCode)
		{
			$tableCode = (string)$tableCode;
			$result[$tableCode] = [];
			$pairs[$tableCode] = (string)$parentTableCode;
		}

		if (empty($pairs))
		{
			return [];
		}

		$tableCodes = array_values(array_unique([...array_keys($pairs), ...array_values($pairs)]));
		$groupIdsByTable = $this->getGroupIdsByTable($tableCodes);
		$childCodes = array_filter(
			array_keys($pairs),
			static fn(string $tableCode): bool => !empty($groupIdsByTable[$tableCode]),
		);
		if (empty($childCodes))
		{
			return $result;
		}

		$tableGroupIds = array_values(array_unique(array_merge(...array_values($groupIdsByTable))));
		$existingGroupIds = $this->getExistingGroupIds($tableGroupIds);
		$rightsByRole = $this->getRightsByRole($tableCodes, $tableGroupIds);

		/** @var array<string, array<int, bool>> $affectedByTable Whether the role views the parent, by child. */
		$affectedByTable = [];
		$viewersOfParent = [];
		foreach ($childCodes as $tableCode)
		{
			$parentTableCode = $pairs[$tableCode];
			foreach ($rightsByRole as $roleId => $roleRights)
			{
				$viewsTable = TableRule::isAllowedForRoleByGroups(
					$roleRights,
					$tableCode,
					$groupIdsByTable[$tableCode],
					PermissionDictionary::BIC_TABLE_VIEW,
					$existingGroupIds,
				);
				if (!$viewsTable)
				{
					continue;
				}

				$viewsParent = TableRule::isAllowedForRoleByGroups(
					$roleRights,
					$parentTableCode,
					$groupIdsByTable[$parentTableCode] ?? [],
					PermissionDictionary::BIC_TABLE_VIEW,
					$existingGroupIds,
				);
				$affectedByTable[$tableCode][$roleId] = $viewsParent;
				if ($viewsParent)
				{
					$viewersOfParent[$roleId] = true;
				}
			}
		}

		if (empty($affectedByTable))
		{
			return $result;
		}

		$ruleIds = empty($viewersOfParent)
			? []
			: $this->rules->getRuleIds(array_keys($viewersOfParent), array_values(array_unique($pairs)));

		$rolesByTable = [];
		$roleIds = [];
		foreach ($affectedByTable as $tableCode => $affected)
		{
			$parentTableCode = $pairs[$tableCode];
			foreach ($affected as $roleId => $viewsParent)
			{
				$ruleCount = $viewsParent ? count($ruleIds[$roleId][$parentTableCode] ?? []) : 0;
				if ($viewsParent && $ruleCount === 0)
				{
					continue;
				}

				$rolesByTable[$tableCode][$roleId] = [
					'id' => $roleId,
					'name' => '',
					'parentAccess' => $viewsParent ? self::PARENT_ACCESS_RULES : self::PARENT_ACCESS_NO_VIEW,
					'ruleCount' => $ruleCount,
				];
				$roleIds[$roleId] = true;
			}
		}

		$names = $this->getRoleNames(array_keys($roleIds));
		foreach ($rolesByTable as $tableCode => $roles)
		{
			$result[$tableCode] = self::nameAndSort($roles, $names);
		}

		return $result;
	}

	/**
	 * @param string[] $tableCodes
	 *
	 * @return array<string, int[]>
	 */
	private function getGroupIdsByTable(array $tableCodes): array
	{
		$result = array_fill_keys($tableCodes, []);
		$rows = TableGroupBindingTable::getList([
			'select' => ['GROUP_ID', 'TABLE_CODE'],
			'filter' => ['@TABLE_CODE' => $tableCodes],
		]);
		while ($row = $rows->fetch())
		{
			$tableCode = (string)$row['TABLE_CODE'];
			// the database compares the codes without case
			if (array_key_exists($tableCode, $result))
			{
				$result[$tableCode][] = (int)$row['GROUP_ID'];
			}
		}

		return $result;
	}

	/**
	 * @param int[] $groupIds
	 *
	 * @return array<int, true>
	 */
	private function getExistingGroupIds(array $groupIds): array
	{
		if (empty($groupIds))
		{
			return [];
		}

		$result = [];
		$rows = TableGroupTable::getList([
			'select' => ['ID'],
			'filter' => ['@ID' => $groupIds],
		]);
		while ($row = $rows->fetch())
		{
			$result[(int)$row['ID']] = true;
		}

		return $result;
	}

	/**
	 * The rights of every role to the tables, parsed as UserAccessItem parses them for TableRule.
	 *
	 * @param string[] $tableCodes
	 * @param int[] $groupIds
	 *
	 * @return array<int, array{groups: array<int, int[]>, cells: array<string, int[]>}>
	 */
	private function getRightsByRole(array $tableCodes, array $groupIds): array
	{
		$permissionIds = array_map(
			static fn(string $tableCode): string => PermissionDictionary::getTableCellPermissionId($tableCode),
			$tableCodes,
		);
		foreach ($groupIds as $groupId)
		{
			$permissionIds[] = PermissionDictionary::getTableGroupPermissionId($groupId);
		}
		$codes = array_flip($tableCodes);

		$result = [];
		$rows = PermissionTable::getList([
			'select' => ['ROLE_ID', 'PERMISSION_ID', 'VALUE'],
			'filter' => ['@PERMISSION_ID' => $permissionIds],
		]);
		while ($row = $rows->fetch())
		{
			$roleId = (int)$row['ROLE_ID'];
			$permissionId = (string)$row['PERMISSION_ID'];
			$value = (int)$row['VALUE'];

			$cellTableCode = PermissionDictionary::getTableCodeFromCellPermission($permissionId);
			if ($cellTableCode !== null)
			{
				if (isset($codes[$cellTableCode]))
				{
					$result[$roleId] ??= ['groups' => [], 'cells' => []];
					$result[$roleId]['cells'][$cellTableCode][] = $value;
				}

				continue;
			}

			if (PermissionDictionary::isTableGroupPermission($permissionId))
			{
				$groupId = PermissionDictionary::getTableGroupIdFromPermission($permissionId);
				$result[$roleId] ??= ['groups' => [], 'cells' => []];
				$result[$roleId]['groups'][$groupId][] = $value;
			}
		}

		return $result;
	}

	/**
	 * @param int[] $roleIds
	 *
	 * @return array<int, string> The names of the roles that exist, by id.
	 */
	private function getRoleNames(array $roleIds): array
	{
		if (empty($roleIds))
		{
			return [];
		}

		$names = [];
		$rows = RoleTable::getList([
			'select' => ['ID', 'NAME'],
			'filter' => ['@ID' => $roleIds],
		]);
		while ($row = $rows->fetch())
		{
			$name = (string)$row['NAME'];
			$names[(int)$row['ID']] = (string)(RoleDictionary::getRoleName($name) ?? $name);
		}

		return $names;
	}

	/**
	 * @param array<int, array{id: int, name: string, parentAccess: string, ruleCount: int}> $roles
	 * @param array<int, string> $names
	 *
	 * @return list<array{id: int, name: string, parentAccess: string, ruleCount: int}>
	 */
	private static function nameAndSort(array $roles, array $names): array
	{
		$named = [];
		foreach ($roles as $roleId => $role)
		{
			// the rights of a deleted role stay until the next save of the matrix
			if (isset($names[$roleId]))
			{
				$named[] = [...$role, 'name' => $names[$roleId]];
			}
		}

		usort(
			$named,
			static fn(array $left, array $right): int
				=> [$left['name'], $left['id']] <=> [$right['name'], $right['id']],
		);

		return $named;
	}
}
