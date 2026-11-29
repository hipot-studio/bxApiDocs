<?php

namespace Bitrix\BIConnector\Internal\Services\RowRule;

use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Permission\PermissionTable;
use Bitrix\BIConnector\Internal\Repository\RowRuleLinkRepository;
use Bitrix\Main\ORM\Fields\ExpressionField;

/**
 * Where row rules are used: the links of the cells of roles to rules are the TR<code> rows of the permission table,
 * one row per role, table and rule, with the id of the rule as the value. A rule is used while it has a link.
 */
final class RowRuleUsageReader
{
	/**
	 * @param int[] $ruleIds
	 *
	 * @return array<int, int> Number of cells by id of a used rule; an unused rule has no key.
	 */
	public function countByRuleIds(array $ruleIds): array
	{
		$ids = $this->normalizeIds($ruleIds);
		if (empty($ids))
		{
			return [];
		}

		$rows = RowRuleLinkRepository::query()
			->registerRuntimeField(new ExpressionField('CNT', 'COUNT(*)'))
			->setSelect(['VALUE', 'CNT'])
			->whereIn('VALUE', $ids)
			->setGroup(['VALUE'])
			->exec()
		;

		$counts = [];
		while ($row = $rows->fetch())
		{
			$counts[(int)$row['VALUE']] = (int)$row['CNT'];
		}

		return $counts;
	}

	/**
	 * Reads the cells of roles that refer to the rule. The caller locks the rule before: every save of a cell locks
	 * the rules it links first, so no new link to the rule appears meanwhile. The rules of the cells are read without
	 * locks: a cell changed at the same moment may show its last rule stale, which only tunes the confirmation.
	 *
	 * @return RowRulePlace[] Ordered by role and table.
	 */
	public function findPlaces(int $ruleId): array
	{
		if ($ruleId <= 0)
		{
			return [];
		}

		$linkIds = $this->findLinksOfRule($ruleId);
		if (empty($linkIds))
		{
			return [];
		}

		$ruleCounts = $this->countRulesOfCells($linkIds);
		$places = [];
		foreach ($linkIds as $roleId => $linkIdsByPermission)
		{
			foreach ($linkIdsByPermission as $permissionId => $cellLinkIds)
			{
				$places[] = new RowRulePlace(
					$roleId,
					(string)PermissionDictionary::getTableCodeFromRulePermission($permissionId),
					($ruleCounts[$roleId][$permissionId] ?? 0) <= 1,
					$cellLinkIds,
				);
			}
		}

		usort(
			$places,
			static fn(RowRulePlace $left, RowRulePlace $right): int
				=> [$left->roleId, $left->tableCode] <=> [$right->roleId, $right->tableCode],
		);

		return $places;
	}

	/**
	 * @return array<int, array<string, int[]>> Ids of the links to the rule: by role, then by the permission of the table.
	 */
	private function findLinksOfRule(int $ruleId): array
	{
		$rows = RowRuleLinkRepository::query()
			->setSelect(['ID', 'ROLE_ID', 'PERMISSION_ID'])
			->where('VALUE', $ruleId)
			->setOrder(['ID' => 'ASC'])
			->exec()
		;

		$links = [];
		while ($row = $rows->fetch())
		{
			// the database compares the prefix without case, the dictionary does not
			$permissionId = (string)$row['PERMISSION_ID'];
			if (PermissionDictionary::isTableRulePermission($permissionId))
			{
				$links[(int)$row['ROLE_ID']][$permissionId][] = (int)$row['ID'];
			}
		}

		return $links;
	}

	/**
	 * @param array<int, array<string, int[]>> $cells
	 *
	 * @return array<int, array<string, int>> Number of rules by role, then by the permission of the table.
	 */
	private function countRulesOfCells(array $cells): array
	{
		$permissionIds = [];
		foreach ($cells as $cellPermissionIds)
		{
			foreach (array_keys($cellPermissionIds) as $permissionId)
			{
				$permissionIds[$permissionId] = $permissionId;
			}
		}

		$rows = PermissionTable::query()
			->registerRuntimeField(new ExpressionField('CNT', 'COUNT(*)'))
			->setSelect(['ROLE_ID', 'PERMISSION_ID', 'CNT'])
			->whereIn('ROLE_ID', array_keys($cells))
			->whereIn('PERMISSION_ID', array_values($permissionIds))
			->setGroup(['ROLE_ID', 'PERMISSION_ID'])
			->exec()
		;

		$counts = [];
		while ($row = $rows->fetch())
		{
			$counts[(int)$row['ROLE_ID']][(string)$row['PERMISSION_ID']] = (int)$row['CNT'];
		}

		return $counts;
	}

	/**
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
