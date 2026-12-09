<?php

namespace Bitrix\Bizproc\Public\Command\WorkflowState\ClearStaleWorkflowCommand;

use Bitrix\Bizproc\Internal\Service\WorkflowState\OrphanTaskCleaner;
use Bitrix\Bizproc\Public\Provider\WorkflowStateProvider;
use Bitrix\Main\Type\Date;

class ClearStaleWorkflowCommandHandler
{

	public function __construct()
	{}

	public function __invoke(ClearStaleWorkflowCommand $command): ClearStaleWorkflowHandlerResult
	{
		$afterDate = null;
		if ($command->afterDate)
		{
			$afterDate = Date::createFromTimestamp($command->afterDate);
		}

		$beforeDate = Date::createFromTimestamp(strtotime('-1 year'));
		$workflows = (new WorkflowStateProvider)->getStaleWorkflowsWithoutTasks(
			['ID', 'STARTED'],
			$beforeDate,
			$command->limit,
			$afterDate,
		);

		foreach ($workflows as $workflow)
		{
			\CBPDocument::killCompletedWorkflowWithoutTasks($workflow->getId());
		}

		$orphanTaskCleaner = new OrphanTaskCleaner();
		// the run without a position is the first of the day
		if (!$command->afterDate)
		{
			$orphanTaskCleaner->startOver();
		}

		$isStaleLimitReached = $workflows->count() === $command->limit;
		$hasMoreOrphanTasks = $orphanTaskCleaner->cleanNextWindow();

		return new ClearStaleWorkflowHandlerResult(
			$isStaleLimitReached || $hasMoreOrphanTasks,
			// a finished walk of the stale workflows is not repeated while the walk of the tasks goes on
			$isStaleLimitReached ? $workflows->getLastCollectionItem()?->getStarted() : $beforeDate->getTimestamp(),
		);
	}
}
