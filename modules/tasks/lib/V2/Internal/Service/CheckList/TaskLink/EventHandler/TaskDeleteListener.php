<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\EventHandler;

use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\ItemLinkChangeBuffer;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\TaskLinkFeature;
use Throwable;

/**
 * A derived task that dies takes its link with it and frees the item for a new one.
 *
 * The delete event is dispatched on any deletion going through the pipeline, the move to the recycle bin
 * included, and the final purge from the bin dispatches nothing at all. For a derived task that is enough: the
 * link is released already on the move, so the purge has nothing left to find. The row is deleted physically,
 * which is why restoring the task from the bin does not bring the link back.
 *
 * Links of a source task are none of this handler's business: a source task moved to the bin keeps them.
 */
class TaskDeleteListener
{
	public static function onTaskDelete(int $taskId, array $params): void
	{
		try
		{
			if ($taskId <= 0 || !TaskLinkFeature::wasEverUsed())
			{
				return;
			}

			$repository = Container::getInstance()->getCheckListTaskLinkRepository();

			$link = $repository->getByTaskId($taskId);
			if ($link === null)
			{
				return;
			}

			// the address of the mark has to be taken while the row is still there
			$sourceTaskId = (int)$link->sourceTaskId;
			$itemId = (int)$link->itemId;

			$repository->deleteByTaskIds([$taskId]);

			Container::getInstance()->get(ItemLinkChangeBuffer::class)->markChanged($sourceTaskId, $itemId);
		}
		catch (Throwable $exception)
		{
			LogFacade::logThrowable($exception);
		}
	}
}
