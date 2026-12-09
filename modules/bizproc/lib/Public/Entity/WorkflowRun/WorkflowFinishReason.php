<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\WorkflowRun;

/**
 * Why a run of a workflow ended, as the event OnWorkflowRunFinished tells it.
 */
enum WorkflowFinishReason: string
{
	case Manual = 'manual';
	case TerminateNode = 'terminate_node';
	case DocumentDeleted = 'document_deleted';
	case Publication = 'publication';
	case Error = 'error';
	case System = 'system';
	case Completed = 'completed';
}
