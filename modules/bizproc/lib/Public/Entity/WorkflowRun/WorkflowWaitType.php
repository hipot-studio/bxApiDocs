<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\WorkflowRun;

/**
 * What an idle run waits for, by the priority «задание» > «таймер» > «внешнее событие»; «нет» - nothing resumes it.
 */
enum WorkflowWaitType: string
{
	case None = 'none';
	case Task = 'task';
	case Timer = 'timer';
	case ExternalEvent = 'external_event';
}
