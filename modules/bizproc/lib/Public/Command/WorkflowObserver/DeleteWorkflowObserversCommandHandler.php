<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\WorkflowObserver;

use Bitrix\Bizproc\Internal\Service\WorkflowObserver\WorkflowObserverService;

final class DeleteWorkflowObserversCommandHandler
{
	public function __invoke(DeleteWorkflowObserversCommand $command): WorkflowObserversResult
	{
		return (new WorkflowObserverService())->delete(
			$command->workflowId,
			$command->codes,
			$command->userId,
			$command->asSystem,
		);
	}
}
