<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Event\Workflow;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunOutcome;
use Bitrix\Main\Event;

/**
 * Sent once when a run is completed or terminated, with the reason and who stopped it.
 */
final class WorkflowRunFinishedEvent extends Event
{
	public const MODULE_ID = 'bizproc';
	public const TYPE = 'OnWorkflowRunFinished';

	public const PARAMETER_OUTCOME = 'outcome';

	public function __construct(WorkflowRunOutcome $outcome)
	{
		parent::__construct(
			self::MODULE_ID,
			self::TYPE,
			[
				self::PARAMETER_OUTCOME => $outcome,
			],
		);
	}

	public function getOutcome(): WorkflowRunOutcome
	{
		return $this->getParameter(self::PARAMETER_OUTCOME);
	}
}
