<?php

namespace Bitrix\Crm\Controller\Autorun\Contract;

use Bitrix\Crm\Controller\Autorun\Dto\PreparedData;
use Bitrix\Crm\Controller\Autorun\Dto\Progress;

interface IncrementalPreparationHandler extends OperationHandler
{
	/** Count one bounded slice and return whether preparation is complete. */
	public function countStep(PreparedData $data, Progress $progress): bool;
}
