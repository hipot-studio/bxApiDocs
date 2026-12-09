<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\WorkflowObserver;

use Bitrix\Bizproc\Internal\Service\WorkflowObserver\WorkflowObserverService;

final class AddWorkflowObserversCommandHandler
{
	public function __invoke(AddWorkflowObserversCommand $command): WorkflowObserversResult
	{
		return (new WorkflowObserverService())->add(
			$command->workflowId,
			$command->codes,
			$command->userId,
			$command->asSystem,
		);
	}
}
