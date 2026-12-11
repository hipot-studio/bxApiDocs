<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

/**
 * Names of the named locks used by duplicate search: queue and lifecycle locks serialize
 * enqueue decisions and type storage changes; pass locks serialize one run's storage work.
 */
final class RunLock
{
	public function buildQueueLockName(int $userId, int $entityTypeId): string
	{
		return 'crm_dup_search_queue_' . $userId . '_' . $entityTypeId;
	}

	public function buildPassLockName(int $runId): string
	{
		return 'crm_dup_search_run_' . $runId;
	}

	public function buildTypeStorageLockName(int $typeId): string
	{
		return 'crm_dup_search_type_' . $typeId;
	}

	public function buildExclusionLockName(int $typeId): string
	{
		return 'crm_dup_search_exclusion_' . $typeId;
	}
}

