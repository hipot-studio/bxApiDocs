<?php

namespace Bitrix\BIConnector\Public\Command\TableCell;

use Bitrix\BIConnector\Internal\Services\TableCell\CellRuleService;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

/**
 * Writes the links of the cells of roles and tables to row rules: the whole set of every cell of the changes,
 * every other cell stays as it is.
 *
 * Opens no transaction and resets no cache: it runs inside the transaction of the caller, which notifies
 * about the changed rights after its commit.
 */
class SaveCellRulesCommand extends AbstractCommand
{
	/**
	 * @param CellRuleChange[] $changes
	 * @param CellRuleService|null $service A service that has already locked the rules of the changes.
	 */
	public function __construct(
		public readonly array $changes,
		private readonly ?CellRuleService $service = null,
	)
	{
	}

	/**
	 * @return Result Data: `isChanged` - whether any row was written.
	 */
	protected function execute(): Result
	{
		return ($this->service ?? new CellRuleService())->save($this->changes);
	}
}
