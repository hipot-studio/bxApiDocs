<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\ProcessControl;

/**
 * Every kind of event the process control nodes react to. The whole set is declared at once,
 * the nodes of it add their catalog rows without changing the enum.
 */
enum ProcessControlEventKind: string
{
	case RunFaulted = 'run_faulted';
	case RunFinished = 'run_finished';
	case RunStarted = 'run_started';
	case TemplatePublished = 'template_published';
	case RunStalled = 'run_stalled';
	case RunTooLong = 'run_too_long';
	case TaskUnanswered = 'task_unanswered';
}
