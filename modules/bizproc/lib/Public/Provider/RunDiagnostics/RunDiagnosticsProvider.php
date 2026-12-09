<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\RunDiagnostics;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\ActivityOwnerMap;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\JournalProjection;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\LiveStateReader;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\NodeOutcome;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\RunCursor;
use Bitrix\Bizproc\Internal\Service\RunDiagnostics\RunListReader;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateTrackingService;
use Bitrix\Bizproc\Public\Command\WorkflowTemplate\SetTemplateTracking\SetTemplateTrackingCommand;
use Bitrix\Bizproc\Public\Feature\Workflow\RunDiagnosticsFlag;
use Bitrix\Bizproc\Public\Provider\RunDiagnostics\Dto\RunDiagnostics;
use Bitrix\Bizproc\Public\Provider\RunDiagnostics\Dto\RunItem;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Service\Entity\TrackingTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;

/**
 * Diagnostics of production runs on the scheme of the designer: the runs of a template the user may see, the outcome
 * of one run by node, and the journal of the template switched on where the tracking of the portal is restricted.
 *
 * Every method is closed while {@see RunDiagnosticsFlag} is off. A run the user may not see, a run of another
 * template and a run that does not exist are told apart by nothing.
 */
final class RunDiagnosticsProvider
{
	public const ERROR_ACCESS_DENIED = 'ACCESS_DENIED';
	public const ERROR_RUN_NOT_FOUND = 'RUN_NOT_FOUND';

	public const JOURNAL_LIMIT = 5000;
	public const RESTRICTED_LOG_LIMIT = 50;

	private const JOURNAL_TYPES = [
		\CBPTrackingType::CloseActivity,
		\CBPTrackingType::SkipActivity,
		\CBPTrackingType::FaultActivity,
		\CBPTrackingType::Error,
	];

	public function __construct(
		private readonly RunListReader $runListReader = new RunListReader(),
		private readonly LiveStateReader $liveStateReader = new LiveStateReader(),
		private readonly JournalProjection $journalProjection = new JournalProjection(),
		private readonly TemplateTrackingService $trackingService = new TemplateTrackingService(),
		private readonly TemplateAccessService $templateAccessService = new TemplateAccessService(),
	)
	{
	}

	/**
	 * Data: `items` - list of {@see RunItem}, `nextCursor` - ?string, `journal` - {restricted, activeTill, canEnable}.
	 */
	public function listRuns(int $templateId, int $userId, ?string $cursor): Result
	{
		$result = new Result();
		if (!$this->isAvailable())
		{
			return $result->addError($this->accessDenied());
		}

		$page = $this->runListReader->read(
			$templateId,
			$userId,
			$cursor === null || $cursor === '' ? null : RunCursor::decode($cursor),
		);

		return $result->setData([
			'items' => $this->toRunItems($page['items']),
			'nextCursor' => $page['next']?->encode(),
			'journal' => $this->journalState($templateId, $userId),
		]);
	}

	/**
	 * Data: `run` - {@see RunDiagnostics}.
	 */
	public function getRun(int $templateId, string $workflowId, int $userId): Result
	{
		$result = new Result();
		if (!$this->isAvailable())
		{
			return $result->addError($this->accessDenied());
		}

		$template = $this->readTemplate($templateId);
		$item = $template ? $this->runListReader->readRun($templateId, $workflowId, $userId) : null;
		if ($item === null)
		{
			return $result->addError(
				ErrorMessage::BP_NOT_FOUND->getError([], self::ERROR_RUN_NOT_FOUND),
			);
		}

		$readAt = time();
		$rows = $this->readJournal($workflowId);
		$isTruncated = count($rows) > self::JOURNAL_LIMIT;
		if ($isTruncated)
		{
			$rows = array_slice($rows, 0, self::JOURNAL_LIMIT);
		}

		$map = ActivityOwnerMap::fromTemplate((array)($template['TEMPLATE'] ?? []));
		$projection = $this->journalProjection->project($rows, $map);
		$documentType = [$template['MODULE_ID'], $template['ENTITY'], $template['DOCUMENT_TYPE']];
		$nodes = $this->toNodes($projection->nodes, $rows, $documentType);

		// A run that is over tells by its journal whether it ended on the error
		$lastErrorNode = $projection->lastErrorNode;
		if (
			in_array($item['status'], [RunListReader::STATUS_COMPLETED, RunListReader::STATUS_FAILED], true)
			&& $lastErrorNode !== null
			&& isset($nodes[$lastErrorNode])
			&& !$projection->isEndedOnLastError
		)
		{
			$nodes[$lastErrorNode]['stopPoint'] = false;
		}

		if ($item['status'] === RunListReader::STATUS_RUNNING)
		{
			$nodes = $this->overlayLiveState(
				$nodes,
				$projection->nodes,
				$this->liveStateReader->read($workflowId) ?? [],
				$map,
			);
		}

		$journal = $this->journalState($templateId, $userId);
		$diagnostics = new RunDiagnostics(
			$this->toRunItems([$item])[0],
			$readAt,
			$nodes,
			$projection->unmatchedCount,
			[
				'empty' => $rows === [],
				'truncated' => $isTruncated,
				'capped' => $journal['restricted'] && $this->countRecords($workflowId) >= self::RESTRICTED_LOG_LIMIT,
			] + $journal,
		);

		return $result->setData(['run' => $diagnostics]);
	}

	/**
	 * Switches the journal of the template on for its term where the tracking of the portal is restricted; a repeated
	 * switch does not prolong the term. Data: {restricted: bool, activeTill: ?int}.
	 */
	public function enableTemplateJournal(int $templateId, int $userId): Result
	{
		$result = new Result();
		if (
			!$this->isAvailable()
			|| $templateId <= 0
			|| !$this->templateAccessService->canPublish($templateId, $userId)
		)
		{
			return $result->addError($this->accessDenied());
		}

		if (!$this->trackingService->isRestricted())
		{
			return $result->setData(['restricted' => false, 'activeTill' => null]);
		}

		$commandResult = (new SetTemplateTrackingCommand($templateId, true))->run();
		if (!$commandResult->isSuccess())
		{
			return $result->addErrors($commandResult->getErrors());
		}

		return $result->setData(['restricted' => true, 'activeTill' => $commandResult->getData()['till'] ?? null]);
	}

	private function isAvailable(): bool
	{
		return Feature::isEnabled(RunDiagnosticsFlag::class);
	}

	private function accessDenied(): Error
	{
		return ErrorMessage::ACCESS_DENIED->getError([], self::ERROR_ACCESS_DENIED);
	}

	/**
	 * @return array{restricted: bool, activeTill: ?int, canEnable: bool}
	 */
	private function journalState(int $templateId, int $userId): array
	{
		$isRestricted = $this->trackingService->isRestricted();
		$activeTill = $isRestricted && $templateId > 0 ? $this->trackingService->getActiveTill($templateId) : null;

		return [
			'restricted' => $isRestricted,
			'activeTill' => $activeTill,
			'canEnable' => $isRestricted
				&& $activeTill === null
				&& $templateId > 0
				&& $this->templateAccessService->canPublish($templateId, $userId),
		];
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
	 * Records of the outcome of the nodes, one more than the limit to tell a truncated journal.
	 */
	private function readJournal(string $workflowId): array
	{
		return TrackingTable::getList([
			'select' => ['ID', 'TYPE', 'MODIFIED', 'ACTION_NAME', 'ACTION_TITLE', 'ACTION_NOTE', 'EXECUTION_RESULT'],
			'filter' => ['=WORKFLOW_ID' => $workflowId, '@TYPE' => self::JOURNAL_TYPES],
			'order' => ['ID' => 'ASC'],
			'limit' => self::JOURNAL_LIMIT + 1,
		])->fetchAll();
	}

	private function countRecords(string $workflowId): int
	{
		return TrackingTable::getCount(['=WORKFLOW_ID' => $workflowId]);
	}

	/**
	 * @param array<string, NodeOutcome> $outcomes
	 */
	private function toNodes(array $outcomes, array $rows, array $documentType): array
	{
		$rowsById = [];
		foreach ($rows as $row)
		{
			$rowsById[(int)$row['ID']] = $row;
		}

		$nodes = [];
		foreach ($outcomes as $name => $outcome)
		{
			if ($outcome->state === NodeOutcome::STATE_UNKNOWN)
			{
				continue;
			}

			$entryRow = $outcome->entryId === null ? null : ($rowsById[$outcome->entryId] ?? null);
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
			];
		}

		return $nodes;
	}

	/**
	 * The live process outranks its journal: the nodes it executes or waits on are where it stands now. Every ended
	 * attempt of such a node is a previous one, the failed last one included.
	 *
	 * @param array<string, NodeOutcome> $outcomes
	 * @param array<string, array{state: string, waitKind: ?string}> $liveStates activity name => what it does
	 */
	private function overlayLiveState(array $nodes, array $outcomes, array $liveStates, ActivityOwnerMap $map): array
	{
		$live = [];
		foreach ($liveStates as $activityName => $liveState)
		{
			$owner = $map->ownerOf((string)$activityName);
			if ($owner === null)
			{
				continue;
			}

			$isRunning = $liveState['state'] === LiveStateReader::STATE_RUNNING;
			if (!isset($live[$owner]) || ($isRunning && $live[$owner]['state'] !== LiveStateReader::STATE_RUNNING))
			{
				$live[$owner] = $liveState;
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

		foreach ($live as $owner => $liveState)
		{
			$nodes[$owner] = [
				'state' => $liveState['state'],
				// the current pass of a live node is not ended, an error within it included
				'attempts' => $outcomes[$owner]?->endedAttempts ?? 0,
				'errorAttempts' => $outcomes[$owner]?->failedEndedAttempts ?? 0,
				'stopPoint' => true,
				'reason' => null,
				'waitKind' => $liveState['waitKind'],
				'entry' => null,
			];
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

	/**
	 * @param list<array> $items items of {@see RunListReader}
	 * @return list<RunItem>
	 */
	private function toRunItems(array $items): array
	{
		$names = $this->readUserNames(array_filter(array_column($items, 'startedBy')));
		$documentService = \CBPRuntime::getRuntime()->getDocumentService();

		$runItems = [];
		foreach ($items as $item)
		{
			[$documentName, $documentUrl] = $this->describeDocument($documentService, $item['documentId']);
			$startedBy = $item['startedBy'];
			$runItems[] = new RunItem(
				$item['workflowId'],
				$item['startedAt'],
				$startedBy,
				$startedBy === null ? null : ($names[$startedBy] ?? null),
				$documentName,
				$documentUrl,
				$item['status'],
				$item['statusTitle'],
			);
		}

		return $runItems;
	}

	/**
	 * @return array{0: ?string, 1: ?string} name and url of the document; null - the document service did not answer
	 */
	private function describeDocument(\CBPDocumentService $documentService, array $documentId): array
	{
		if ($documentId === [])
		{
			return [null, null];
		}

		try
		{
			$name = $documentService->getDocumentName($documentId);
		}
		catch (\Throwable)
		{
			$name = null;
		}

		try
		{
			$url = $documentService->getDocumentAdminPage($documentId);
		}
		catch (\Throwable)
		{
			$url = null;
		}

		return [
			is_scalar($name) && (string)$name !== '' ? (string)$name : null,
			is_scalar($url) && (string)$url !== '' ? (string)$url : null,
		];
	}

	/**
	 * @param list<int> $userIds
	 * @return array<int, string>
	 */
	private function readUserNames(array $userIds): array
	{
		$userIds = array_values(array_unique(array_map('intval', $userIds)));
		if ($userIds === [])
		{
			return [];
		}

		$rows = UserTable::getList([
			'select' => ['ID', 'LOGIN', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'TITLE'],
			'filter' => ['@ID' => $userIds],
		])->fetchAll();

		$format = \CSite::GetNameFormat(false);
		$names = [];
		foreach ($rows as $row)
		{
			$names[(int)$row['ID']] = (string)\CUser::FormatName($format, $row, true, false);
		}

		return $names;
	}
}
