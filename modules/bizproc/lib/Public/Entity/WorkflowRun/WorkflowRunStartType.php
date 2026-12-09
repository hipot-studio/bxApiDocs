<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\WorkflowRun;

/**
 * How a run of a workflow was started: manually by an employee, by an event or a schedule, or as a child
 * of another run.
 */
enum WorkflowRunStartType: string
{
	case Manual = 'manual';
	case Event = 'event';
	case Child = 'child';
}
