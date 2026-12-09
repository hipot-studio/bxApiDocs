<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Event\Workflow;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunFault;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunSnapshot;
use Bitrix\Main\Event;

/**
 * Sent once per run, at the moment of its first unhandled error.
 */
final class WorkflowRunFaultedEvent extends Event
{
	public const MODULE_ID = 'bizproc';
	public const TYPE = 'OnWorkflowRunFaulted';

	public const PARAMETER_RUN = 'run';
	public const PARAMETER_FAULT = 'fault';

	public function __construct(WorkflowRunSnapshot $run, WorkflowRunFault $fault)
	{
		parent::__construct(
			self::MODULE_ID,
			self::TYPE,
			[
				self::PARAMETER_RUN => $run,
				self::PARAMETER_FAULT => $fault,
			],
		);
	}

	public function getRun(): WorkflowRunSnapshot
	{
		return $this->getParameter(self::PARAMETER_RUN);
	}

	public function getFault(): WorkflowRunFault
	{
		return $this->getParameter(self::PARAMETER_FAULT);
	}
}
