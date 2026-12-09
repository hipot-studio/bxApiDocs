<?php

namespace Bitrix\Bizproc\Internal\Entity\Workflow;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowStopCause;

class TriggerExecutionStageWorkflow extends \CBPWorkflow
{
	public function __construct(\CBPRuntime $runtime)
	{
		$this->runtime = $runtime;
	}

	public function getInstanceId(): string
	{
		return '';
	}

	public function start(): void {}

	public function resume(): void {}

	public function terminate(?\Exception $e = null, $stateTitle = '', ?WorkflowStopCause $cause = null): void {}
}