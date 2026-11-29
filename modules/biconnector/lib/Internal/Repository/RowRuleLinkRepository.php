<?php

namespace Bitrix\BIConnector\Internal\Repository;

use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Permission\PermissionTable;
use Bitrix\Main\ORM\Query\Query;

/**
 * Reads the links of the cells of roles to row rules: the TR<code> rows of the permission table, one row per role,
 * table and rule, with the id of the rule as the value. The links are written by the service of the cell rules only.
 */
final class RowRuleLinkRepository
{
	/**
	 * The rows of the links: TR<code> permissions, the index on PERMISSION_ID serves the prefix.
	 */
	public static function query(): Query
	{
		return PermissionTable::query()
			->whereLike('PERMISSION_ID', PermissionDictionary::getTableRulePermissionId('') . '%')
		;
	}

	/**
	 * Whether any role links a rule to the table, whoever holds the role and whatever the rule is.
	 *
	 * @param string $tableCode
	 *
	 * @return bool
	 */
	public static function existsForTable(string $tableCode): bool
	{
		if ($tableCode === '')
		{
			return false;
		}

		$row = PermissionTable::query()
			->setSelect(['ID'])
			->where('PERMISSION_ID', PermissionDictionary::getTableRulePermissionId($tableCode))
			->setLimit(1)
			->fetch()
		;

		return $row !== false;
	}

	/**
	 * @return string Subquery of the ids of every used rule, for a filter by `ID`.
	 */
	public static function getUsedRuleIdsSql(): string
	{
		return self::query()->setSelect(['VALUE'])->getQuery();
	}
}
