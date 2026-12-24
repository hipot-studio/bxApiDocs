<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

use Bitrix\Bizproc\Internal\Entity\Workflow\RunFaultHolder;
use Bitrix\Bizproc\Internal\Model\ProcessControl\ProcessControlGuardTable;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

/**
 * The marker against loops: a run of a process control handler and every run it starts, at any depth, are
 * heard by no process control node.
 *
 * A handler is told by its root: the node it was started from is a process control trigger, nothing to forge.
 * A descendant carries the id of the handler at the start of its chain in the mark of its root, see
 * {@see LoopGuardHolder}: neither a setting of a node nor a parameter of a template reaches it, so a template
 * declaring a parameter {@see \CBPDocument::PARAM_PROCESS_CONTROL_GUARD} stays in the chain.
 *
 * The parameter of that name is the format of the runs stored before the mark and of a root that keeps no mark:
 * it is read only while the mark holds no decision, and a template declaring it is not trusted then, the way
 * {@see \CBPDocument::PARAM_AUTOMATION_INITIATOR} is not.
 *
 * The root is the source for a loaded run. For the batch checks the marker of a stored run of the new designer
 * is copied into {@see ProcessControlGuardTable} by the persister: a row lives as long as the instance of its
 * run, a debug or a test run and a run without the marker have none.
 */
class LoopGuard
{
	public function isGuarded(\CBPActivity $root): bool
	{
		return $this->getOriginWorkflowId($root) !== null;
	}

	/**
	 * @return string|null the handler run at the start of the chain, null for a run outside any chain
	 */
	public function getOriginWorkflowId(\CBPActivity $root): ?string
	{
		if ($this->isStartedByProcessControlTrigger($root))
		{
			return (string)$root->getWorkflowInstanceId();
		}

		$mark = $root instanceof LoopGuardHolder ? $root->getLoopGuardMark() : null;
		if ($mark !== null)
		{
			return $mark !== '' ? $mark : null;
		}

		if ($root->getPropertyType(\CBPDocument::PARAM_PROCESS_CONTROL_GUARD) !== null)
		{
			return null;
		}

		$origin = $root->getRawPropertyValue(\CBPDocument::PARAM_PROCESS_CONTROL_GUARD);

		return is_string($origin) && $origin !== '' ? $origin : null;
	}

	/**
	 * The origin the marker row of the run is stored with; no query. Null for a run that gets no row: outside
	 * the new designer, a debug or a test run, a run without the marker. The raw properties are read, so the
	 * root is asked before the save of the run pulls them out.
	 */
	public function getStoredOriginWorkflowId(\CBPActivity $root): ?string
	{
		if (
			!$root instanceof RunFaultHolder
			|| $root->workflow?->isDebug()
			|| $root->getDocumentEventType() === \CBPDocumentEventType::Debug
			|| $root->getTestRunContext() !== null
		)
		{
			return null;
		}

		return $this->getOriginWorkflowId($root);
	}

	/**
	 * Stores the marker of a run whose instance is being created; a row already there stays.
	 */
	public function storeMarker(string $workflowId, string $originWorkflowId): void
	{
		ProcessControlGuardTable::addInsertIgnore([
			'WORKFLOW_ID' => $workflowId,
			'ORIGIN_WORKFLOW_ID' => $originWorkflowId,
		]);
	}

	public function dropMarker(string $workflowId): void
	{
		ProcessControlGuardTable::delete($workflowId);
	}

	/**
	 * The guarded runs of a batch, by one query to the marker rows: neither the instance nor the root is read.
	 * A run without a row is not guarded - a run without a stored instance, a debug or a test run included.
	 *
	 * @param list<string> $workflowIds
	 * @return list<string> the guarded ones, in the order of the input, each once
	 */
	public function filterGuardedRuns(array $workflowIds): array
	{
		$workflowIds = $this->normalizeIds($workflowIds);
		if ($workflowIds === [])
		{
			return [];
		}

		$rows
			= ProcessControlGuardTable::query()
				->setSelect(['WORKFLOW_ID'])
				->whereIn('WORKFLOW_ID', $workflowIds)
				->exec()
		;

		$guarded = [];
		while ($row = $rows->fetch())
		{
			$guarded[(string)$row['WORKFLOW_ID']] = true;
		}

		return array_values(array_filter(
			$workflowIds,
			static fn(string $workflowId): bool => isset($guarded[$workflowId]),
		));
	}

	/**
	 * The runs of the batch no event of theirs is dispatched for, with the reason, by one query to the stored
	 * instances: a test run or a debug first, then the marker against loops. A run without a stored instance
	 * is not in the answer.
	 *
	 * @param list<string> $workflowIds
	 * @return array<string, string> run id => {@see ProcessControlTrigger::EXCLUSION_DEBUG} or
	 *     {@see ProcessControlTrigger::REFUSAL_LOOP_PROTECTION}, in the order of the input
	 */
	public function findExcludedRuns(array $workflowIds): array
	{
		$workflowIds = $this->normalizeIds($workflowIds);
		if ($workflowIds === [])
		{
			return [];
		}

		$rows
			= WorkflowInstanceTable::query()
				->registerRuntimeField(
					(new Reference(
						'PROCESS_CONTROL_GUARD',
						ProcessControlGuardTable::class,
						Join::on('this.ID', 'ref.WORKFLOW_ID'),
					))->configureJoinType(Join::TYPE_LEFT)
				)
				->setSelect(['ID', 'STARTED_EVENT_TYPE', 'GUARDED_WORKFLOW_ID' => 'PROCESS_CONTROL_GUARD.WORKFLOW_ID'])
				->whereIn('ID', $workflowIds)
				->exec()
		;

		$excluded = [];
		while ($row = $rows->fetch())
		{
			$workflowId = (string)$row['ID'];
			if ((int)$row['STARTED_EVENT_TYPE'] === \CBPDocumentEventType::Debug)
			{
				$excluded[$workflowId] = ProcessControlTrigger::EXCLUSION_DEBUG;
			}
			elseif ((string)($row['GUARDED_WORKFLOW_ID'] ?? '') !== '')
			{
				$excluded[$workflowId] = ProcessControlTrigger::REFUSAL_LOOP_PROTECTION;
			}
		}

		$ordered = [];
		foreach ($workflowIds as $workflowId)
		{
			if (isset($excluded[$workflowId]))
			{
				$ordered[$workflowId] = $excluded[$workflowId];
			}
		}

		return $ordered;
	}

	private function isStartedByProcessControlTrigger(\CBPActivity $root): bool
	{
		$startNodeName = $root->getRawPropertyValue(\CBPDocument::PARAM_TRIGGER_EVENT);
		if (!is_string($startNodeName) || $startNodeName === '')
		{
			return false;
		}

		foreach ($root->collectNestedActivities() ?? [] as $activity)
		{
			if ($activity->getName() === $startNodeName)
			{
				return $activity instanceof BaseProcessControlTrigger;
			}
		}

		return false;
	}

	/**
	 * @param list<mixed> $workflowIds
	 * @return list<string>
	 */
	private function normalizeIds(array $workflowIds): array
	{
		return array_values(array_unique(array_filter(
			array_map('strval', $workflowIds),
			static fn(string $workflowId): bool => $workflowId !== '',
		)));
	}
}
