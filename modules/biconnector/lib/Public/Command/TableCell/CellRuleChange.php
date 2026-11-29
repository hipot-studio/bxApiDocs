<?php

namespace Bitrix\BIConnector\Public\Command\TableCell;

/**
 * Links of a cell of a role and a table to row rules: the whole set of the cell.
 */
final readonly class CellRuleChange
{
	/**
	 * @param int $roleId
	 * @param string $tableCode
	 * @param int[] $ruleIds Identifiers of the rules, ascending; empty - the cell has no rules.
	 */
	public function __construct(
		public int $roleId,
		public string $tableCode,
		public array $ruleIds,
	)
	{
	}
}
