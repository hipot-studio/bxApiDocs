<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun;

use Bitrix\Bizproc\Activity\BaseTrigger;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Api\Request\TaskService\DoTaskRequest;
use Bitrix\Bizproc\Api\Service\TaskAccessService;
use Bitrix\Bizproc\Api\Service\TaskService;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Entity\Port\PortType;
use Bitrix\Bizproc\Internal\Service\Container as ServiceContainer;
use Bitrix\Bizproc\Internal\Service\Debugger\JournalActivation;
use Bitrix\Bizproc\Internal\Service\TestRun\ExecutionScope;
use Bitrix\Bizproc\Internal\Service\TestRun\NewDocumentScope;
use Bitrix\Bizproc\Internal\Service\TestRun\ProductionReplay;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\ManualStartAccessService;
use Bitrix\Bizproc\Internal\Entity\Debugger\DebugSession;
use Bitrix\Bizproc\Internal\Entity\Debugger\DocumentId;
use Bitrix\Bizproc\Internal\Entity\Debugger\Timestamp;
use Bitrix\Bizproc\Internal\Entity\Workflow\TestRunContext;
use Bitrix\Bizproc\Internal\Entity\WorkflowTemplate\VersionChoice;
use Bitrix\Bizproc\Internal\Exception\Debugger\PersistenceException;
use Bitrix\Bizproc\Internal\Repository\Debugger\DebugSessionRepository;
use Bitrix\Bizproc\Internal\Repository\Debugger\TestRunNodeSnapshotRepository;
use Bitrix\Bizproc\Internal\Service\TestRun\DecisionReason;
use Bitrix\Bizproc\Internal\Service\TestRun\Dto\ActivityDecision;
use Bitrix\Bizproc\Internal\Service\TestRun\NodeDecisionBuilder;
use Bitrix\Bizproc\Internal\Service\TestRun\NodeModePolicy;
use Bitrix\Bizproc\Internal\Service\TestRun\NodeSettingsValidator;
use Bitrix\Bizproc\Internal\Service\TestRun\SafetyPolicy;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Bizproc\Public\Feature\Debugger\ProcessDebuggerFlag;
use Bitrix\Bizproc\Public\Feature\Debugger\TestRunSideEffectsFlag;
use Bitrix\Bizproc\Public\Provider\DebugSessionProvider;
use Bitrix\Bizproc\Public\Provider\Params\DebugSession\DebugSessionFilter;
use Bitrix\Bizproc\Public\Provider\TestRun\NodeSettingsProvider;
use Bitrix\Bizproc\Public\Provider\TestRun\PendingTaskProvider;
use Bitrix\Bizproc\Public\Service\LastValues\Dto\Snapshot;
use Bitrix\Bizproc\Public\Service\LastValues\LastValuesService;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\ActiveRun;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\DocumentSource;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\FieldDescription;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\PendingTask;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\PrepareRequest;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\ProductionValues;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\ProductionValuesRequest;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\RunForm;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\RunSummary;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\SavedRun;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\StartRequest;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\Main\Application;
use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Throwable;

/**
 * A test run of a template from one of its trigger nodes: the outputs of the node are filled by hand and
 * the saved draft is executed, so the chain after the trigger is seen before the template is published.
 *
 * The run lives as a debug session marked `testRun` in its metadata, one per user and template. The right
 * to publish the template is the right to run it, and it is checked by the caller before the service.
 * No right on a document is checked for a created one, since it is a new document of the run; a selected document
 * asks for the right to read it ({@see self::findSelectedDocumentId()}).
 *
 * Only a template of the new designer (`TYPE = nodes`) is served. The run goes on the document of the event of
 * the trigger, or else of the template: a document is created or selected where the description of the trigger
 * offers that ({@see DocumentSourceResolver}), and the document-less type runs on the `Workflow` pseudo document.
 */
final class TestRunService
{
	public const MAX_ACTIVE_HOURS = 24;
	public const CACHE_DIR = '/bizproc/test_run_documents';

	private const RUN_LOCK_TIMEOUT = 3;
	private const LOGGER_ID = 'bizproc.test_run';
	private const ACTIVE_DOCUMENTS_CACHE_ID = 'active_documents';
	private const ACTIVE_DOCUMENTS_KEY_SEPARATOR = '|';

	/** The refusals of {@see TaskService::doTask()} that tell the task is not waiting for the user. */
	private const NOT_WAITING_TASK_ERROR_CODES = ['TASK_NOT_FOUND', 'TASK_ALREADY_DONE', 'TASK_USER_NOT_MEMBER'];

	/**
	 * The set is derived from the processes alive at the moment it is built, so a run whose process is over
	 * stops suppressing within this time even where nobody asks for the status of the run.
	 */
	private const ACTIVE_DOCUMENTS_CACHE_TTL = 60;

	/**
	 * The instance of a process is written once the hit that started it is over ({@see \CBPWorkflow::run()}),
	 * so a run younger than that is taken for going: its start may still be running.
	 */
	public const STARTING_RUN_SECONDS = 60;

	/** The newest open runs the set is built of: more test runs than that are not going on a portal at once. */
	private const ACTIVE_RUNS_LIMIT = 100;
	private const OPEN_SESSIONS_PAGE_SIZE = 100;

	/** The newest ended debug sessions of the user on the template the last test run is looked for among. */
	private const LAST_RUN_SESSIONS_LIMIT = 10;

	/**
	 * Everything the run is read and closed by. LOGS and METRICS are not read: the run gets empty buffers, and saving
	 * it writes them back empty.
	 */
	private const ACTIVE_SESSION_FIELDS = [
		'ID',
		'USER_ID',
		'DEBUG_ID',
		'MODULE_ID',
		'ENTITY',
		'DOCUMENT_ID',
		'WORKFLOW_ID',
		'TEMPLATE_ID',
		'START_TIME',
		'END_TIME',
		'METADATA',
	];

	/** @var ?array<string, array{startTime: float, documentType: array}> the set of the runs read in this hit */
	private static ?array $activeDocuments = null;

	/** @var \Closure(string): ?array the description of an activity by its code */
	private readonly \Closure $describeNode;

	/** @var \Closure(int): InitialValueResolver the resolver of the initial values of the form of a user */
	private readonly \Closure $makeInitialValueResolver;

	public function __construct(
		private readonly DocumentSourceResolver $documentSourceResolver = new DocumentSourceResolver(),
		?\Closure $describeNode = null,
		private readonly SavedRunStorage $savedRunStorage = new SavedRunStorage(),
		?\Closure $makeInitialValueResolver = null,
		private readonly ReplayFieldSchema $replayFieldSchema = new ReplayFieldSchema(),
		private readonly LastValuesService $lastValuesService = new LastValuesService(),
		private readonly TemplateAccessService $templateAccessService = new TemplateAccessService(),
		private readonly PendingTaskProvider $pendingTaskProvider = new PendingTaskProvider(),
	)
	{
		$this->describeNode = $describeNode
			?? static fn(string $code): ?array => \CBPRuntime::getRuntime()->getActivityDescription($code);
		$this->makeInitialValueResolver = $makeInitialValueResolver
			?? static fn(int $userId): InitialValueResolver => new InitialValueResolver($userId);
	}

	/**
	 * Data: `activeRun`: {@see ActiveRun} or null, `savedRun`: {@see SavedRun} or null, `lastRun`:
	 * `{sessionId, blockId, summary: RunSummary}` of the last ended test run of the user, or null where it has no plan.
	 * A run that is over is closed and not returned ({@see self::closeOverRuns()}); one whose instance refused
	 * to stop is returned for a finish to stop it. While pin is on, `settingsPinnedActivities`: the paths of the
	 * activities pinned for the next run ({@see NodeSettingsProvider::findPinnedActivityPaths()}). While the side
	 * effects are on, the active run lists the tasks its process waits for ({@see PendingTaskProvider}).
	 */
	public function status(int $userId, int $templateId): Result
	{
		$session = $this->closeOverRuns($this->listOpenRuns($userId, $templateId))[0] ?? null;
		$pinnedPaths = (new NodeSettingsProvider($this->describeNode, $this->savedRunStorage))
			->findPinnedActivityPaths($userId, $templateId)
		;
		$isSideEffectsEnabled = Feature::isEnabled(TestRunSideEffectsFlag::class);

		return (new Result())->setData([
			'activeRun' => $session === null
				? null
				: $this->summaryOf($session, withPendingTasks: $isSideEffectsEnabled)
			,
			'savedRun' => $this->savedRunStorage->find($userId, $templateId),
			'lastRun' => $isSideEffectsEnabled ? $this->findLastRun($userId, $templateId) : null,
			...($pinnedPaths === null ? [] : ['settingsPinnedActivities' => $pinnedPaths]),
		]);
	}

	private function findLastRun(int $userId, int $templateId): ?array
	{
		$sessions = (new DebugSessionRepository())->getList(
			limit: self::LAST_RUN_SESSIONS_LIMIT,
			filter: new DebugSessionFilter([
				'USER_ID' => $userId,
				'TEMPLATE_ID' => $templateId,
				'IS_ENDED' => true,
			]),
			select: self::ACTIVE_SESSION_FIELDS,
		);

		foreach ($sessions as $session)
		{
			if (!$session->isTestRun())
			{
				continue;
			}

			$snapshot = $this->nodeSnapshotOf($session);
			$summary = $this->storedSummaryOf($session, $snapshot);

			return $summary === null
				? null
				: [
					'sessionId' => (int)$session->getId(),
					'blockId' => $this->triggerBlockIdOf($session, $snapshot),
					'summary' => $summary,
				];
		}

		return null;
	}

	/**
	 * A document a run is going on is kept from the automation of others. The document-less type is never one:
	 * its pseudo document belongs to the instance of the run.
	 */
	public function isTestRunDocument(array $complexDocumentId): bool
	{
		if (ExecutionScope::suppressesAutomation())
		{
			return true;
		}

		if (!Feature::isEnabled(ProcessDebuggerFlag::class))
		{
			return false;
		}

		$documentId = \CBPHelper::normalizeComplexDocumentId($complexDocumentId);
		if ($documentId === null)
		{
			return false;
		}

		$run = $this->loadActiveDocuments()[implode(self::ACTIVE_DOCUMENTS_KEY_SEPARATOR, $documentId)] ?? null;

		return $run !== null && !$this->isExpired(Timestamp::fromFloat($run['startTime']));
	}

	/**
	 * The type of the document of a run is told by its start, so neither the service of documents nor the
	 * module of the document is asked about it here.
	 *
	 * @return string[] the ids of the documents of the active runs of the type
	 */
	public function getActiveDocumentIds(array $complexDocumentType): array
	{
		if (!Feature::isEnabled(ProcessDebuggerFlag::class))
		{
			return [];
		}

		$complexDocumentType = array_values($complexDocumentType);
		$documentIds = [];

		foreach ($this->loadActiveDocuments() as $key => $run)
		{
			$complexDocumentId = explode(self::ACTIVE_DOCUMENTS_KEY_SEPARATOR, (string)$key, 3);
			$documentType = array_values($run['documentType']);
			if (
				$complexDocumentId[0] !== (string)($complexDocumentType[0] ?? '')
				|| ($complexDocumentId[1] ?? null) !== (string)($complexDocumentType[1] ?? '')
				|| (string)($documentType[2] ?? '') !== (string)($complexDocumentType[2] ?? '')
				|| $this->isExpired(Timestamp::fromFloat($run['startTime']))
			)
			{
				continue;
			}

			$documentIds[] = $complexDocumentId[2];
		}

		return $documentIds;
	}

	/**
	 * The runs going on a document of a module by `MODULE_ID|ENTITY|DOCUMENT_ID`, kept for the hit and for the
	 * cache, both dropped where a run is closed ({@see self::resetActiveDocuments()}). Where a run is opened the hit
	 * reads the set anew from the master, so a cache a rival hit writes from a lagging replica does not hide the run
	 * from the hit that has opened it ({@see self::saveNewRun()}).
	 *
	 * @return array<string, array{startTime: float, documentType: array}>
	 */
	private function loadActiveDocuments(): array
	{
		if (self::$activeDocuments !== null)
		{
			return self::$activeDocuments;
		}

		$cache = Cache::createInstance();
		if ($cache->initCache(self::ACTIVE_DOCUMENTS_CACHE_TTL, self::ACTIVE_DOCUMENTS_CACHE_ID, self::CACHE_DIR))
		{
			return self::$activeDocuments = (array)$cache->getVars();
		}

		$documents = $this->readActiveDocuments();

		if ($cache->startDataCache())
		{
			$cache->endDataCache($documents);
		}

		return self::$activeDocuments = $documents;
	}

	/**
	 * A run suppresses the automation of the document while its process is going: the run of a process that is
	 * over no longer does, whether or not anybody has asked for its status ({@see self::closeOverRuns()}).
	 *
	 * @return array<string, array{startTime: float, documentType: array}>
	 */
	private function readActiveDocuments(): array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			$openRuns = $this->listOpenRuns(
				startedAfter: Timestamp::now()->subSeconds(self::MAX_ACTIVE_HOURS * 3600),
				limit: self::ACTIVE_RUNS_LIMIT,
			);

			$runs = [];
			foreach ($openRuns as $run)
			{
				if (($run->getMetadata()['documentSource'] ?? DocumentSource::NONE) !== DocumentSource::NONE)
				{
					$runs[] = $run;
				}
			}

			$goingWorkflowIds = $this->findGoingWorkflowIds($runs);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		$startedRecently = Timestamp::now()->subSeconds(self::STARTING_RUN_SECONDS);
		$documents = [];
		foreach ($runs as $run)
		{
			if (
				isset($goingWorkflowIds[(string)$run->getWorkflowId()])
				|| $run->getStartTime()->isAfter($startedRecently)
			)
			{
				$documents[implode(self::ACTIVE_DOCUMENTS_KEY_SEPARATOR, $run->getDocumentId()->toArray())] = [
					'startTime' => $run->getStartTime()->getValue(),
					'documentType' => (array)($run->getMetadata()['documentType'] ?? []),
				];
			}
		}

		return $documents;
	}

	/**
	 * @param DebugSession[] $runs
	 * @return array<string, true> the ids of the instances of the processes of the runs that are alive
	 */
	private function findGoingWorkflowIds(array $runs): array
	{
		$workflowIds = array_filter(array_map(static fn(DebugSession $run): string => (string)$run->getWorkflowId(), $runs));
		if ($workflowIds === [])
		{
			return [];
		}

		$rows = WorkflowInstanceTable::query()
			->setSelect(['ID'])
			->whereIn('ID', array_unique($workflowIds))
			->fetchAll()
		;

		return array_fill_keys(array_column($rows, 'ID'), true);
	}

	public static function resetActiveDocuments(): void
	{
		self::$activeDocuments = null;
		Cache::createInstance()->cleanDir(self::CACHE_DIR);
	}

	public static function supportsNewDocumentAutomationSuppression(): bool
	{
		return true;
	}

	/** Data: `form`: {@see RunForm}, with the plan to confirm while the plan of a test run is shown. */
	public function prepare(PrepareRequest $request): Result
	{
		$savedRun = $this->savedRunStorage->find($request->userId, $request->templateId);

		return $this->describeRun(
			$request->userId,
			$request->templateId,
			$request->blockId,
			$savedRun?->blockId === $request->blockId ? $savedRun : null,
			isRepeat: false,
		);
	}

	/**
	 * The form of the saved run on the current draft, with the inputs a repeat goes with: its plan token
	 * covers them, so {@see self::repeat()} refuses a saved run changed since.
	 *
	 * Data: as of {@see self::prepare()}.
	 */
	public function prepareRepeat(int $userId, int $templateId): Result
	{
		$draft = WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId);
		$savedRun = $this->findRepeatedRun($userId, $templateId, $draft);
		if ($savedRun === null)
		{
			return (new Result())->addError(ErrorCode::NoSavedRun->createError());
		}

		return $this->describeRun($userId, $templateId, $savedRun->blockId, $savedRun, isRepeat: true);
	}

	private function describeRun(
		int $userId,
		int $templateId,
		string $blockId,
		?SavedRun $savedRun,
		bool $isRepeat,
	): Result
	{
		$result = new Result();
		$resolved = $this->resolveNode($userId, $templateId, $blockId);

		if ($resolved['error'] !== null)
		{
			return $result->addError($resolved['error']->createError($resolved['errorData']));
		}

		$validationErrors = $this->validateDraft($userId, $resolved['draft'], $resolved['templateDocumentType']);
		if ($validationErrors !== [])
		{
			return $result->addErrors($validationErrors);
		}

		/** @var DocumentSource $documentSource */
		$documentSource = $resolved['documentSource'];
		$documentType = $resolved['documentType'];
		$savedDocument = $savedRun?->document ?? [];
		$initialValues = ($this->makeInitialValueResolver)($userId);
		$schema = $this->replayFieldSchema->describe(
			$resolved['node'], $documentType, $documentSource, $resolved['draft'],
		);

		$summary = null;
		$planToken = null;
		if (Feature::isEnabled(TestRunSideEffectsFlag::class))
		{
			$decisions = $this->buildPlan($userId, $templateId, $resolved['draft'], $documentType);
			if ($decisions instanceof Error)
			{
				return $result->addError($decisions);
			}

			$summary = $this->summarizePlan($decisions, $resolved['draft']);
			$planToken = $this->planTokenOf(
				$templateId, $blockId, $resolved['draft'], $decisions, $isRepeat ? $savedRun : null,
			);
		}

		return $result->setData([
			'form' => new RunForm(
				draftId: (int)$resolved['draft']['ID'],
				draftRevision: (int)$resolved['draft']['REVISION'],
				blockId: $blockId,
				triggerTitle: (string)($resolved['node']['Properties']['Title'] ?? ''),
				returnFields: $this->describeFields(
					$documentType,
					$schema['returnProperties'],
					$savedRun?->values ?? [],
					$initialValues,
					$this->getTriggerClass($resolved['node'])::getTestRunTimeReturnNames(),
				),
				documentType: $documentType,
				documentSource: $documentSource->getDefault(),
				canCreateDocument: $documentSource->canCreate,
				canSelectDocument: $documentSource->canSelect,
				createFields: $this->describeFields(
					$documentType,
					$schema['createProperties'],
					is_array($savedDocument['fields'] ?? null) ? $savedDocument['fields'] : [],
					$initialValues,
				),
				selectorEntityId: $documentSource->selectorEntityId,
				selectorOptions: $documentSource->selectorOptions,
				savedDocumentId: $documentSource->canSelect
					? $this->findSavedDocumentId($userId, $savedDocument, $documentType)
					: null
				,
				hasProductionRun: $this->findProductionSnapshot(
					$userId, $templateId, $blockId, $resolved, $schema,
				) instanceof Snapshot,
				summary: $summary,
				planToken: $planToken,
			),
		]);
	}

	/** Data: `productionValues`: {@see ProductionValues}. */
	public function getProductionValues(ProductionValuesRequest $request): Result
	{
		$result = new Result();
		if (!Feature::isEnabled(ProcessDebuggerFlag::class)
			|| !$this->templateAccessService->canPublish($request->templateId, $request->userId))
		{
			return $result->addError(ErrorMessage::ACCESS_DENIED->getCodedError());
		}

		$resolved = $this->resolveNode(
			$request->userId, $request->templateId, $request->blockId, requireDocumentSource: false,
		);
		if ($resolved['error'] !== null)
		{
			return $result->addError($resolved['error']->createError($resolved['errorData']));
		}
		if ((int)$resolved['draft']['ID'] !== $request->draftId
			|| (int)$resolved['draft']['REVISION'] !== $request->draftRevision)
		{
			return $result->addError(ErrorCode::DraftChanged->createError());
		}
		$errors = $this->validateDraft($request->userId, $resolved['draft'], $resolved['templateDocumentType']);
		if ($errors !== [])
		{
			return $result->addErrors($errors);
		}

		$schema = $this->replayFieldSchema->describe(
			$resolved['node'], $resolved['documentType'], $resolved['documentSource'], $resolved['draft'],
		);
		$snapshot = $this->findProductionSnapshot(
			$request->userId, $request->templateId, $request->blockId, $resolved, $schema,
		);
		if (!$snapshot instanceof Snapshot)
		{
			return $result->setData(['productionValues' => new ProductionValues('unavailable', $snapshot)]);
		}

		$documentType = $resolved['documentType'];
		$replay = (new ProductionReplay())->build(
			$snapshot,
			$schema,
			\CBPRuntime::getRuntime()->getDocumentService()->getDocumentFields($documentType) ?? [],
			fn(string $name, array $property, mixed $value): bool => $this->normalizeValues(
				$documentType, [$name => $property], [$name => $value],
			)->isSuccess(),
		);

		return $result->setData(['productionValues' => new ProductionValues(
			state: $replay['omitted']['totalCount'] > 0 ? 'partial' : 'ready',
			snapshot: ['id' => $snapshot->id, 'triggeredAt' => $snapshot->triggeredAt],
			patch: [
				'returnValues' => $replay['returnValues'],
				'documentFields' => $replay['documentFields'],
				'documentSource' => $resolved['documentSource']->needsDocument
					? DocumentSource::CREATE
					: DocumentSource::NONE
				,
			],
			omitted: $replay['omitted'],
		)]);
	}

	/** The ready snapshot the form can be filled from, or the reason it cannot. */
	private function findProductionSnapshot(
		int $userId,
		int $templateId,
		string $blockId,
		array $resolved,
		array $schema,
	): Snapshot|string
	{
		/** @var DocumentSource $source */
		$source = $resolved['documentSource'];
		if ($source->needsDocument && !$source->canCreate)
		{
			return 'no_create';
		}

		try
		{
			$snapshot = $this->lastValuesService->getTriggerSnapshot($templateId, $blockId, $userId);
		}
		catch (AccessDeniedException)
		{
			return 'missing';
		}
		if ($snapshot->state !== 'ready')
		{
			return $snapshot->reason ?? 'missing';
		}
		if (!hash_equals($schema['schemaHash'], (string)($snapshot->schema['schemaHash'] ?? ''))
			|| ($snapshot->schema['documentType'] ?? null) !== $resolved['documentType'])
		{
			return 'incompatible';
		}

		return $snapshot;
	}

	/**
	 * Data: `sessionId`, `workflowId`, `documentId`, and `summary`: {@see RunSummary} the run goes by while the plan
	 * of a test run is shown. Then a start without the token of the current plan is refused before the run.
	 * With the process debugger off the start is refused before anything is locked, resolved or written.
	 */
	public function start(StartRequest $request): Result
	{
		if (!JournalActivation::read()->isOn())
		{
			return (new Result())->addError(ErrorMessage::ACCESS_DENIED->getCodedError());
		}

		$lockName = SavedRunStorage::lockNameOf($request->userId, $request->templateId);
		if (!Application::getConnection()->lock($lockName, self::RUN_LOCK_TIMEOUT))
		{
			return (new Result())->addError(ErrorCode::ActiveRunExists->createError());
		}

		try
		{
			return $this->startLocked($request);
		}
		finally
		{
			Application::getConnection()->unlock($lockName);
		}
	}

	/** Under the lock of the user and the template, so neither a second start nor a finish sees the run half made. */
	private function startLocked(StartRequest $request): Result
	{
		$result = new Result();
		$testRunSideEffectsEnabled = Feature::isEnabled(TestRunSideEffectsFlag::class);
		$resolved = $this->resolveNode($request->userId, $request->templateId, $request->blockId);

		if ($resolved['error'] !== null)
		{
			return $result->addError($resolved['error']->createError($resolved['errorData']));
		}

		if (
			(int)$resolved['draft']['ID'] !== $request->draftId
			|| (int)$resolved['draft']['REVISION'] !== $request->draftRevision
		)
		{
			return $result->addError(
				($testRunSideEffectsEnabled ? ErrorCode::PlanChanged : ErrorCode::DraftChanged)->createError(),
			);
		}

		$validationErrors = $this->validateDraft($request->userId, $resolved['draft'], $resolved['templateDocumentType']);
		if ($validationErrors !== [])
		{
			return $result->addErrors($validationErrors);
		}

		$documentType = $resolved['documentType'];
		/** @var DocumentSource $documentSource */
		$documentSource = $resolved['documentSource'];
		if (!$documentSource->supports($request->documentSource))
		{
			return $result->addError(ErrorCode::DocumentSourceUnavailable->createError());
		}

		$properties = \CBPRuntime::getRuntime()->getActivityReturnProperties($resolved['node']);
		$schema = $this->replayFieldSchema->describe(
			$resolved['node'], $documentType, $documentSource, $resolved['draft'],
		);
		$formProperties = $schema['returnProperties'];
		$normalized = $this->normalizeValues($documentType, $formProperties, $request->values, refusesEmptyRequired: true);
		if (!$normalized->isSuccess())
		{
			return $result->addErrors($normalized->getErrors());
		}

		$documentFields = [];
		$createProperties = [];
		if ($request->documentSource === DocumentSource::CREATE)
		{
			$createProperties = $schema['createProperties'];
			$normalizedFields = $documentSource->createActivityClass === null
				? $this->normalizeValues($documentType, $createProperties, $request->documentFields)
				: $this->parseByCreateActivity($documentSource->createActivityClass, $documentType, $request->documentFields);
			if (!$normalizedFields->isSuccess())
			{
				return $result->addErrors($normalizedFields->getErrors());
			}

			$documentFields = $normalizedFields->getData()['values'];
		}

		$decisions = null;
		$summary = null;
		$snapshot = null;
		if ($testRunSideEffectsEnabled)
		{
			$decisions = $this->buildPlan($request->userId, $request->templateId, $resolved['draft'], $documentType);
			if ($decisions instanceof Error)
			{
				return $result->addError($decisions);
			}

			$planToken = $this->planTokenOf(
				$request->templateId, $request->blockId, $resolved['draft'], $decisions, $request->repeatedRun,
			);
			if ($request->planToken === null || !hash_equals($planToken, $request->planToken))
			{
				return $result->addError(ErrorCode::PlanChanged->createError());
			}

			$summary = $this->summarizePlan($decisions, $resolved['draft']);

			// Fixed before anything is created: a protected run without the map of its own version is not started.
			try
			{
				$snapshot = TestRunNodeSnapshotRepository::build(
					$request->draftId,
					$request->draftRevision,
					is_array($resolved['draft']['TEMPLATE_DATA'] ?? null) ? $resolved['draft']['TEMPLATE_DATA'] : [],
					$request->blockId,
				);
			}
			catch (Throwable $exception)
			{
				$this->logStartFailure(
					'Building the node snapshot of a test run failed: {message}',
					$request,
					$exception,
				);

				return $result->addError(ErrorCode::StartFailed->createError());
			}
		}

		$workflowId = \CBPRuntime::generateWorkflowId();
		$documentId = $this->obtainDocumentId($request, $documentType, $documentFields, $workflowId);
		if ($documentId instanceof Error)
		{
			return $result->addError($documentId);
		}

		$values = [
			...$normalized->getData()['values'],
			...$this->resolveReturnValues($resolved['node'], $properties, $documentId, $request->userId),
		];
		foreach ($properties as $name => $property)
		{
			if (!$this->isDocumentProperty($property))
			{
				continue;
			}

			if ($documentSource->needsDocument)
			{
				$values[$name] = $documentId;
				$properties[$name]['Default'] = $documentType;
			}
			else
			{
				$values[$name] = '';
			}
		}

		$session = DebugSession::create(
			DocumentId::createFromArray($documentId),
			debugId: 0,
			userId: $request->userId,
			templateId: $request->templateId,
		)
			->setWorkflowId($workflowId)
			->setMetadata([
				'testRun' => true,
				// the trigger of a protected run is named by its private snapshot alone
				...($snapshot === null ? ['blockId' => $request->blockId] : []),
				'draftId' => $request->draftId,
				'draftRevision' => $request->draftRevision,
				'documentSource' => $request->documentSource,
				'documentType' => $documentType,
				...($summary === null ? [] : [
					DebugSession::TEST_RUN_SIDE_EFFECTS_METADATA_KEY => true,
					'summary' => self::aliasSummary($summary, $snapshot),
				]),
			])
			->setNodeSnapshot($snapshot)
		;

		if (!$this->saveNewRun($session))
		{
			return $result->addError(ErrorCode::StartFailed->createError(
				$request->documentSource === DocumentSource::CREATE ? ['documentId' => $documentId] : null,
			));
		}

		$debugger = \CBPRuntime::getRuntime()->makeDebugger();
		$outerSession = $debugger->findDebugSession();
		$debugger->restoreSession($session);

		$errors = [];
		try
		{
			\CBPDocument::startWorkflow(
				$request->templateId,
				$documentId,
				[
					\CBPDocument::PARAM_TRIGGER_EVENT => $request->blockId,
					\CBPDocument::PARAM_DOCUMENT_EVENT_TYPE => \CBPDocumentEventType::Debug,
					\CBPDocument::PARAM_PRE_GENERATED_WORKFLOW_ID => $workflowId,
					\CBPDocument::PARAM_TAGRET_USER => "user_{$request->userId}",
					\CBPDocument::PARAM_DOCUMENT_TYPE => $documentType,
				],
				$errors,
				null,
				VersionChoice::draft(
					$request->templateId,
					is_array($resolved['draft']['TEMPLATE_DATA'] ?? null) ? $resolved['draft']['TEMPLATE_DATA'] : [],
					(string)$request->draftRevision,
				),
				$this->createRunContext($request->blockId, $values, $properties, $request->userId, $decisions),
			);
		}
		catch (Throwable $exception)
		{
			$debugger->recordUnexpectedThrowable($exception, 'start');
			$errors[] = ['code' => $exception->getCode(), 'message' => $exception->getMessage()];
		}
		finally
		{
			$debugger->restoreSession($outerSession);
		}

		if (!empty($errors))
		{
			if (!$debugger->hasRecordedThrowable($session))
			{
				$debugger->restoreSession($session);
				try
				{
					$debugger->recordUnexpectedThrowable(new \RuntimeException(), 'start');
				}
				finally
				{
					$debugger->restoreSession($outerSession);
				}
			}
			$this->closeSession($session);

			return $result->addError(ErrorCode::StartFailed->createError([
				'sessionId' => (int)$session->getId(),
				'documentId' => $documentId,
			]));
		}

		Container::getDebugSessionService()?->saveSession($session);
		$this->saveRun($request, $formProperties, $createProperties);

		return $result->setData([
			'sessionId' => (int)$session->getId(),
			'workflowId' => $workflowId,
			'documentId' => $documentId,
			...($summary === null ? [] : ['summary' => $summary]),
		]);
	}

	/** @return array<string, ActivityDecision>|Error */
	private function buildPlan(int $userId, int $templateId, array $draft, array $documentType): array|Error
	{
		try
		{
			$callbacks = SafetyPolicy::taskCallbacks();
			$template = $this->templateOf($draft);
			$nodeModes = NodeModePolicy::isEnabled();
			$nodeSettings = $nodeModes
				? $this->checkedNodeSettingsOf($userId, $templateId, $template, $documentType)
				: $this->nodeSettingsOf($userId, $templateId)
			;
			if ($nodeSettings instanceof Error)
			{
				return $nodeSettings;
			}

			return (new NodeDecisionBuilder($this->describeNode, nodeModes: $nodeModes))->build(
				$template,
				$userId,
				$callbacks,
				$documentType,
				$nodeSettings,
			);
		}
		catch (ArgumentException)
		{
			return ErrorCode::UnsafeConfiguration->createError();
		}
		catch (Throwable $exception)
		{
			(new LoggerFactory())->createById(self::LOGGER_ID)?->error(
				'Building the plan of a test run failed: {message}',
				[
					'message' => $exception->getMessage(),
					'templateId' => $templateId,
					'exception' => $exception,
				],
			);

			return ErrorCode::StartFailed->createError();
		}
	}

	private function nodeSettingsOf(int $userId, int $templateId): array
	{
		$nodeSettings = $this->savedRunStorage->findAllNodeSettings($userId, $templateId);

		return NodeSettingsProvider::isPinEnabled()
			? $nodeSettings
			: array_filter(
				$nodeSettings,
				static fn(array $item): bool => ($item['settings']['mode'] ?? null) !== NodeDecisionBuilder::MODE_PIN,
			);
	}

	/**
	 * The settings of the nodes no longer in the draft, and of the nodes without a row of their own (a trigger,
	 * a container, an action without a description), are left out. A setting the node no longer allows stops
	 * the plan: the node the author meant to skip must not run for real.
	 *
	 * @return array<string, array>|Error the checked settings by the keys of the activity paths
	 */
	private function checkedNodeSettingsOf(
		int $userId,
		int $templateId,
		array $template,
		array $documentType,
	): array|Error
	{
		$rows = [];
		foreach ($this->savedRunStorage->findAllNodeSettings($userId, $templateId) as $key => $item)
		{
			$path = json_decode((string)$key, true);
			$node = is_array($path) ? $this->nodeAtPath($template, $path) : null;
			$description = $node === null ? null : ($this->describeNode)((string)($node['Type'] ?? ''));
			if (
				$node !== null
				&& is_array($description)
				&& (new NodeModePolicy())->rowKindOf($node, $description) === NodeModePolicy::ROW_ROW
			)
			{
				$rows[$key] = ['path' => $path, 'node' => $node, 'description' => $description, 'item' => $item];
			}
		}

		$validator = new NodeSettingsValidator(new NodeDecisionBuilder($this->describeNode));
		NodeSettingsValidator::prefetchUsersOf(array_column($rows, 'node'));
		$pinEnabled = NodeSettingsProvider::isPinEnabled();
		$checked = [];
		$outdatedPaths = [];
		foreach ($rows as $key => ['path' => $path, 'node' => $node, 'description' => $description, 'item' => $item])
		{
			$result = $validator->validateStored(
				$node,
				$description,
				$item,
				$documentType,
				$pinEnabled,
				$userId,
			);
			if (!$result->isSuccess())
			{
				$outdatedPaths[] = $path;
			}
			elseif ($result->getData()['settings'] !== null)
			{
				$checked[$key] = $result->getData()['settings'];
			}
		}

		return $outdatedPaths === []
			? $checked
			: ErrorCode::NodeSettingsOutdated->createError(['activityPaths' => $outdatedPaths])
		;
	}

	/** @param list<string> $path */
	private function nodeAtPath(array $template, array $path): ?array
	{
		$roots = array_is_list($template) ? $template : [$template];
		foreach ($roots as $root)
		{
			$node = is_array($root) ? $root : null;
			foreach ($path as $name)
			{
				$node = $this->childOf($node, $name);
			}

			if ($node !== null)
			{
				return $node;
			}
		}

		return null;
	}

	private function childOf(?array $parent, mixed $name): ?array
	{
		foreach ((array)($parent['Children'] ?? []) as $child)
		{
			if (is_array($child) && ($child['Name'] ?? null) === $name)
			{
				return $child;
			}
		}

		return null;
	}

	private function templateOf(array $draft): array
	{
		return is_array($draft['TEMPLATE_DATA']['TEMPLATE'] ?? null) ? $draft['TEMPLATE_DATA']['TEMPLATE'] : [];
	}

	/**
	 * The plan is of the draft and the decisions on it, not of the values of the form: those are the inputs of
	 * a start. A repeat goes with the inputs of the saved run, so they are of its plan. The draft is taken by
	 * its content as well: without the edit lock a save keeps the revision, while the run executes the content.
	 *
	 * @param array<string, ActivityDecision> $decisions
	 */
	private function planTokenOf(
		int $templateId,
		string $blockId,
		array $draft,
		array $decisions,
		?SavedRun $repeatedRun,
	): string
	{
		$plan = array_map(static fn(ActivityDecision $decision): array => $decision->toArray(), $decisions);
		ksort($plan, SORT_STRING);

		return hash('sha256', Json::encode([
			'templateId' => $templateId,
			'blockId' => $blockId,
			'draftId' => (int)$draft['ID'],
			'draftRevision' => (int)$draft['REVISION'],
			'draftData' => hash('sha256', serialize($draft['TEMPLATE_DATA'] ?? null)),
			'decisions' => $plan,
			'repeatedRun' => $repeatedRun?->toArray(),
		]));
	}

	/**
	 * Of the actions executed for real only the nodes of the canvas are listed: the nested ones are seen in the
	 * summary when they are skipped, run on test data or pinned.
	 *
	 * @param array<string, ActivityDecision> $decisions
	 */
	private function summarizePlan(array $decisions, array $draft): RunSummary
	{
		$template = $this->templateOf($draft);
		$categories = [
			ActivityDecision::ACTION_SKIP => [],
			ActivityDecision::ACTION_SUBSTITUTE => [],
			ActivityDecision::ACTION_PIN => [],
			ActivityDecision::ACTION_EXECUTE => [],
		];

		foreach ($decisions as $decision)
		{
			if ($decision->action === ActivityDecision::ACTION_EXECUTE && count($decision->path) > 1)
			{
				continue;
			}

			$name = (string)$decision->path[array_key_last($decision->path)];
			$node = \CBPWorkflowTemplateLoader::findActivityByName($template, $name);
			$categories[$decision->action][] = [
				'activityPath' => $decision->path,
				'activityRef' => ['blockId' => (string)$decision->path[0]],
				'title' => (string)($node['Properties']['Title'] ?? ''),
				'targets' => $decision->targets,
				'reason' => $decision->reason,
			] + self::decisionKeysOf([
				'reasonCode' => DecisionReason::codeOf($decision->reason),
				'portId' => $decision->portId === null ? null : PortType::Output->value . $decision->portId,
			]);
		}

		return new RunSummary(
			$categories[ActivityDecision::ACTION_SKIP],
			$categories[ActivityDecision::ACTION_SUBSTITUTE],
			$categories[ActivityDecision::ACTION_PIN],
			$categories[ActivityDecision::ACTION_EXECUTE],
		);
	}

	/**
	 * The run the user started last on the template goes again on the current draft. A created document is
	 * created anew, a selected one has to be runnable still.
	 *
	 * Data: as of {@see self::start()}; the token is the one of {@see self::prepareRepeat()}.
	 */
	public function repeat(int $userId, int $templateId, ?string $planToken = null): Result
	{
		$draft = WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId);
		$savedRun = $this->findRepeatedRun($userId, $templateId, $draft);
		if ($savedRun === null)
		{
			return (new Result())->addError(ErrorCode::NoSavedRun->createError());
		}

		$document = $savedRun->document;

		return $this->start(new StartRequest(
			userId: $userId,
			templateId: $templateId,
			blockId: $savedRun->blockId,
			draftId: (int)($draft['ID'] ?? 0),
			draftRevision: (int)($draft['REVISION'] ?? 0),
			values: $savedRun->values,
			documentSource: is_string($document['source'] ?? null) ? $document['source'] : DocumentSource::NONE,
			documentFields: is_array($document['fields'] ?? null) ? $document['fields'] : [],
			documentId: is_scalar($document['documentId'] ?? null) ? (string)$document['documentId'] : null,
			planToken: $planToken,
			repeatedRun: $savedRun,
		));
	}

	/** The saved run with the inputs a repeat on the draft goes with. */
	private function findRepeatedRun(int $userId, int $templateId, ?array $draft): ?SavedRun
	{
		$savedRun = $this->savedRunStorage->find($userId, $templateId);
		$node = $savedRun === null || $draft === null ? null : $this->findTriggerNode($draft, $savedRun->blockId);
		if ($node === null)
		{
			return $savedRun;
		}

		return new SavedRun(
			$savedRun->blockId,
			$this->moveTimesToToday($savedRun->values, $this->getTriggerClass($node)::getTestRunTimeReturnNames()),
			$savedRun->document,
		);
	}

	/**
	 * A time the run was entered with carries the date of that run, while a run goes on the day it is started:
	 * the time is kept and the date becomes today of the user.
	 *
	 * @param string[] $timeNames {@see BaseTrigger::getTestRunTimeReturnNames()}
	 */
	private function moveTimesToToday(array $values, array $timeNames): array
	{
		$today = (new DateTime())->toUserTime();

		foreach ($timeNames as $name)
		{
			$time = is_string($values[$name] ?? null) ? DateTime::tryParse($values[$name]) : null;
			if ($time !== null)
			{
				$values[$name] = (clone $today)
					->setTime((int)$time->format('G'), (int)$time->format('i'), (int)$time->format('s'))
					->format(DateTime::getFormat())
				;
			}
		}

		return $values;
	}

	/**
	 * The delays the run waits in are closed as their debug event does it, and the process goes on in the session
	 * of the run. Data: `skippedBlockIds`.
	 */
	public function skipWait(int $userId, int $sessionId): Result
	{
		$result = new Result();
		$session = $this->findOwnRun($userId, $sessionId);
		if ($session === null)
		{
			return $result->addError(ErrorCode::SessionNotFound->createError());
		}

		$lockName = SavedRunStorage::lockNameOf($userId, (int)$session->getTemplateId());
		if (!Application::getConnection()->lock($lockName, self::RUN_LOCK_TIMEOUT))
		{
			return $result->addError(ErrorCode::WaitNotFound->createError());
		}

		try
		{
			$session = $this->findOwnRun($userId, $sessionId);
			$workflowId = (string)$session?->getWorkflowId();
			if ($session === null || $session->isEnded() || $workflowId === '')
			{
				return $result->addError(ErrorCode::WaitNotFound->createError());
			}

			$skipped = $this->skipWaitsOf($workflowId);

			return $skipped === []
				? $result->addError(ErrorCode::WaitNotFound->createError())
				: $result->setData(['skippedBlockIds' => $skipped]);
		}
		finally
		{
			Application::getConnection()->unlock($lockName);
		}
	}

	/**
	 * The instance goes on in the session of its run by itself ({@see \CBPWorkflow::sendExternalEvent()}).
	 *
	 * @return string[] the names of the delays closed
	 */
	private function skipWaitsOf(string $workflowId): array
	{
		try
		{
			// taken with the ownership, so the events below go on the instance loaded here
			$workflow = \CBPRuntime::getRuntime()->getWorkflow($workflowId);
		}
		catch (Throwable)
		{
			return [];
		}

		$skipped = [];
		foreach ($workflow->getDebugEventIds() as $eventId)
		{
			try
			{
				\CBPRuntime::sendExternalEvent($workflowId, $eventId, ['DebugEvent' => true]);
				$skipped[] = (string)$eventId;
			}
			catch (Throwable $exception)
			{
				(new LoggerFactory())->createById(self::LOGGER_ID)?->error(
					'Skipping the wait of a test run failed: {message}',
					['message' => $exception->getMessage(), 'workflowId' => $workflowId, 'exception' => $exception],
				);
			}
		}

		if ($skipped === [])
		{
			$this->releaseIdleWorkflow($workflow);
		}

		return $skipped;
	}

	/**
	 * An instance no event has resumed is not saved, and so it keeps the ownership its load has taken: the ownership
	 * is given back, and the instance leaves the runtime as a suspended one does, for a later load to take it anew.
	 */
	private function releaseIdleWorkflow(\CBPWorkflow $workflow): void
	{
		$workflow->getPersister()->unlockWorkflow($workflow->getRootActivity());
		\CBPRuntime::getRuntime()->onWorkflowStatusChanged($workflow->getInstanceId(), \CBPWorkflowStatus::Suspended);
	}

	/**
	 * The owner answers a task of the process of the run he waits for, as he would from the list of tasks: the answer
	 * goes the standard way of the task ({@see TaskService::doTask()}) and the process goes on in the session of the
	 * run. A task closed, of another process or of another executor is refused alike, so no id of a task is told.
	 * While the run is busy longer than the lock waits, the task still waits and the owner is asked to try again.
	 * A task the panel gives no buttons to, as one with fields, is refused untouched: it is answered in its own form.
	 */
	public function answerTask(int $userId, int $sessionId, int $taskId, array $taskRequest): Result
	{
		$result = new Result();
		if (!Feature::isEnabled(TestRunSideEffectsFlag::class))
		{
			return $result->addError(ErrorCode::TaskNotWaiting->createError());
		}

		$session = $this->findOwnRun($userId, $sessionId);
		if ($session === null)
		{
			return $result->addError(ErrorCode::SessionNotFound->createError());
		}

		$lockName = SavedRunStorage::lockNameOf($userId, (int)$session->getTemplateId());
		if (!Application::getConnection()->lock($lockName, self::RUN_LOCK_TIMEOUT))
		{
			return $result->addError(ErrorCode::TaskAnswerFailed->createError());
		}

		try
		{
			$session = $this->findOwnRun($userId, $sessionId);
			$workflowId = (string)$session?->getWorkflowId();
			if (
				$session === null
				|| $session->isEnded()
				|| $workflowId === ''
				|| !$this->isTaskWaitingFor($taskId, $workflowId, $userId)
			)
			{
				return $result->addError(ErrorCode::TaskNotWaiting->createError());
			}

			if (!$this->pendingTaskProvider->isAnsweredByButtons($taskId, $userId))
			{
				return $result->addError(ErrorCode::TaskFormRequired->createError());
			}

			$error = $this->postTaskAnswer($userId, $taskId, $taskRequest);

			return $error === null ? $result : $result->addError($error);
		}
		finally
		{
			Application::getConnection()->unlock($lockName);
		}
	}

	private function isTaskWaitingFor(int $taskId, string $workflowId, int $userId): bool
	{
		if ($taskId <= 0)
		{
			return false;
		}

		$task = \CBPTaskService::getList(
			[],
			[
				'ID' => $taskId,
				'WORKFLOW_ID' => $workflowId,
				'STATUS' => \CBPTaskStatus::Running,
				'USER_ID' => $userId,
				'USER_STATUS' => \CBPTaskUserStatus::Waiting,
			],
			false,
			false,
			['ID'],
		)->fetch();

		return $task !== false;
	}

	private function postTaskAnswer(int $userId, int $taskId, array $taskRequest): ?Error
	{
		try
		{
			$response = (new TaskService(new TaskAccessService($userId)))->doTask(
				new DoTaskRequest($taskId, $userId, $taskRequest),
			);
		}
		catch (Throwable $exception)
		{
			(new LoggerFactory())->createById(self::LOGGER_ID)?->error(
				'Answering a task of a test run failed: {message}',
				['message' => $exception->getMessage(), 'taskId' => $taskId, 'exception' => $exception],
			);

			return ErrorCode::TaskAnswerFailed->createError();
		}

		if ($response->isSuccess())
		{
			return null;
		}

		$errors = $response->getErrors();
		foreach ($errors as $error)
		{
			if (in_array($error->getCode(), self::NOT_WAITING_TASK_ERROR_CODES, true))
			{
				return ErrorCode::TaskNotWaiting->createError();
			}
		}

		$message = trim((string)($errors[0] ?? null)?->getMessage());

		return ErrorCode::TaskAnswerFailed->createError(message: $message === '' ? null : $message);
	}

	/** A file is not kept: the id of an uploaded one means nothing to the next form. */
	private function saveRun(StartRequest $request, array $formProperties, array $createProperties): void
	{
		$document = match ($request->documentSource)
		{
			DocumentSource::SELECT => ['source' => DocumentSource::SELECT, 'documentId' => $request->documentId],
			DocumentSource::CREATE => [
				'source' => DocumentSource::CREATE,
				'fields' => $this->keepSavableValues($createProperties, $request->documentFields),
			],
			default => [],
		};

		$this->savedRunStorage->save(
			$request->userId,
			$request->templateId,
			new SavedRun($request->blockId, $this->keepSavableValues($formProperties, $request->values), $document),
		);
	}

	private function keepSavableValues(array $properties, array $values): array
	{
		return array_filter(
			$values,
			static fn(mixed $value, string|int $name): bool => isset($properties[$name])
				&& ($properties[$name]['Type'] ?? null) !== FieldType::FILE
				&& ($properties[$name]['BaseType'] ?? null) !== FieldType::FILE
			,
			ARRAY_FILTER_USE_BOTH,
		);
	}

	public function finish(int $userId, int $sessionId): Result
	{
		$result = new Result();
		$session = $this->findOwnRun($userId, $sessionId);
		if ($session === null)
		{
			return $result->addError(ErrorCode::SessionNotFound->createError());
		}

		$lockName = SavedRunStorage::lockNameOf($userId, (int)$session->getTemplateId());
		if (!Application::getConnection()->lock($lockName, self::RUN_LOCK_TIMEOUT))
		{
			return $result->addError(ErrorCode::FinishFailed->createError());
		}

		try
		{
			// read again: the start the lock waited for has saved the run with its instance since
			$session = $this->findOwnRun($userId, $sessionId);
			$error = $session === null || $session->isEnded() ? null : $this->closeSession($session);

			return $error === null ? $result : $result->addError($error);
		}
		finally
		{
			Application::getConnection()->unlock($lockName);
		}
	}

	/**
	 * The debug journal of the user is cleared around the runs not closed yet, since a run is found, stopped
	 * and finished by its session. A start saves the session of a run under the same lock, so a run started
	 * meanwhile is either listed here or saved after the clearing.
	 *
	 * @return int the number of the sessions deleted
	 * @throws PersistenceException when the lock is not taken
	 */
	public function clearJournal(int $userId): int
	{
		$lockName = $this->journalLockNameOf($userId);
		if (!Application::getConnection()->lock($lockName, self::RUN_LOCK_TIMEOUT))
		{
			throw PersistenceException::deleteError();
		}

		try
		{
			$openRunIds = array_map(static fn(DebugSession $run): int => (int)$run->getId(), $this->listOpenRuns($userId));

			return (new DebugSessionRepository())->deleteByUserId($userId, $openRunIds);
		}
		finally
		{
			Application::getConnection()->unlock($lockName);
		}
	}

	/** {@see self::clearJournal()} */
	private function saveNewRun(DebugSession $session): bool
	{
		$lockName = $this->journalLockNameOf((int)$session->getUserId());
		if (!Application::getConnection()->lock($lockName, self::RUN_LOCK_TIMEOUT))
		{
			return false;
		}

		try
		{
			Container::getDebugSessionService()?->saveSession($session);
			Cache::createInstance()->cleanDir(self::CACHE_DIR);
			self::$activeDocuments = $this->readActiveDocuments();

			return true;
		}
		catch (Throwable $exception)
		{
			// the session and its snapshot are saved together or not at all; a run left by a failure after the save
			// is closed by the next start ({@see self::closeOverRuns()})
			(new LoggerFactory())->createById(self::LOGGER_ID)?->error(
				'Saving a new test run failed: {message}',
				[
					'message' => $exception->getMessage(),
					'templateId' => $session->getTemplateId(),
					'exception' => $exception,
				],
			);

			return false;
		}
		finally
		{
			Application::getConnection()->unlock($lockName);
		}
	}

	private function logStartFailure(string $message, StartRequest $request, Throwable $exception): void
	{
		(new LoggerFactory())->createById(self::LOGGER_ID)?->error(
			$message,
			[
				'message' => $exception->getMessage(),
				'templateId' => $request->templateId,
				'exception' => $exception,
			],
		);
	}

	private function findOwnRun(int $userId, int $sessionId): ?DebugSession
	{
		$session = (new DebugSessionProvider())->getById($sessionId, withTraces: false);

		return $session !== null && $session->getUserId() === $userId && $session->isTestRun() ? $session : null;
	}

	private function journalLockNameOf(int $userId): string
	{
		return "bizproc_debug_journal_{$userId}";
	}

	/**
	 * A run is over once its process is - completed, stopped or failed, so its instance is gone - or past the
	 * limit, where it has to be stopped: the one that refused stays open, shown by the status and in the way
	 * of the next start, until a finish stops it.
	 *
	 * @param DebugSession[] $runs
	 * @return DebugSession[] the runs still going
	 */
	private function closeOverRuns(array $runs): array
	{
		$goingRuns = [];

		foreach ($runs as $run)
		{
			$isClosed = $this->isExpired($run->getStartTime()) ? $this->closeSession($run) === null : $this->closeIfInstanceIsGone($run);
			if (!$isClosed)
			{
				$goingRuns[] = $run;
			}
		}

		return $goingRuns;
	}

	/**
	 * A start saves its run before the instance and holds the lock of the user and the template until the
	 * process has started, so a missing instance means a finished process only once the lock is free. The lock
	 * is not waited for: the start or the finish holding it answers for the run, and the run is read again
	 * under it for what they have saved meanwhile.
	 */
	private function closeIfInstanceIsGone(DebugSession $run): bool
	{
		$workflowId = (string)$run->getWorkflowId();
		if (WorkflowInstanceTable::exists($workflowId))
		{
			return false;
		}

		$lockName = SavedRunStorage::lockNameOf((int)$run->getUserId(), (int)$run->getTemplateId());
		if (!Application::getConnection()->lock($lockName, 0))
		{
			return false;
		}

		try
		{
			$current = $this->findOwnRun((int)$run->getUserId(), (int)$run->getId());
			if ($current === null || $current->isEnded())
			{
				return true;
			}

			return !WorkflowInstanceTable::exists($workflowId) && $this->closeSession($current) === null;
		}
		finally
		{
			Application::getConnection()->unlock($lockName);
		}
	}

	/**
	 * Ordinary sessions do not spend the limit of test runs. Each page bounds hydration while the start-time
	 * window bounds document-protection reads; reads for one user keep their existing unlimited result.
	 *
	 * @return DebugSession[]
	 */
	private function listOpenRuns(
		?int $userId = null,
		?int $templateId = null,
		?Timestamp $startedAfter = null,
		?int $limit = null,
	): array
	{
		$repository = new DebugSessionRepository();
		$filter = new DebugSessionFilter([
			'USER_ID' => $userId,
			'TEMPLATE_ID' => $templateId,
			'IS_ENDED' => false,
			'START_TIME_FROM' => $startedAfter?->getValue(),
		]);
		$runs = [];
		$before = null;
		do
		{
			$sessions = $limit === null
				? $repository->getList(filter: $filter, select: self::ACTIVE_SESSION_FIELDS)
				: $repository->getStartTimePage(
					$filter,
					self::OPEN_SESSIONS_PAGE_SIZE,
					$before,
					self::ACTIVE_SESSION_FIELDS,
				);
			foreach ($sessions as $session)
			{
				if ($limit !== null)
				{
					$before = [
						'start' => sprintf('%.6F', $session->getStartTime()->getValue()),
						'id' => $session->getId(),
					];
				}
				if (
					$session->isTestRun()
					&& $session->getStartTime() !== null
					&& $session->getDocumentId() !== null
				)
				{
					$runs[] = $session;
					if ($limit !== null && count($runs) === $limit)
					{
						return $runs;
					}
				}
			}
		}
		while ($limit !== null && count($sessions) === self::OPEN_SESSIONS_PAGE_SIZE);

		return $runs;
	}

	private function isExpired(Timestamp $startTime): bool
	{
		return $startTime->isBefore(Timestamp::now()->subSeconds(self::MAX_ACTIVE_HOURS * 3600));
	}

	/**
	 * Saved without becoming the current session, so the rest of the hit does not trace into a closed run.
	 * An instance that refused to stop keeps the run open: the run is still going.
	 */
	private function closeSession(DebugSession $session): ?Error
	{
		$workflowId = (string)$session->getWorkflowId();
		if ($workflowId !== '' && WorkflowInstanceTable::exists($workflowId))
		{
			$errors = [];
			$debugger = \CBPRuntime::getRuntime()->makeDebugger();
			$outerSession = $debugger->findDebugSession();
			$debugger->restoreSession($session);
			try
			{
				\CBPDocument::terminateWorkflow($workflowId, $session->getDocumentId()?->toArray(), $errors);
			}
			finally
			{
				$debugger->restoreSession($outerSession);
			}

			if (!empty($errors))
			{
				return ErrorCode::FinishFailed->createError();
			}
		}

		$session->end()->setWaitingBlockIds([]);
		Container::getDebugSessionService()?->saveSession($session);
		self::resetActiveDocuments();

		return null;
	}

	private function createRunContext(
		string $startNodeName,
		array $values,
		array $types,
		int $ownerId,
		?array $decisions,
	): TestRunContext
	{
		if ($decisions === null)
		{
			return new TestRunContext($startNodeName, $values, $types);
		}

		return new TestRunContext(
			startNodeName: $startNodeName,
			values: $values,
			types: $types,
			planVersion: TestRunContext::PLAN_VERSION,
			ownerId: $ownerId,
			decisions: $decisions,
		);
	}

	/**
	 * The status is given to the owner of the run by the authorized test run flow: a protected run names its trigger
	 * and its waits through its private snapshot, the metadata of its session keeps no raw node name.
	 */
	private function summaryOf(DebugSession $session, bool $withPendingTasks = false): ActiveRun
	{
		$metadata = $session->getMetadata();
		$waitingBlockIds = $session->getWaitingBlockIds();
		$snapshot = $this->nodeSnapshotOf($session);
		if ($snapshot !== null)
		{
			$waitingBlockIds = array_values(array_filter(array_map(
				static fn(string $alias): ?string => TestRunNodeSnapshotRepository::nameOf($snapshot, $alias),
				$waitingBlockIds,
			)));
		}

		return new ActiveRun(
			sessionId: (int)$session->getId(),
			workflowId: $session->getWorkflowId(),
			documentId: $session->getDocumentId()->toArray(),
			blockId: $this->triggerBlockIdOf($session, $snapshot),
			draftId: (int)($metadata['draftId'] ?? 0),
			startTime: $session->getStartTime()->getValue(),
			waitingBlockIds: $waitingBlockIds,
			summary: $this->storedSummaryOf($session, $snapshot),
			pendingTasks: $withPendingTasks ? $this->pendingTasksOf($session, $snapshot) : null,
		);
	}

	/** @return PendingTask[] */
	private function pendingTasksOf(DebugSession $session, ?array $snapshot): array
	{
		$workflowId = (string)$session->getWorkflowId();
		if ($session->isEnded() || $workflowId === '')
		{
			return [];
		}

		$canvasBlockIds = array_values(array_filter(array_map(
			static fn(array $node): ?string => isset($node['blockId']) ? (string)$node['blockId'] : null,
			array_filter((array)($snapshot['nodes'] ?? []), 'is_array'),
		)));

		return $this->pendingTaskProvider->listForRun((int)$session->getUserId(), $workflowId, $canvasBlockIds);
	}

	/** The plan a protected run stores names its nodes by the aliases of its snapshot alone, with no title. */
	private static function aliasSummary(RunSummary $summary, array $snapshot): array
	{
		return self::mapSummaryItems($summary->toArray(), static function (array $item) use ($snapshot): ?array {
			$path = array_map(
				static fn($name): ?string => TestRunNodeSnapshotRepository::alias($snapshot, (string)$name),
				(array)($item['activityPath'] ?? []),
			);

			return $path === [] || in_array(null, $path, true)
				? null
				: ['activityPath' => $path, 'targets' => $item['targets'] ?? [], 'reason' => $item['reason'] ?? '']
					+ self::decisionKeysOf($item);
		});
	}

	private function storedSummaryOf(DebugSession $session, ?array $snapshot): ?RunSummary
	{
		$stored = $session->getMetadata()['summary'] ?? null;
		if (!is_array($stored) || $snapshot === null)
		{
			return null;
		}

		$resolveItem = static function (array $item) use ($snapshot): ?array {
			$path = array_map(
				static fn($alias): ?string => TestRunNodeSnapshotRepository::nameOf($snapshot, (string)$alias),
				(array)($item['activityPath'] ?? []),
			);
			if ($path === [] || in_array(null, $path, true))
			{
				return null;
			}

			return [
				'activityPath' => $path,
				'activityRef' => ['blockId' => $path[0]],
				'title' => (string)$snapshot['nodes'][end($item['activityPath'])]['displayLabel'],
				'targets' => (array)($item['targets'] ?? []),
				'reason' => (string)($item['reason'] ?? ''),
			] + self::decisionKeysOf($item);
		};

		return RunSummary::fromArray(self::mapSummaryItems($stored, $resolveItem));
	}

	/** @return array{reasonCode?: string, portId?: string} */
	private static function decisionKeysOf(array $item): array
	{
		return array_filter(
			[
				'reasonCode' => DecisionReason::isKnown($item['reasonCode'] ?? null) ? $item['reasonCode'] : null,
				'portId' => is_string($item['portId'] ?? null) ? $item['portId'] : null,
			],
			static fn(?string $value): bool => $value !== null,
		);
	}

	/** @param callable(array): ?array $mapItem the item to keep, or null to drop it */
	private static function mapSummaryItems(array $summary, callable $mapItem): array
	{
		return array_map(
			static fn($items): array => array_values(array_filter(array_map(
				static fn($item): ?array => is_array($item) ? $mapItem($item) : null,
				is_array($items) ? $items : [],
			))),
			$summary,
		);
	}

	private function nodeSnapshotOf(DebugSession $session): ?array
	{
		return $session->usesTestRunSideEffectsPolicy()
			? ($session->getNodeSnapshot() ?? (new TestRunNodeSnapshotRepository())->find((int)$session->getId()))
			: null;
	}

	private function triggerBlockIdOf(DebugSession $session, ?array $snapshot): string
	{
		return (string)($snapshot['triggerName'] ?? $session->getMetadata()['blockId'] ?? '');
	}

	/**
	 * @return array{
	 *     error: ?ErrorCode,
	 *     errorData: mixed,
	 *     draft: ?array,
	 *     node: ?array,
	 *     templateDocumentType: ?array,
	 *     documentType: ?array,
	 *     documentSource: ?DocumentSource,
	 * }
	 */
	private function resolveNode(
		int $userId,
		int $templateId,
		string $blockId,
		bool $requireDocumentSource = true,
	): array
	{
		$resolved = [
			'error' => null,
			'errorData' => null,
			'draft' => null,
			'node' => null,
			'templateDocumentType' => null,
			'documentType' => null,
			'documentSource' => null,
		];

		$templateDocumentType = $this->checkTemplate($templateId);
		if ($templateDocumentType instanceof ErrorCode)
		{
			$resolved['error'] = $templateDocumentType;

			return $resolved;
		}

		$active = $this->closeOverRuns($this->listOpenRuns($userId, $templateId))[0] ?? null;
		if ($active !== null)
		{
			$resolved['error'] = ErrorCode::ActiveRunExists;
			$resolved['errorData'] = $this->summaryOf($active)->toArray();

			return $resolved;
		}

		$draft = WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId);
		if ($draft === null)
		{
			$resolved['error'] = ErrorCode::DraftNotFound;

			return $resolved;
		}

		$node = $this->findTriggerNode($draft, $blockId);
		if ($node === null)
		{
			$resolved['error'] = ErrorCode::TriggerNotSupported;

			return $resolved;
		}

		$documentType = ServiceContainer::instance()->getComplexActivityService()->getConditionDocumentTypeForNode(
			(string)$node['Type'],
			is_array($node['Properties'] ?? null) ? $node['Properties'] : [],
		) ?? $templateDocumentType;
		$documentType = array_values($documentType);
		$documentSource = $this->documentSourceResolver->resolveForNode($node, $documentType, $this->describeNode);

		if (
			($requireDocumentSource && !$documentSource->isAvailable())
			|| (
				!$documentSource->needsDocument
				&& !$documentSource->emptyDocumentOutputs
				&& $this->hasDocumentOutput($node)
			)
		)
		{
			$resolved['error'] = ErrorCode::DocumentSourceUnavailable;

			return $resolved;
		}

		$resolved['draft'] = $draft;
		$resolved['node'] = $node;
		$resolved['templateDocumentType'] = $templateDocumentType;
		$resolved['documentType'] = $documentType;
		$resolved['documentSource'] = $documentSource;

		return $resolved;
	}

	/**
	 * A draft is saved unchecked, so before any of it runs it passes the check the publication makes, as the
	 * user of the run: a user who may not publish an action may not run it either.
	 *
	 * @return Error[]
	 */
	private function validateDraft(int $userId, array $draft, array $templateDocumentType): array
	{
		$loader = \CBPWorkflowTemplateLoader::getLoader();
		$user = new \CBPWorkflowTemplateUser($userId);
		$activityNames = [];
		$errors = [];
		$templateBlockValues = (new \Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockWriteService())
			->createValueService((int)($draft['TEMPLATE_ID'] ?? 0), $draft['TEMPLATE_DATA']['TEMPLATE'],
				array_replace($draft['TEMPLATE_DATA'], ['DOCUMENT_TYPE' => $templateDocumentType]));

		foreach ($draft['TEMPLATE_DATA']['TEMPLATE'] as $rootActivity)
		{
			$validationErrors = $loader->validateTemplate(
				$rootActivity,
				$user,
				$activityNames,
				true,
				$templateDocumentType,
				$templateBlockValues,
			);

			foreach ($validationErrors as $error)
			{
				$errors[] = new Error(trim((string)$error['message']), $error['code'] ?? 0);
			}
		}

		return $errors;
	}

	private function findTriggerNode(array $draft, string $blockId): ?array
	{
		$template = $draft['TEMPLATE_DATA']['TEMPLATE'] ?? [];
		if (!is_array($template))
		{
			return null;
		}

		$node = \CBPWorkflowTemplateLoader::findActivityByName($template, $blockId);

		return is_array($node) && $this->isTrigger((string)($node['Type'] ?? '')) ? $node : null;
	}

	/** The substitution of outputs is written in {@see BaseTrigger}, so a wider kind of trigger is refused. */
	private function isTrigger(string $type): bool
	{
		if ($type === '' || !\CBPRuntime::getRuntime()->includeActivityFile($type))
		{
			return false;
		}

		return is_subclass_of('CBP' . $type, BaseTrigger::class);
	}

	/**
	 * A saved value is offered while it still parses by its field; otherwise the field starts as the resolver says.
	 *
	 * @param string[] $timeNames the outputs the run enters as a moment
	 * @return FieldDescription[]
	 */
	private function describeFields(
		array $documentType,
		array $properties,
		array $savedValues,
		InitialValueResolver $initialValues,
		array $timeNames = [],
	): array
	{
		$timeNames = array_flip($timeNames);
		$fields = [];

		foreach ($properties as $name => $property)
		{
			$saved = $savedValues[$name] ?? null;
			$hasSaved = !\CBPHelper::isEmptyValue($saved)
				&& $this->normalizeValues($documentType, [$name => $property], [$name => $saved])->isSuccess();
			$initial = $initialValues->resolve($property, $hasSaved, $saved);

			$fields[] = new FieldDescription(
				name: (string)$name,
				title: (string)($property['Name'] ?? $name),
				property: $property,
				value: $initial['value'],
				valueSource: $initial['source'],
				inputMode: isset($timeNames[$name]) ? 'time' : '',
			);
		}

		return $fields;
	}

	/**
	 * The button lives in the new designer alone, and the same holds for a call made past it.
	 *
	 * @return ErrorCode|array the refusal or the document type of the template
	 */
	private function checkTemplate(int $templateId): ErrorCode|array
	{
		$template = WorkflowTemplateTable::getByPrimary(
			$templateId,
			['select' => ['TYPE', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE']],
		)->fetchObject();

		if ($template === null)
		{
			return ErrorCode::DraftNotFound;
		}

		if ($template->getType() !== WorkflowTemplateType::Nodes->value)
		{
			return ErrorCode::TriggerNotSupported;
		}

		return $template->getDocumentComplexType();
	}

	private function resolveReturnValues(array $node, array $properties, array $documentId, int $userId): array
	{
		$triggerClass = $this->getTriggerClass($node);
		$resolvedNames = array_flip($triggerClass::getTestRunResolvedReturnNames());

		return array_filter(
			$triggerClass::resolveTestRunReturnValues($documentId, $userId),
			static fn(string|int $name): bool => isset($resolvedNames[$name], $properties[$name]),
			ARRAY_FILTER_USE_KEY,
		);
	}

	/** @return class-string<BaseTrigger> of a node {@see self::findTriggerNode()} has accepted */
	private function getTriggerClass(array $node): string
	{
		return 'CBP' . $node['Type'];
	}

	private function hasDocumentOutput(array $node): bool
	{
		foreach (\CBPRuntime::getRuntime()->getActivityReturnProperties($node) as $property)
		{
			if ($this->isDocumentProperty($property))
			{
				return true;
			}
		}

		return false;
	}

	/** @return array<string, array> */
	public static function keepFieldsTheFormCanFill(array $documentType, array $fields): array
	{
		return ReplayFieldSchema::keepFieldsTheFormCanFill($documentType, $fields);
	}

	/**
	 * Data: `values` of the document as the create activity parses and externalizes them. The errors naming
	 * a field refuse the start with the names; the rest refuse it with the message of the first one.
	 *
	 * @param class-string $createActivityClass
	 */
	private function parseByCreateActivity(string $createActivityClass, array $documentType, array $formValues): Result
	{
		$parsed = $createActivityClass::parseTestRunDocumentValues($documentType, $formValues);
		$errors = is_array($parsed['errors'] ?? null) ? $parsed['errors'] : [];
		if (!array_is_list($errors))
		{
			$errors = [$errors];
		}

		$result = new Result();
		if ($errors === [])
		{
			return $result->setData(['values' => is_array($parsed['fields'] ?? null) ? $parsed['fields'] : []]);
		}

		$fieldNames = [];
		foreach ($errors as $error)
		{
			$fieldName = is_array($error) ? ($error['parameter'] ?? null) : null;
			if (is_string($fieldName) && $fieldName !== '')
			{
				$fieldNames[] = $fieldName;
			}
		}

		if ($fieldNames !== [])
		{
			return $result->addError(ErrorCode::InvalidValues->createError(['fields' => array_values(array_unique($fieldNames))]));
		}

		$message = trim((string)($errors[0]['message'] ?? ''));

		return $result->addError(ErrorCode::InvalidValues->createError(message: $message === '' ? null : $message));
	}

	/**
	 * A created document is kept when the run fails later: the user sees the document the run was made on.
	 *
	 * @return array|Error the complex id of the document of the run
	 */
	private function obtainDocumentId(
		StartRequest $request,
		array $documentType,
		array $documentFields,
		string $workflowId,
	): array|Error
	{
		if ($request->documentSource === DocumentSource::NONE)
		{
			return Workflow::getComplexId($workflowId);
		}

		if ($request->documentSource === DocumentSource::SELECT)
		{
			return $this->findSelectedDocumentId($request->userId, $request->documentId, $documentType)
				?? ErrorCode::DocumentNotFound->createError();
		}

		if ($documentFields === [])
		{
			return new Error(
				Loc::getMessage('BIZPROC_PUBLIC_SERVICE_TEST_RUN_ERROR_DOCUMENT_FIELDS_EMPTY') ?? '',
				ErrorCode::DocumentCreateFailed->value,
			);
		}

		try
		{
			$createdId = NewDocumentScope::run(
				static fn(): mixed => \CBPRuntime::getRuntime()->getDocumentService()->createTestDocument(
					$documentType,
					$documentFields,
					$request->userId,
				),
			);
		}
		catch (Throwable $exception)
		{
			(new LoggerFactory())->createById(self::LOGGER_ID)?->error(
				'The module of the document failed to create a test document: {message}',
				['message' => $exception->getMessage(), 'documentType' => $documentType, 'exception' => $exception],
			);

			return ErrorCode::DocumentCreateFailed->createError(message: $this->messageOfTheModule($exception));
		}

		if (!(is_int($createdId) || is_string($createdId)) || \CBPHelper::isEmptyValue($createdId))
		{
			return ErrorCode::DocumentCreateFailed->createError();
		}

		return [$documentType[0], $documentType[1], (string)$createdId];
	}

	/**
	 * A module tells the user why a document is refused by the message of a plain exception; a system exception
	 * and an engine error speak to a developer and are not shown. The message comes as HTML and leaves as plain text.
	 */
	private function messageOfTheModule(Throwable $exception): ?string
	{
		if (!$exception instanceof \Exception || $exception instanceof SystemException)
		{
			return null;
		}

		$text = strip_tags(html_entity_decode($exception->getMessage(), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		$message = trim((string)preg_replace('/\s+/u', ' ', $text));

		return $message === '' ? null : $message;
	}

	/** The id is given back the way the selector gave it, for the selector to show it selected. */
	private function findSavedDocumentId(int $userId, array $savedDocument, array $documentType): ?string
	{
		$documentId = $savedDocument['documentId'] ?? null;
		if (!is_scalar($documentId))
		{
			return null;
		}

		$documentId = (string)$documentId;

		return $this->findSelectedDocumentId($userId, $documentId, $documentType) === null ? null : $documentId;
	}

	/** Missing, of another type and one the user may not read are told apart by nobody. */
	private function findSelectedDocumentId(int $userId, ?string $selectedId, array $documentType): ?array
	{
		if (\CBPHelper::isEmptyValue($selectedId))
		{
			return null;
		}

		$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		try
		{
			$documentId = $documentService->normalizeDocumentId(
				[$documentType[0], $documentType[1], $selectedId],
				(string)$documentType[2],
			);

			$isRunnable = $documentService->isDocumentExists($documentId)
				&& $documentService->getDocumentType($documentId) === $documentType
				&& (new ManualStartAccessService())->canReadDocument($userId, $documentType, $documentId);
		}
		catch (Throwable)
		{
			return null;
		}

		return $isRunnable ? $documentId : null;
	}

	/**
	 * Data: `values` by the name of the output. A value that does not parse, or a required one left empty when
	 * `$refusesEmptyRequired` asks it, refuses the start with the names of such outputs in the order of the form.
	 */
	private function normalizeValues(
		array $documentType,
		array $properties,
		array $values,
		bool $refusesEmptyRequired = false,
	): Result
	{
		$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		$normalized = [];
		$invalidFields = [];

		foreach ($properties as $name => $property)
		{
			if (\CBPHelper::isEmptyValue($values[$name] ?? null))
			{
				if ($refusesEmptyRequired && !empty($property['Required']))
				{
					$invalidFields[] = (string)$name;
				}

				continue;
			}

			$fieldErrors = [];
			$normalized[$name] = $documentService->getFieldInputValue(
				$documentType,
				$property,
				$name,
				[$name => $values[$name]],
				$fieldErrors,
			);

			if (!empty($fieldErrors))
			{
				$invalidFields[] = (string)$name;
			}
		}

		$result = new Result();
		if (!empty($invalidFields))
		{
			return $result->addError(ErrorCode::InvalidValues->createError(['fields' => $invalidFields]));
		}

		return $result->setData(['values' => $normalized]);
	}

	private function isDocumentProperty(array $property): bool
	{
		return ($property['Type'] ?? '') === FieldType::DOCUMENT;
	}
}
