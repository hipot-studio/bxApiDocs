<?php

namespace Bitrix\BIConnector\Public\Command\TableLink;

use Bitrix\BIConnector\Access\Table\PermissionCacheResetNotifier;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkService;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

/**
 * Creates the link of a table to its parent. Access is checked by the caller.
 */
class AddTableLinkCommand extends AbstractCommand
{
	/**
	 * @param array $fields tableCode, fieldCode, parentTableCode, parentFieldCode.
	 * @param int $userId Author of the link.
	 */
	public function __construct(
		public readonly array $fields,
		public readonly int $userId,
		private readonly ?TableLinkService $service = null,
	)
	{
	}

	protected function execute(): Result
	{
		$service = $this->service ?? new TableLinkService();
		$result = $service->add(TableLinkService::buildLink($this->fields), $this->userId);
		if (!$result->isSuccess())
		{
			return $result;
		}

		// A new link narrows the rows of its table for every role.
		PermissionCacheResetNotifier::notifyChanged();

		return (new Result())->setData(['link' => $result->getData()['link']->toArray()]);
	}
}
