<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowRun;

use Bitrix\Bizproc\Internal\Service\ProcessControl\LoopGuard;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunSnapshot;
use Bitrix\Main\Type\DateTime;

/**
 * The snapshot of a loaded run, from memory only. The raw properties of the root it reads are pulled out of the
 * root by the save of the run, so a snapshot is taken before that save.
 */
class RunSnapshotFactory
{
	public function __construct(
		private readonly LoopGuard $loopGuard = new LoopGuard(),
	)
	{
	}

	public function fromWorkflow(\CBPWorkflow $workflow): WorkflowRunSnapshot
	{
		$root = $workflow->getRootActivity();
		$loopOriginWorkflowId = $this->loopGuard->getOriginWorkflowId($root);

		return new WorkflowRunSnapshot(
			workflowId: (string)$workflow->getInstanceId(),
			templateId: $workflow->getTemplateId(),
			status: (int)$root->getWorkflowStatus(),
			complexDocumentId: (array)$workflow->getDocumentId(),
			complexDocumentType: (array)$workflow->getDocumentType(),
			startedBy: $workflow->getStartedBy(),
			occurredAt: new DateTime(),
			isDebug: $workflow->isDebug() || $root->getDocumentEventType() === \CBPDocumentEventType::Debug,
			isLoopGuarded: $loopOriginWorkflowId !== null,
			loopOriginWorkflowId: $loopOriginWorkflowId,
		);
	}
}
