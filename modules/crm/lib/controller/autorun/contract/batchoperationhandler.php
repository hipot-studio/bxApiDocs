<?php

namespace Bitrix\Crm\Controller\Autorun\Contract;

use Bitrix\Crm\Controller\Autorun\Dto\PreparedData;
use Bitrix\Crm\Item;
use Bitrix\Main\Result;

interface BatchOperationHandler extends OperationHandler
{
	/** @param Item[] $items
	 * @return array<int, Result> Results keyed by entity ID.
	 */
	public function processBatch(array $items, PreparedData $data): array;
}
