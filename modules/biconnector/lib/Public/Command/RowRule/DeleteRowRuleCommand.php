<?php

namespace Bitrix\BIConnector\Public\Command\RowRule;

use Bitrix\BIConnector\Internal\Services\RowRule\RowRuleService;
use Bitrix\BIConnector\Public\Provider\RowRule\RowRuleProvider;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

/**
 * Deletes a row rule with the links of the cells of roles to it.
 *
 * A used rule is deleted only by those who set up the rights on tables and after they confirm it: without the token
 * the answer is ROW_RULE_CONFIRM_REQUIRED with the cells that lose the rule and the token to send back.
 */
class DeleteRowRuleCommand extends AbstractCommand
{
	/**
	 * @param int $id
	 * @param int $userId The user who deletes.
	 * @param string|null $confirmToken Token of ROW_RULE_CONFIRM_REQUIRED.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $userId = 0,
		public readonly ?string $confirmToken = null,
	)
	{
	}

	/**
	 * @return Result Data: `id` of the deleted rule.
	 */
	protected function execute(): Result
	{
		return (new RowRuleService())->delete(
			$this->id,
			RowRuleProvider::canEditTableRights($this->userId),
			$this->confirmToken,
		);
	}
}
