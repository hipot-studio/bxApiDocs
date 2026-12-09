<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowRun;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowFinishReason;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunFault;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowStopCause;

/**
 * Why a run ended, the first match from the top: an explicit stop, an error, the system, the ordinary end.
 */
class FinishReasonResolver
{
	/**
	 * @param int $status a status of \CBPWorkflowStatus the run ended with
	 * @param bool $byException the run was terminated by an exception
	 * @param ?WorkflowRunFault $firstFault the first unhandled error of the run, if it had one
	 */
	public function resolve(
		int $status,
		?WorkflowStopCause $cause,
		bool $byException,
		?WorkflowRunFault $firstFault,
	): WorkflowFinishReason
	{
		if ($cause !== null && $cause->reason !== WorkflowFinishReason::System)
		{
			return $cause->reason;
		}

		if ($byException || $firstFault !== null)
		{
			return WorkflowFinishReason::Error;
		}

		if ($cause !== null || $status === \CBPWorkflowStatus::Terminated)
		{
			return WorkflowFinishReason::System;
		}

		return WorkflowFinishReason::Completed;
	}
}
