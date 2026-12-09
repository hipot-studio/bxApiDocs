<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowObserver;

use Bitrix\Main\Result;

/**
 * The storage of the observers of a process as the observers API writes it; taken from the service locator
 * by {@see self::SERVICE_ID}.
 *
 * @internal
 */
interface ObserverStorage
{
	public const SERVICE_ID = 'bizproc.workflow.observer.storage';

	/**
	 * @return list<int>
	 */
	public function getUserIds(string $workflowId): array;

	public function addObserver(string $workflowId, int $userId, int $addedBy): Result;

	public function removeObserver(string $workflowId, int $userId): Result;
}
