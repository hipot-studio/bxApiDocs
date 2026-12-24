<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Permission\PermissionTable;
use Bitrix\BIConnector\Access\Role\RoleDictionary;
use Bitrix\BIConnector\Access\Role\RoleTable;
use Bitrix\BIConnector\Access\Rule\TableRule;
use Bitrix\BIConnector\Access\TableGroup\TableGroupBindingTable;
use Bitrix\BIConnector\Access\TableGroup\TableGroupTable;
use Bitrix\BIConnector\Internal\Repository\TableLinkRepository;
use Bitrix\BIConnector\Public\Provider\TableCell\CellRuleProvider;

/**
 * The roles that lose the restriction of the rows of a table when its link to a parent is removed or changed.
 *
 * A role loses it when it views the child table and on the parent either does not view it or views it with at least
 * one valid row rule: such a role now sees the rows of the child the parent hid from it. A role that views the parent
 * without rules loses the restriction of the chain of the parent: when it does not view an ancestor of the parent or
 * views it with valid row rules. A role unrestricted on the whole chain loses nothing. Whether a role views a table is
 * decided by TableRule on the rows read here.
 *
 * The rows of the children of the table follow its rows: such a role also loses the restriction of every descendant
 * it views together with the tables between it and the table. A role that loses nothing on the table loses nothing
 * below it either.
 *
 * Nothing is read from a cache: inside the transaction of a save the reader sees the rights and the groups the same
 * transaction has just written; outside of it, the saved ones.
 */
class WidenRoleReader
{
	public const PARENT_ACCESS_RULES = 'RULES';
	public const PARENT_ACCESS_NO_VIEW = 'NO_VIEW';
	public const PARENT_ACCESS_LINK = 'LINK';

	private readonly CellRuleProvider $rules;
	private readonly TableLinkRepository $links;

	public function __construct(?CellRuleProvider $rules = null, ?TableLinkRepository $links = null)
	{
		$this->rules = $rules ?? new CellRuleProvider();
		$this->links = $links ?? new TableLinkRepository();
	}

	/**
	 * @param string $tableCode The child table of the link.
	 * @param string $parentTableCode The parent of the link that is removed or changed.
	 *
	 * @return list<array{id: int, name: string, parentAccess: string, ruleCount: int,
	 *     dependentTableCodes: list<string>}> By name; the descendants of the table that open for the role too.
	 */
	public function read(string $tableCode, string $parentTableCode): array
	{
		return $this->readMany([$tableCode => $parentTableCode])[$tableCode];
	}

	/**
	 * The roles of read() for several links at once: the bindings, the groups, the rights, the rules and the names of
	 * the roles are read by one query each, whatever the number of the links; the links of the ancestors of the
	 * parents by one query a level of the chain.
	 *
	 * @param array<string, string> $parentByTable The parent of the link that is removed or changed, by the code of
	 *     its child table.
	 *
	 * @return array<string, list<array{id: int, name: string, parentAccess: string, ruleCount: int,
	 *     dependentTableCodes: list<string>}>> The roles of read(), by the code of the child table, in the order of
	 *     the argument.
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

		$ancestorsByParent = $this->getAncestorsByParent(array_values(array_unique($pairs)));
		$ancestorCodes = empty($ancestorsByParent) ? [] : array_merge(...array_values($ancestorsByParent));
		$parentByDescendant = $this->getParentByDescendant(array_keys($pairs));
		$tableCodes = array_values(array_unique([
			...array_keys($pairs),
			...array_values($pairs),
			...$ancestorCodes,
			...array_map('strval', array_keys($parentByDescendant)),
		]));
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
			: $this->rules->getRuleIds(
				array_keys($viewersOfParent),
				array_values(array_unique([...array_values($pairs), ...$ancestorCodes])),
			);

		$rolesByTable = [];
		$roleIds = [];
		foreach ($affectedByTable as $tableCode => $affected)
		{
			$parentTableCode = $pairs[$tableCode];
			foreach ($affected as $roleId => $viewsParent)
			{
				$ruleCount = $viewsParent ? count($ruleIds[$roleId][$parentTableCode] ?? []) : 0;
				if (!$viewsParent)
				{
					$parentAccess = self::PARENT_ACCESS_NO_VIEW;
				}
				elseif ($ruleCount > 0)
				{
					$parentAccess = self::PARENT_ACCESS_RULES;
				}
				elseif ($this->isRestrictedByAncestors(
					$rightsByRole[$roleId],
					$ruleIds[$roleId] ?? [],
					$ancestorsByParent[$parentTableCode] ?? [],
					$groupIdsByTable,
					$existingGroupIds,
				))
				{
					$parentAccess = self::PARENT_ACCESS_LINK;
				}
				else
				{
					continue;
				}

				$rolesByTable[$tableCode][$roleId] = [
					'id' => $roleId,
					'name' => '',
					'parentAccess' => $parentAccess,
					'ruleCount' => $ruleCount,
					'dependentTableCodes' => $this->getOpenedDescendants(
						$tableCode,
						$parentByDescendant,
						$rightsByRole[$roleId],
						$groupIdsByTable,
						$existingGroupIds,
					),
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
	 * The ancestors of every parent by the saved links, nearest first, at most TableLinkGraph::MAX_DEPTH of them and
	 * without repeats.
	 *
	 * @param string[] $parentTableCodes
	 *
	 * @return array<string, string[]> By the code of the parent; the parents without a link are left out.
	 */
	private function getAncestorsByParent(array $parentTableCodes): array
	{
		/** @var array<string, string> $parentByTable */
		$parentByTable = [];
		$frontier = $parentTableCodes;
		for ($level = 0; $level < TableLinkGraph::MAX_DEPTH && !empty($frontier); $level++)
		{
			$next = [];
			foreach ($this->links->findByTableCodes($frontier) as $tableCode => $link)
			{
				$parentByTable[$tableCode] = $link->getParentTableCode();
				$next[] = $link->getParentTableCode();
			}
			$frontier = array_values(array_unique(array_filter(
				$next,
				static fn(string $code): bool => !array_key_exists($code, $parentByTable),
			)));
		}

		$result = [];
		foreach ($parentTableCodes as $parentTableCode)
		{
			$seen = [$parentTableCode => true];
			$code = $parentTableCode;
			while (count($seen) <= TableLinkGraph::MAX_DEPTH && isset($parentByTable[$code]))
			{
				$code = $parentByTable[$code];
				if (isset($seen[$code]))
				{
					break;
				}
				$seen[$code] = true;
				$result[$parentTableCode][] = $code;
			}
		}

		return $result;
	}

	/**
	 * The parent of every descendant of the tables by the saved links, at most TableLinkGraph::MAX_DEPTH levels down
	 * and without repeats.
	 *
	 * @param string[] $tableCodes
	 *
	 * @return array<string, string> By the code of the descendant.
	 */
	private function getParentByDescendant(array $tableCodes): array
	{
		$result = [];
		$seen = array_fill_keys($tableCodes, true);
		$level = $tableCodes;
		for ($depth = 0; $depth < TableLinkGraph::MAX_DEPTH && !empty($level); $depth++)
		{
			$next = [];
			foreach ($this->links->findByParentTableCodes($level) as $link)
			{
				$childCode = $link->getTableCode();
				if (!isset($seen[$childCode]))
				{
					$seen[$childCode] = true;
					$result[$childCode] = $link->getParentTableCode();
					$next[] = $childCode;
				}
			}
			$level = $next;
		}

		return $result;
	}

	/**
	 * The descendants of the table whose rows open for a role that loses the restriction of the table: the role views
	 * the descendant and every table between it and the table.
	 *
	 * @param array<string, string> $parentByDescendant
	 * @param array{groups: array<int, int[]>, cells: array<string, int[]>} $roleRights
	 * @param array<string, int[]> $groupIdsByTable
	 * @param array<int, true> $existingGroupIds
	 *
	 * @return list<string> In the order of the code.
	 */
	private function getOpenedDescendants(
		string $tableCode,
		array $parentByDescendant,
		array $roleRights,
		array $groupIdsByTable,
		array $existingGroupIds,
	): array
	{
		$result = [];
		foreach (array_keys($parentByDescendant) as $descendantCode)
		{
			$descendantCode = (string)$descendantCode;
			$opens = false;
			$code = $descendantCode;
			for ($step = 0; $step < TableLinkGraph::MAX_DEPTH; $step++)
			{
				$viewsCode = TableRule::isAllowedForRoleByGroups(
					$roleRights,
					$code,
					$groupIdsByTable[$code] ?? [],
					PermissionDictionary::BIC_TABLE_VIEW,
					$existingGroupIds,
				);
				if (!$viewsCode || !isset($parentByDescendant[$code]))
				{
					break;
				}

				$code = $parentByDescendant[$code];
				if ($code === $tableCode)
				{
					$opens = true;
					break;
				}
			}

			if ($opens)
			{
				$result[] = $descendantCode;
			}
		}
		sort($result);

		return $result;
	}

	/**
	 * Whether the chain of the parent restricts the rows for a role that views the parent without rules: the role
	 * does not view an ancestor or views it with valid row rules.
	 *
	 * @param array{groups: array<int, int[]>, cells: array<string, int[]>} $roleRights
	 * @param array<string, int[]> $roleRuleIds
	 * @param string[] $ancestorCodes
	 * @param array<string, int[]> $groupIdsByTable
	 * @param array<int, true> $existingGroupIds
	 */
	private function isRestrictedByAncestors(
		array $roleRights,
		array $roleRuleIds,
		array $ancestorCodes,
		array $groupIdsByTable,
		array $existingGroupIds,
	): bool
	{
		foreach ($ancestorCodes as $ancestorCode)
		{
			$viewsAncestor = TableRule::isAllowedForRoleByGroups(
				$roleRights,
				$ancestorCode,
				$groupIdsByTable[$ancestorCode] ?? [],
				PermissionDictionary::BIC_TABLE_VIEW,
				$existingGroupIds,
			);
			if (!$viewsAncestor || !empty($roleRuleIds[$ancestorCode]))
			{
				return true;
			}
		}

		return false;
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
	 * @param array<int, array{id: int, name: string, parentAccess: string, ruleCount: int,
	 *     dependentTableCodes: list<string>}> $roles
	 * @param array<int, string> $names
	 *
	 * @return list<array{id: int, name: string, parentAccess: string, ruleCount: int,
	 *     dependentTableCodes: list<string>}>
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
