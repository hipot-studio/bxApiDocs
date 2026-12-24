<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

use Bitrix\Bizproc\Debugger\Session\Entity\DebuggerSessionWorkflowContextTable;
use Bitrix\Bizproc\Service\Entity\TrackingTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Main\Type\DateTime;

/**
 * The state of one production run of a template the user may see. Test runs of the designer and debug runs are left
 * out. The status is the one of the process: running - the instance is alive, stopped - the state is Terminated,
 * failed - the run is over and its journal holds a fault of an activity ({@see \CBPTrackingType::FaultActivity}; a
 * mere error record does not count), completed - otherwise. A failed run whose journal was off (a cloud portal without
 * the journal of the template) is completed.
 */
final class RunStateReader
{
	public const STATUS_RUNNING = 'running';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_STOPPED = 'stopped';
	public const STATUS_FAILED = 'failed';

	private const STATE_TERMINATED = 'Terminated';
	private const STATE_FIELDS = [
		'ID',
		'MODULE_ID',
		'ENTITY',
		'DOCUMENT_ID',
		'STARTED',
		'STARTED_BY',
		'STATE',
		'STATE_TITLE',
	];

	public function __construct(private readonly RunAccessFilter $accessFilter = new RunAccessFilter())
	{
	}

	/**
	 * One production run of the template, if the user may see it.
	 *
	 * @return array{
	 *     workflowId: string,
	 *     startedAt: int,
	 *     startedBy: ?int,
	 *     documentId: array,
	 *     status: string,
	 *     statusTitle: ?string,
	 * }|null null - no such run of the template or it is hidden
	 */
	public function readRun(int $templateId, string $workflowId, int $userId): ?array
	{
		if ($templateId <= 0 || $workflowId === '' || $userId <= 0)
		{
			return null;
		}

		$row = WorkflowStateTable::query()
			->setSelect(self::STATE_FIELDS)
			->where('ID', $workflowId)
			->where('WORKFLOW_TEMPLATE_ID', $templateId)
			->whereNotNull('STARTED')
			->setLimit(1)
			->fetch()
		;
		if (!$row)
		{
			return null;
		}

		return $this->filterVisible([$row], $userId)[(string)$row['ID']] ?? null;
	}

	/**
	 * @return array<string, array> workflow id => item, for the production runs of the rows the user may see
	 */
	private function filterVisible(array $rows, int $userId): array
	{
		$workflowIds = array_map(static fn(array $row): string => (string)$row['ID'], $rows);
		$liveEventTypes = $this->readLiveEventTypes($workflowIds);
		$testRuns = $this->readTestRuns($workflowIds);

		$documents = [];
		foreach ($rows as $row)
		{
			$workflowId = (string)$row['ID'];
			$isDebug = ($liveEventTypes[$workflowId] ?? null) === \CBPDocumentEventType::Debug;
			if ($isDebug || isset($testRuns[$workflowId]))
			{
				continue;
			}

			$documents[$workflowId] = $this->documentIdOf($row);
		}

		$allowed = array_flip($documents ? $this->accessFilter->filterViewable($documents, $userId) : []);

		$finished = [];
		foreach ($rows as $row)
		{
			$workflowId = (string)$row['ID'];
			if (
				isset($allowed[$workflowId])
				&& !array_key_exists($workflowId, $liveEventTypes)
				&& $row['STATE'] !== self::STATE_TERMINATED
			)
			{
				$finished[] = $workflowId;
			}
		}
		$faulted = $this->readFaultedRuns($finished);

		$visible = [];
		foreach ($rows as $row)
		{
			$workflowId = (string)$row['ID'];
			if (!isset($allowed[$workflowId]))
			{
				continue;
			}

			$isRunning = array_key_exists($workflowId, $liveEventTypes);
			$isStopped = !$isRunning && $row['STATE'] === self::STATE_TERMINATED;
			$visible[$workflowId] = [
				'workflowId' => $workflowId,
				'startedAt' => $this->timestampOf($row['STARTED']),
				'startedBy' => (int)$row['STARTED_BY'] > 0 ? (int)$row['STARTED_BY'] : null,
				'documentId' => $documents[$workflowId] ?? [],
				'status' => match (true)
				{
					$isRunning => self::STATUS_RUNNING,
					$isStopped => self::STATUS_STOPPED,
					isset($faulted[$workflowId]) => self::STATUS_FAILED,
					default => self::STATUS_COMPLETED,
				},
				'statusTitle' => $isStopped ? (string)$row['STATE_TITLE'] : null,
			];
		}

		return $visible;
	}

	/**
	 * @return array<string, int> workflow id => the event type the live run was started with
	 */
	private function readLiveEventTypes(array $workflowIds): array
	{
		$rows = WorkflowInstanceTable::query()
			->setSelect(['ID', 'STARTED_EVENT_TYPE'])
			->whereIn('ID', $workflowIds)
			->fetchAll()
		;

		$types = [];
		foreach ($rows as $row)
		{
			$types[(string)$row['ID']] = (int)$row['STARTED_EVENT_TYPE'];
		}

		return $types;
	}

	/**
	 * @return array<string, true> runs started from a debug session or as a test run of the designer
	 */
	private function readTestRuns(array $workflowIds): array
	{
		$rows = DebuggerSessionWorkflowContextTable::query()
			->setSelect(['WORKFLOW_ID'])
			->whereIn('WORKFLOW_ID', $workflowIds)
			->fetchAll()
		;

		return array_fill_keys(array_map(static fn(array $row): string => (string)$row['WORKFLOW_ID'], $rows), true);
	}

	/**
	 * By the index (WORKFLOW_ID, TYPE) alone, without reading the journal of the runs.
	 *
	 * @param list<string> $workflowIds
	 * @return array<string, true> runs whose journal holds a fault of an activity
	 */
	private function readFaultedRuns(array $workflowIds): array
	{
		if ($workflowIds === [])
		{
			return [];
		}

		$rows = TrackingTable::query()
			->setSelect(['WORKFLOW_ID'])
			->setDistinct()
			->whereIn('WORKFLOW_ID', $workflowIds)
			->where('TYPE', \CBPTrackingType::FaultActivity)
			->fetchAll()
		;

		return array_fill_keys(array_map(static fn(array $row): string => (string)$row['WORKFLOW_ID'], $rows), true);
	}

	private function documentIdOf(array $row): ?array
	{
		$documentId = [(string)$row['MODULE_ID'], (string)$row['ENTITY'], (string)$row['DOCUMENT_ID']];

		return $documentId[1] !== '' && $documentId[2] !== '' ? $documentId : null;
	}

	private function timestampOf(mixed $value): int
	{
		return $value instanceof DateTime ? $value->getTimestamp() : 0;
	}
}
