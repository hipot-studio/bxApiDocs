<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\Task\ReplaceWorkflowTaskUsersCommand;

use Bitrix\Main\Command\AbstractCommand;

/**
 * Hands the running tasks of one process over to one employee: in every task that may be handed over, every
 * executor who has not answered gives way to the employee. Unlike a delegation it neither looks at the type of
 * the delegation of a task nor at the subordination of the employee.
 *
 * The command checks no rights of its own - see $authorizedByCaller - and does not check the employee either:
 * whether he may get the tasks is decided by the caller.
 */
class ReplaceWorkflowTaskUsersCommand extends AbstractCommand
{
	/**
	 * @param int $initiatorUserId who hands the tasks over: the author of the record of the journal and the
	 *     sender of the notification of the employee
	 * @param bool $authorizedByCaller the caller states that it has authorized the operation. A required
	 *     argument, and documentation of the contract by type rather than a guard - as at TerminateWorkflowCommand.
	 */
	public function __construct(
		public readonly string $workflowId,
		public readonly int $toUserId,
		public readonly int $initiatorUserId,
		public readonly bool $authorizedByCaller,
	)
	{
	}

	protected function execute(): ReplaceWorkflowTaskUsersCommandResult
	{
		return (new ReplaceWorkflowTaskUsersCommandHandler())($this);
	}
}
