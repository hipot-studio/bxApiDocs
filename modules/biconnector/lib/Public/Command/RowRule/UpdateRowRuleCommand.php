<?php

namespace Bitrix\BIConnector\Public\Command\RowRule;

use Bitrix\BIConnector\Internal\Services\RowRule\RowRuleService;
use Bitrix\BIConnector\Public\Provider\RowRule\RowRuleProvider;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

/**
 * Replaces a row rule whole. The author stays, the user becomes the last editor.
 *
 * A rule used in the cells of roles is changed only by those who set up the rights on tables and after
 * they confirm it: without the token the answer is ROW_RULE_CONFIRM_REQUIRED with the token to send back.
 */
class UpdateRowRuleCommand extends AbstractCommand
{
	/**
	 * @param int $id
	 * @param array $fields The whole rule, as in `add`.
	 * @param int $userId Author of the change.
	 * @param string|null $confirmToken Token of ROW_RULE_CONFIRM_REQUIRED.
	 */
	public function __construct(
		public readonly int $id,
		public readonly array $fields,
		public readonly int $userId,
		public readonly ?string $confirmToken = null,
	)
	{
	}

	protected function execute(): Result
	{
		$service = new RowRuleService();
		$result = $service->update(
			$this->id,
			$this->fields,
			$this->userId,
			RowRuleProvider::canEditTableRights($this->userId),
			$this->confirmToken,
		);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$models = $service->present([$result->getData()['rule']]);
		[$model] = (new RowRuleProvider($service))->markReadOnly($models, $this->userId);

		return (new Result())->setData(['rule' => $model]);
	}
}
