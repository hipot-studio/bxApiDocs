<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

use Bitrix\Bizproc\Debugger\Session\Entity\DebuggerSessionWorkflowContextTable;
use Bitrix\Bizproc\Service\Entity\TrackingTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\Type\DateTime;

/**
 * Production runs of a template the user may see, newest first, a page at a time. Test runs of the designer and
 * debug runs are left out. The status is the one of the process: running - the instance is alive, stopped - the
 * state is Terminated, failed - the run is over and its journal holds a fault of an activity
 * ({@see \CBPTrackingType::FaultActivity}; a mere error record does not count), completed - otherwise. A failed run
 * whose journal was off (a cloud portal without the journal of the template) is completed.
 *
 * The runs are read by keyset over `b_bp_workflow_state (WORKFLOW_TEMPLATE_ID, STARTED)` in portions, and one request
 * looks through a bounded number of rows: a template whose runs are mostly hidden from the user answers with a partial
 * page and a cursor rather than with a scan of all its runs.
 */
final class RunListReader
{
	public const STATUS_RUNNING = 'running';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_STOPPED = 'stopped';
	public const STATUS_FAILED = 'failed';

	private const PORTION = 50;
	private const SCAN_BUDGET = 200;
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
	 * @return array{
	 *     items: list<array{
	 *         workflowId: string,
	 *         startedAt: int,
	 *         startedBy: ?int,
	 *         documentId: array,
	 *         status: string,
	 *         statusTitle: ?string,
	 *     }>,
	 *     next: ?RunCursor,
	 * }
	 */
	public function read(int $templateId, int $userId, ?RunCursor $cursor, int $pageSize = 20): array
	{
		$items = [];
		if ($templateId <= 0 || $userId <= 0 || $pageSize <= 0)
		{
			return ['items' => $items, 'next' => null];
		}

		$scanned = 0;
		$isExhausted = false;
		while ($scanned < self::SCAN_BUDGET)
		{
			$limit = min(self::PORTION, self::SCAN_BUDGET - $scanned);
			$rows = $this->readPortion($templateId, $cursor, $limit);
			$scanned += count($rows);
			if (count($rows) < $limit)
			{
				$isExhausted = true;
			}
			if ($rows === [])
			{
				break;
			}

			$visible = $this->filterVisible($rows, $userId);
			foreach ($rows as $row)
			{
				$cursor = new RunCursor($this->timestampOf($row['STARTED']), (string)$row['ID']);
				if (!isset($visible[(string)$row['ID']]))
				{
					continue;
				}

				$items[] = $visible[(string)$row['ID']];
				if (count($items) >= $pageSize)
				{
					return ['items' => $items, 'next' => $cursor];
				}
			}

			if ($isExhausted)
			{
				break;
			}
		}

		return ['items' => $items, 'next' => $isExhausted ? null : $cursor];
	}

	/**
	 * One production run of the template, if the user may see it.
	 *
	 * @return array|null an item of {@see self::read()}; null - no such run of the template or it is hidden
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
	 * A portion of the runs after the cursor in the order (STARTED DESC, ID DESC). The portion reads the runs started
	 * down to the start of the K-th run after the cursor, as a window: the index (WORKFLOW_TEMPLATE_ID, STARTED) does
	 * not keep the order by the id in PostgreSQL, and a portion unbounded would sort all the rest of the template.
	 * At least K runs lie in the window, so the bound changes nothing of the portion.
	 */
	private function readPortion(int $templateId, ?RunCursor $cursor, int $limit): array
	{
		$startedAt = $cursor === null ? null : DateTime::createFromTimestamp($cursor->startedAt);
		$query = WorkflowStateTable::query()
			->setSelect(self::STATE_FIELDS)
			->where('WORKFLOW_TEMPLATE_ID', $templateId)
			->whereNotNull('STARTED')
			->setOrder(['STARTED' => 'DESC', 'ID' => 'DESC'])
			->setLimit($limit)
		;

		if ($startedAt !== null)
		{
			// the bound on the start alone is redundant, but PostgreSQL makes a range of the index only of it
			$query->where('STARTED', '<=', $startedAt);
			$query->where(
				(new ConditionTree())
					->logic(ConditionTree::LOGIC_OR)
					->where('STARTED', '<', $startedAt)
					->where(
						(new ConditionTree())
							->where('STARTED', $startedAt)
							->where('ID', '<', $cursor->workflowId)
					)
			);
		}

		$windowEnd = $this->findWindowEnd($templateId, $startedAt, $limit);
		if ($windowEnd !== null)
		{
			$query->where('STARTED', '>=', $windowEnd);
		}

		return $query->fetchAll();
	}

	/**
	 * The start of the K-th run of the template before the start of the cursor, by the index alone; null - the rest
	 * of the template is shorter. The runs of the start of the cursor are not counted: the ones read before it would
	 * hold the bound on the cursor.
	 */
	private function findWindowEnd(int $templateId, ?DateTime $startedAt, int $limit): ?DateTime
	{
		$query = WorkflowStateTable::query()
			->setSelect(['STARTED'])
			->where('WORKFLOW_TEMPLATE_ID', $templateId)
			->whereNotNull('STARTED')
			->setOrder(['STARTED' => 'DESC'])
			->setOffset($limit - 1)
			->setLimit(1)
		;
		if ($startedAt !== null)
		{
			$query->where('STARTED', '<', $startedAt);
		}

		$row = $query->fetch();

		return $row && $row['STARTED'] instanceof DateTime ? $row['STARTED'] : null;
	}

	/**
	 * @return array<string, array> workflow id => item, for the production runs of the portion the user may see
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
