<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Analytics;

use Bitrix\Bizproc\Internal\Entity\Workflow\TriggerExecutionStageWorkflow;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;

/**
 * Which runs the runtime events of the product analytics speak about: the processes of the new editor in
 * production. A debug start, a test run and an instance of the debugger go by the same template, but they
 * are a developer or an employee trying the scheme, not the automation the portal runs. Neither is the stub
 * a trigger stage checks the rules and the conditions of a node through: it has a root of the new editor, but
 * runs no process. Everything is read from the root and the workflow, so the filter costs no query.
 */
final class RunFilter
{
	/**
	 * @param \CBPActivity $root
	 * @param \CBPWorkflow|null $workflow the workflow the root runs in, null when it is not known
	 * @return bool
	 */
	public static function isReportable(\CBPActivity $root, ?\CBPWorkflow $workflow = null): bool
	{
		return
			!$workflow instanceof TriggerExecutionStageWorkflow
			&& $workflow?->isDebug() !== true
			&& $root->getType() === NodesToTemplate::ROOT_NODE_TYPE
			&& $root->getDocumentEventType() !== \CBPDocumentEventType::Debug
			&& $root->getTestRunContext() === null;
	}
}
