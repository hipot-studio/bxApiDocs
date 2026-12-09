<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\Task\ReplaceWorkflowTaskUsersCommand;

use Bitrix\Main\Result;

class ReplaceWorkflowTaskUsersCommandResult extends Result
{
	/**
	 * @param int $tasksWithWaiting running tasks of the process some person has not answered yet
	 * @param int $tasksReplaced of them, the tasks whose only waiting executor is now the employee
	 */
	public function __construct(
		public readonly int $tasksWithWaiting = 0,
		public readonly int $tasksReplaced = 0,
	)
	{
		parent::__construct();
	}

	/** Every task some person waits on is now the task of the employee alone. */
	public function isWorkflowHandled(): bool
	{
		return $this->tasksWithWaiting > 0 && $this->tasksReplaced === $this->tasksWithWaiting;
	}
}
