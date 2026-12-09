<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\EventHandler\Task\OnTaskRestored;

use Bitrix\Tasks\V2\Internal\Event\Task\OnTaskRestoredEvent;
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\Service\ExpiredSoonTriggerScheduleService;
use Bitrix\Tasks\V2\Internal\Logger;

/**
 * A task comes back from the recycle bin with the deadline it went in with, and without the moments it was
 * waiting for: the move to the bin goes through the deletion of a task and takes them away. The restore is
 * the one place they can be given back - it changes neither the deadline nor the status, so the handler of
 * an update never hears about it.
 *
 * A sync and not a fill: rows left from before the bin, if any survived, are replaced instead of doubled.
 */
class RebuildExpiredSoonTriggerSchedule
{
	public function __construct(
		private readonly ExpiredSoonTriggerScheduleService $service,
		private readonly Logger $logger,
	)
	{
	}

	public function __invoke(OnTaskRestoredEvent $event): void
	{
		$taskId = $event->task->getId();
		if ($taskId === null)
		{
			return;
		}

		try
		{
			$this->service->syncByTask($taskId);
		}
		catch (\Throwable $e)
		{
			$this->logger->logError($e);
		}
	}
}
