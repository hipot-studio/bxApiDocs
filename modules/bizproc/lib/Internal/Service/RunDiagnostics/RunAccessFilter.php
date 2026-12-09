<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

/**
 * The runs whose journal the user may read, by the rule of the journal of a run (the component bizproc.log):
 * an administrator of the processes reads every journal, anyone else - the journal of a run whose document lets
 * the user view its processes. Taking part in a run gives no right to its journal.
 */
final class RunAccessFilter
{
	/**
	 * @param array<string, ?array> $documentIdsByWorkflowId workflow id => the document id of the run
	 * @return list<string> the workflow ids the user may view, in the order given
	 */
	public function filterViewable(array $documentIdsByWorkflowId, int $userId): array
	{
		$workflowIds = array_map('strval', array_keys($documentIdsByWorkflowId));
		if (!$workflowIds || $userId <= 0)
		{
			return [];
		}

		if ((new \CBPWorkflowTemplateUser($userId))->isAdmin())
		{
			return $workflowIds;
		}

		$viewable = [];
		foreach ($workflowIds as $workflowId)
		{
			$documentId = $documentIdsByWorkflowId[$workflowId];
			if (
				is_array($documentId)
				&& $documentId
				&& \CBPDocument::canUserOperateDocument(
					\CBPCanUserOperateOperation::ViewWorkflow,
					$userId,
					$documentId,
					['WorkflowId' => $workflowId],
				)
			)
			{
				$viewable[] = $workflowId;
			}
		}

		return $viewable;
	}
}
