<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\RunDiagnostics;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\ActivityOwnerMap;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\JournalProjection;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\LiveState;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\LiveStateReader;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\NodeOutcome;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\NodeTaskReader;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\RunStateReader;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\SessionRunResolver;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\TraceAnchorReader;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\TraceReading;
use Bitrix\Bizproc\Public\Feature\Debugger\ProcessDebuggerFlag;
use Bitrix\Bizproc\Public\Provider\RunDiagnostics\Dto\RunDiagnostics;
use Bitrix\Bizproc\Service\Entity\TrackingTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Diagnostics of the run of a debug session on the scheme of the designer: the outcome of the run by node, read from
 * the journal of the run and overlaid with the live process, with the row of the trace of the session each node
 * leads to.
 *
 * Closed while {@see ProcessDebuggerFlag} is off. A session of another user or template, a test run, a session
 * without a run, a run the user may not see and a session that does not exist are told apart by nothing.
 */
final class RunDiagnosticsProvider
{
	public const ERROR_ACCESS_DENIED = 'ACCESS_DENIED';
	public const ERROR_RUN_NOT_FOUND = 'RUN_NOT_FOUND';

	private const JOURNAL_PAGE_SIZE = 1000;

	private const JOURNAL_TYPES = [
		\CBPTrackingType::CloseActivity,
		\CBPTrackingType::SkipActivity,
		\CBPTrackingType::FaultActivity,
		\CBPTrackingType::Error,
	];

	public function __construct(
		private readonly SessionRunResolver $sessionRunResolver = new SessionRunResolver(),
		private readonly LiveStateReader $liveStateReader = new LiveStateReader(),
		private readonly JournalProjection $journalProjection = new JournalProjection(),
		private readonly TraceAnchorReader $traceAnchorReader = new TraceAnchorReader(),
		private readonly NodeTaskReader $nodeTaskReader = new NodeTaskReader(),
	)
	{
	}

	/**
	 * Data: `run` - {@see RunDiagnostics}.
	 */
	public function getSessionNodes(int $templateId, int $debugSessionId, int $userId): Result
	{
		$result = new Result();
		if (!Feature::isEnabled(ProcessDebuggerFlag::class))
		{
			return $result->addError(ErrorMessage::ACCESS_DENIED->getError([], self::ERROR_ACCESS_DENIED));
		}

		$template = $this->readTemplate($templateId);
		$resolved = $template ? $this->sessionRunResolver->resolve($templateId, $debugSessionId, $userId) : null;
		if ($resolved === null)
		{
			return $result->addError(
				ErrorMessage::BP_NOT_FOUND->getError([], self::ERROR_RUN_NOT_FOUND),
			);
		}

		$workflowId = $resolved['workflowId'];
		$status = $resolved['run']['status'];
		$readAt = time();

		$map = ActivityOwnerMap::fromTemplate((array)($template['TEMPLATE'] ?? []));
		$projection = $this->journalProjection->project($this->readJournal($workflowId), $map);
		$documentType = [$template['MODULE_ID'], $template['ENTITY'], $template['DOCUMENT_TYPE']];
		$nodes = $this->toNodes($projection->nodes, $this->readEntries($projection->nodes), $documentType);

		// A run that is over tells by its journal whether it ended on the error
		$lastErrorNode = $projection->lastErrorNode;
		if (
			in_array($status, [RunStateReader::STATUS_COMPLETED, RunStateReader::STATUS_FAILED], true)
			&& $lastErrorNode !== null
			&& isset($nodes[$lastErrorNode])
			&& !$projection->isEndedOnLastError
		)
		{
			$nodes[$lastErrorNode]['stopPoint'] = false;
		}

		$isLive = $status === RunStateReader::STATUS_RUNNING;
		$traceApplies = $isLive && !$resolved['isEnded'];
		$trace = $this->traceAnchorReader->readAll($resolved['sessionId'], $map);
		if ($isLive)
		{
			$nodes = $this->overlayLiveState(
				$nodes,
				$projection->nodes,
				$this->liveStateReader->read($workflowId),
				$map,
				$trace,
				$traceApplies,
			);
		}

		if ($traceApplies)
		{
			$nodes = $this->fillTasks($nodes, $this->nodeTaskReader->read($workflowId, $userId, $map));
		}

		foreach ($nodes as $name => $node)
		{
			$nodes[$name]['traceId'] = TraceAnchorReader::anchorFor(
				$trace->anchors[$name] ?? [],
				(string)$node['state'],
			);
		}

		return $result->setData([
			'run' => new RunDiagnostics($resolved['sessionId'], $workflowId, $readAt, $isLive, $nodes),
		]);
	}

	private function readTemplate(int $templateId): ?array
	{
		if ($templateId <= 0)
		{
			return null;
		}

		$row = WorkflowTemplateTable::getList([
			'select' => ['ID', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE', 'TEMPLATE'],
			'filter' => ['=ID' => $templateId],
			'limit' => 1,
		])->fetch();

		return $row ?: null;
	}

	/**
	 * Records of the outcome of the nodes, the whole journal page by page: a long run is not held in memory at once.
	 */
	private function readJournal(string $workflowId): \Generator
	{
		$lastId = 0;
		do
		{
			$rows = TrackingTable::getList([
				'select' => ['ID', 'TYPE', 'ACTION_NAME', 'ACTION_NOTE', 'EXECUTION_RESULT'],
				'filter' => ['=WORKFLOW_ID' => $workflowId, '@TYPE' => self::JOURNAL_TYPES, '>ID' => $lastId],
				'order' => ['ID' => 'ASC'],
				'limit' => self::JOURNAL_PAGE_SIZE,
			])->fetchAll();

			foreach ($rows as $row)
			{
				$lastId = (int)$row['ID'];

				yield $row;
			}
		}
		while (count($rows) === self::JOURNAL_PAGE_SIZE);
	}

	/**
	 * @param array<string, NodeOutcome> $outcomes
	 * @return array<int, array> journal records the outcomes refer to, by id
	 */
	private function readEntries(array $outcomes): array
	{
		$ids = [];
		foreach ($outcomes as $outcome)
		{
			if ($outcome->entryId !== null)
			{
				$ids[$outcome->entryId] = $outcome->entryId;
			}
		}

		if ($ids === [])
		{
			return [];
		}

		$entries = [];
		$rows = TrackingTable::getList([
			'select' => ['ID', 'TYPE', 'MODIFIED', 'ACTION_TITLE', 'ACTION_NOTE'],
			'filter' => ['@ID' => array_values($ids)],
		]);
		while ($row = $rows->fetch())
		{
			$entries[(int)$row['ID']] = $row;
		}

		return $entries;
	}

	/**
	 * @param array<string, NodeOutcome> $outcomes
	 * @param array<int, array> $entries journal records by id
	 */
	private function toNodes(array $outcomes, array $entries, array $documentType): array
	{
		$nodes = [];
		foreach ($outcomes as $name => $outcome)
		{
			if ($outcome->state === NodeOutcome::STATE_UNKNOWN)
			{
				continue;
			}

			$entryRow = $outcome->entryId === null ? null : ($entries[$outcome->entryId] ?? null);
			$nodes[(string)$name] = [
				'state' => $outcome->state,
				'attempts' => $outcome->attempts,
				'errorAttempts' => $outcome->errorAttempts,
				'stopPoint' => $outcome->stopPoint,
				'reason' => $outcome->reason === null ? null : $this->plainText($outcome->reason, $documentType),
				'waitKind' => null,
				'entry' => $entryRow === null ? null : [
					'id' => (int)$entryRow['ID'],
					'modified' => $entryRow['MODIFIED'] instanceof DateTime
						? $entryRow['MODIFIED']->getTimestamp()
						: null,
					'type' => (int)$entryRow['TYPE'],
					'title' => (string)$entryRow['ACTION_TITLE'],
					'note' => $this->plainText((string)$entryRow['ACTION_NOTE'], $documentType),
				],
				'tasks' => [],
			];
		}

		return $nodes;
	}

	/**
	 * The live process outranks its journal: the nodes it waits on or executes are where it stands now. Every ended
	 * attempt of such a node is a previous one, the failed last one included.
	 *
	 * While the trace of the session is written by the run, it outranks the stored state: an activity passed after
	 * its last start no longer waits, and a node whose last start is not passed yet and is later than the last save of
	 * the run executes while a hit holds the lock of the run. A waiting node is not shown running.
	 *
	 * @param array<string, NodeOutcome> $outcomes
	 * @param bool $traceApplies the session of the run is not ended: its trace follows the run
	 */
	private function overlayLiveState(
		array $nodes,
		array $outcomes,
		?LiveState $liveState,
		ActivityOwnerMap $map,
		TraceReading $trace,
		bool $traceApplies,
	): array
	{
		$live = [];
		foreach ($liveState?->activities ?? [] as $activityName => $activityState)
		{
			if ($traceApplies && isset($trace->closedActivities[$activityName]))
			{
				continue;
			}

			$owner = $map->ownerOf((string)$activityName);
			if ($owner !== null && !isset($live[$owner]))
			{
				$live[$owner] = $activityState;
			}
		}

		if ($traceApplies && $liveState?->isLocked)
		{
			foreach (array_keys($trace->openStarts) as $owner)
			{
				if ($this->isStartedSinceSave($trace->openStartTimes[$owner] ?? null, $liveState->savedAt))
				{
					$live[$owner] ??= ['state' => LiveStateReader::STATE_RUNNING, 'waitKind' => null];
				}
			}
		}

		if ($live === [])
		{
			return $nodes;
		}

		foreach ($nodes as $name => $node)
		{
			$nodes[$name]['stopPoint'] = false;
		}

		foreach ($live as $owner => $activityState)
		{
			$outcome = $outcomes[$owner] ?? null;
			$nodes[$owner] = [
				'state' => $activityState['state'],
				// the current pass of a live node is not ended, an error within it included
				'attempts' => $outcome?->endedAttempts ?? 0,
				'errorAttempts' => $outcome?->failedEndedAttempts ?? 0,
				'stopPoint' => true,
				'reason' => null,
				'waitKind' => $activityState['waitKind'],
				'entry' => null,
				'tasks' => [],
			];
		}

		return $nodes;
	}

	/**
	 * A start traced before the last save of the run is left by a hit that died before its outcome: a later hit has
	 * stored the run since, and the node no longer runs, whatever hit holds the lock now. The save is stored in whole
	 * seconds, so a start within the second of the save counts as later: the node a hit executes now is always
	 * started after the last save, while a dead hit is followed by a save only once its lock has expired.
	 */
	private function isStartedSinceSave(?float $startedAt, ?int $savedAt): bool
	{
		return $startedAt === null || $savedAt === null || $startedAt >= $savedAt;
	}

	/**
	 * Only a node that waits for the answer to a task leads to the tasks: one also executing is shown running.
	 *
	 * @param array<string, list<array{id: int, name: string}>> $tasks node name => tasks of the user
	 */
	private function fillTasks(array $nodes, array $tasks): array
	{
		foreach ($nodes as $name => $node)
		{
			if (
				$node['state'] === LiveStateReader::STATE_WAITING
				&& $node['waitKind'] === LiveStateReader::WAIT_TASK
			)
			{
				$nodes[$name]['tasks'] = $tasks[$name] ?? [];
			}
		}

		return $nodes;
	}

	private function plainText(string $note, array $documentType): string
	{
		if ($note === '')
		{
			return '';
		}

		try
		{
			return (string)\CBPTrackingService::parseStringParameter($note, $documentType, htmlSpecialChars: false);
		}
		catch (\Throwable)
		{
			return $note;
		}
	}
}
