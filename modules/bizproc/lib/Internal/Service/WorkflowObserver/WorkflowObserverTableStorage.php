<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowObserver;

use Bitrix\Bizproc\Workflow\Entity\WorkflowObserverTable;
use Bitrix\Main\Result;

/**
 * @internal
 */
final class WorkflowObserverTableStorage implements ObserverStorage
{
	public function getUserIds(string $workflowId): array
	{
		return WorkflowObserverTable::getUserIds($workflowId);
	}

	public function addObserver(string $workflowId, int $userId, int $addedBy): Result
	{
		return WorkflowObserverTable::addObserver($workflowId, $userId, $addedBy);
	}

	public function removeObserver(string $workflowId, int $userId): Result
	{
		return WorkflowObserverTable::removeObserver($workflowId, $userId);
	}
}
