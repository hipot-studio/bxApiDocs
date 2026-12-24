<?php

namespace Bitrix\BIConnector\Public\Command\TableLink;

use Bitrix\BIConnector\Access\Table\PermissionCacheResetNotifier;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkService;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

/**
 * Replaces the link of a table. Access is checked by the caller.
 */
class UpdateTableLinkCommand extends AbstractCommand
{
	/**
	 * @param string $tableCode Table whose link is replaced.
	 * @param array $fields tableCode, fieldCode, parentTableCode, parentFieldCode.
	 * @param int $userId Editor of the link.
	 */
	public function __construct(
		public readonly string $tableCode,
		public readonly array $fields,
		public readonly int $userId,
		private readonly ?TableLinkService $service = null,
	)
	{
	}

	protected function execute(): Result
	{
		$service = $this->service ?? new TableLinkService();
		$result = $service->update($this->tableCode, TableLinkService::buildLink($this->fields), $this->userId);
		if (!$result->isSuccess())
		{
			return $result;
		}

		// A changed link changes the rows of its table for every role.
		PermissionCacheResetNotifier::notifyChanged();

		return (new Result())->setData(['link' => $result->getData()['link']->toArray()]);
	}
}
