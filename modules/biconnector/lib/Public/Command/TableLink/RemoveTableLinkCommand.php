<?php

namespace Bitrix\BIConnector\Public\Command\TableLink;

use Bitrix\BIConnector\Access\Table\PermissionCacheResetNotifier;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkService;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

/**
 * Removes the link of a table; a table without a link is not an error. Access is checked by the caller.
 */
class RemoveTableLinkCommand extends AbstractCommand
{
	public function __construct(
		public readonly string $tableCode,
		private readonly ?TableLinkService $service = null,
	)
	{
	}

	/**
	 * @return Result Data: ['removed' => bool].
	 */
	protected function execute(): Result
	{
		$result = ($this->service ?? new TableLinkService())->remove($this->tableCode);
		// Only a link that existed changed the rows of its table.
		if ($result->isSuccess() && ($result->getData()['removed'] ?? false) === true)
		{
			PermissionCacheResetNotifier::notifyChanged();
		}

		return $result;
	}
}
