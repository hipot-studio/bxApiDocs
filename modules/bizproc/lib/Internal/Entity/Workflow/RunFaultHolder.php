<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Workflow;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunFault;

/**
 * The root activity of a run that keeps the first unhandled error of the run. The record lives in the stored tree
 * of the run, so it survives hits, pauses and the queue, and its presence means the error was already signalled.
 */
interface RunFaultHolder
{
	public function getRunFault(): ?WorkflowRunFault;

	/**
	 * @return bool true when the fault became the record, false when the run already had one
	 */
	public function markRunFault(WorkflowRunFault $fault): bool;
}
