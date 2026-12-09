<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\WorkflowObserver;

use Bitrix\Bizproc\Internal\Service\WorkflowObserver\WorkflowObserverService;

final class SetWorkflowObserversCommandHandler
{
	public function __invoke(SetWorkflowObserversCommand $command): WorkflowObserversResult
	{
		return (new WorkflowObserverService())->set(
			$command->workflowId,
			$command->codes,
			$command->userId,
			$command->asSystem,
		);
	}
}
