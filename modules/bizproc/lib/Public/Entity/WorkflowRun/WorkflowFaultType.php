<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\WorkflowRun;

/**
 * Kind of the first unhandled error of a run.
 */
enum WorkflowFaultType: string
{
	case NodeError = 'node_error';
	case StepLimit = 'step_limit';
	case Other = 'other';
}
