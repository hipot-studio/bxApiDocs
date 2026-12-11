<?php

namespace Bitrix\BIConnector\Public\Provider\TableCell;

use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Permission\PermissionTable;
use Bitrix\BIConnector\Internal\Model\RowRuleTable;

/**
 * Reads the links of the cells of roles and tables to row rules for the rights screen.
 *
 * A link is given only while it is valid: its rule exists and belongs to the table of the cell. An invalid
 * link stays stored until the next save of the cell. The answer does not depend on the row rules flag:
 * whether to read it is up to the caller.
 */
final class CellRuleProvider
{
	/**
	 * @param int[]|null $roleIds null - all roles.
	 * @param string[]|null $tableCodes null - all tables.
	 *
	 * @return array<int, array<string, int[]>> Rule ids by role and table code, ascending.
	 */
	public function getRuleIds(?array $roleIds = null, ?array $tableCodes = null): array
	{
		$filter = [
			'%=PERMISSION_ID' => PermissionDictionary::getTableRulePermissionId('') . '%',
		];

		$tableFilter = null;
		if ($tableCodes !== null)
		{
			$tableCodes = array_values(array_unique(array_filter(
				array_map('strval', $tableCodes),
				static fn(string $tableCode): bool => $tableCode !== '',
			)));
			if (empty($tableCodes))
			{
				return [];
			}

			$tableFilter = array_fill_keys($tableCodes, true);
			$filter['@PERMISSION_ID'] = array_map(PermissionDictionary::getTableRulePermissionId(...), $tableCodes);
		}

		if ($roleIds !== null)
		{
			$roleIds = $this->normalizeIds($roleIds);
			if (empty($roleIds))
			{
				return [];
			}

			$filter['@ROLE_ID'] = $roleIds;
		}

		$rows = PermissionTable::getList([
			'select' => ['ROLE_ID', 'PERMISSION_ID', 'VALUE'],
			'filter' => $filter,
		]);

		$links = [];
		$ruleIds = [];
		while ($row = $rows->fetch())
		{
			$permissionId = (string)$row['PERMISSION_ID'];
			// MySQL matches the prefix without case: every row is checked again
			$tableCode = PermissionDictionary::getTableCodeFromRulePermission($permissionId);
			$ruleId = (int)$row['VALUE'];
			if ($tableCode === null || $ruleId <= 0 || ($tableFilter !== null && !isset($tableFilter[$tableCode])))
			{
				continue;
			}

			$links[(int)$row['ROLE_ID']][$tableCode][$ruleId] = $ruleId;
			$ruleIds[$ruleId] = $ruleId;
		}

		if (empty($links))
		{
			return [];
		}

		$tableCodes = $this->getTableCodesOfRules(array_values($ruleIds));

		$result = [];
		ksort($links);
		foreach ($links as $roleId => $cells)
		{
			ksort($cells, SORT_STRING);
			foreach ($cells as $tableCode => $cellRuleIds)
			{
				$tableCode = (string)$tableCode;
				$valid = array_values(array_filter(
					$cellRuleIds,
					static fn(int $ruleId): bool => ($tableCodes[$ruleId] ?? null) === $tableCode,
				));
				if (empty($valid))
				{
					continue;
				}

				sort($valid);
				$result[$roleId][$tableCode] = $valid;
			}
		}

		return $result;
	}

	/**
	 * @param int[] $ruleIds
	 *
	 * @return array<int, string> Table code by rule id, only for the rules that exist.
	 */
	private function getTableCodesOfRules(array $ruleIds): array
	{
		$rows = RowRuleTable::getList([
			'select' => ['ID', 'TABLE_CODE'],
			'filter' => ['@ID' => $ruleIds],
		]);

		$tableCodes = [];
		while ($row = $rows->fetch())
		{
			$tableCodes[(int)$row['ID']] = (string)$row['TABLE_CODE'];
		}

		return $tableCodes;
	}

	/**
	 * @param array $ids
	 *
	 * @return int[]
	 */
	private function normalizeIds(array $ids): array
	{
		$result = [];
		foreach ($ids as $id)
		{
			$id = (int)$id;
			if ($id > 0)
			{
				$result[$id] = $id;
			}
		}

		return array_values($result);
	}
}
