<?php

namespace Bitrix\BIConnector\Internal\Services\RowRule;

/**
 * A cell of a role and a table that refers to a row rule.
 */
final class RowRulePlace
{
	/**
	 * @param int $roleId
	 * @param string $tableCode
	 * @param bool $isLast Whether the rule is the only one of the cell: without it the role sees every row.
	 * @param int[] $linkIds Ids of the rows of the cell that refer to the rule.
	 */
	public function __construct(
		public readonly int $roleId,
		public readonly string $tableCode,
		public readonly bool $isLast,
		public readonly array $linkIds = [],
	)
	{
	}
}
