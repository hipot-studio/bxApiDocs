<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Public\Feature\Workflow\RunDiagnosticsFlag;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Option;

/**
 * Whether a journal record of the node progress of a `TYPE=Nodes` run is kept regardless of `log_skip_types`:
 * the diagnostics of a run on the scheme reads completion and skip records only. Execution records and the runs
 * of every other template stay under the log settings of the portal ({@see \CBPTrackingService::canWrite()}).
 *
 * Lives on the write path of the engine: the template of a run is resolved without loading the instance, and
 * the answers are kept for the hit.
 */
final class DiagnosticTrackingPolicy
{
	public const OPTION = 'log_nodes_progress';

	private const MODULE_ID = 'bizproc';
	private const TYPES = [
		\CBPTrackingType::CloseActivity,
		\CBPTrackingType::SkipActivity,
	];

	/** @var array<string, int> workflow id => template id; an unresolved one is asked again */
	private array $templateIds = [];

	/** @var array<int, bool> template id => whether it is a template of the new editor */
	private array $nodesTemplates = [];

	public function allows(int $type, string $workflowId, ?\CBPRuntime $runtime): bool
	{
		if (!in_array($type, self::TYPES, true) || $workflowId === '')
		{
			return false;
		}

		if (!Feature::isEnabled(RunDiagnosticsFlag::class))
		{
			return false;
		}

		if (Option::get(self::MODULE_ID, self::OPTION, 'Y') === 'N')
		{
			return false;
		}

		$templateId = $this->templateIds[$workflowId] ?? $this->resolveTemplateId($workflowId, $runtime);
		if ($templateId <= 0)
		{
			return false;
		}
		$this->templateIds[$workflowId] = $templateId;

		return $this->nodesTemplates[$templateId] ??= $this->isNodesTemplate($templateId);
	}

	private function resolveTemplateId(string $workflowId, ?\CBPRuntime $runtime): int
	{
		try
		{
			// getWorkflow() of an unloaded instance restores it from the database: never on the write path.
			if ($runtime?->hasWorkflow($workflowId))
			{
				return $runtime->getWorkflow($workflowId)->getTemplateId();
			}

			$row = WorkflowStateTable::query()
				->setSelect(['WORKFLOW_TEMPLATE_ID'])
				->where('ID', $workflowId)
				->setLimit(1)
				->fetch()
			;

			return $row ? (int)$row['WORKFLOW_TEMPLATE_ID'] : 0;
		}
		catch (\Throwable)
		{
			return 0;
		}
	}

	private function isNodesTemplate(int $templateId): bool
	{
		try
		{
			$row = WorkflowTemplateTable::query()
				->setSelect(['TYPE'])
				->where('ID', $templateId)
				->setLimit(1)
				->fetch()
			;

			return $row && $row['TYPE'] === WorkflowTemplateType::Nodes->value;
		}
		catch (\Throwable)
		{
			return false;
		}
	}
}
