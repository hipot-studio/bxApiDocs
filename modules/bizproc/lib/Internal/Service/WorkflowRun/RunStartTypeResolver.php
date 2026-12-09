<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowRun;

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunStartType;

/**
 * The type of the start of a run, the first match from the top: a child of another run, a manual start
 * marked with a surface ({@see \Bitrix\Bizproc\Starter\Enum\ManualStartSurface}), otherwise an event.
 * The event type of the document is not read: a manual event type without a surface is an event.
 */
class RunStartTypeResolver
{
	/**
	 * @param array $workflowParameters the parameters of the created run
	 * @param ?array $parentWorkflow the parent of the run as {@see \CBPRuntime::createWorkflow} takes it
	 */
	public function resolve(array $workflowParameters, ?array $parentWorkflow): WorkflowRunStartType
	{
		if ($this->resolveParentWorkflowId($parentWorkflow) !== null)
		{
			return WorkflowRunStartType::Child;
		}

		$surface = $workflowParameters[\CBPDocument::PARAM_MANUAL_START_SURFACE] ?? null;
		if (is_string($surface) && trim($surface) !== '')
		{
			return WorkflowRunStartType::Manual;
		}

		return WorkflowRunStartType::Event;
	}

	/**
	 * @param ?array $parentWorkflow the parent of the run as {@see \CBPRuntime::createWorkflow} takes it
	 * @return ?string the id of the parent run, null for a run that is not a child
	 */
	public function resolveParentWorkflowId(?array $parentWorkflow): ?string
	{
		$workflowId = $parentWorkflow['workflowId'] ?? null;
		if (is_int($workflowId))
		{
			$workflowId = (string)$workflowId;
		}

		return is_string($workflowId) && $workflowId !== '' ? $workflowId : null;
	}
}
