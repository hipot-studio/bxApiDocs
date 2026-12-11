<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\CheckList;

use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Update\Config\UpdateConfig;
use Bitrix\Tasks\V2\Internal\Service\UpdateTaskService;

class SetAutonumberingCommandHandler
{
	public function __construct(
		private readonly UpdateTaskService $updateTaskService,
	)
	{
	}

	public function __invoke(SetAutonumberingCommand $command): Task
	{
		return $this->updateTaskService->update(
			new Task(id: $command->taskId, checklistAutonumbering: $command->enabled),
			new UpdateConfig(userId: $command->userId, useConsistency: $command->useConsistency),
		);
	}
}
