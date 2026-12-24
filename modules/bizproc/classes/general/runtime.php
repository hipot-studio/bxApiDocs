<?php

use Bitrix\Bizproc;
use Bitrix\Bizproc\Debugger\Workflow\DebugWorkflow;
use Bitrix\Bizproc\Internal\Entity\Workflow\TemplateContext;
use Bitrix\Bizproc\Internal\Entity\Workflow\TestRunContext;
use Bitrix\Bizproc\Internal\Entity\Workflow\LastValuesContext;
use Bitrix\Bizproc\Internal\Service\LastValues\RuntimeIntegration;
use Bitrix\Bizproc\Internal\Entity\WorkflowTemplate\VersionChoice;
use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Bizproc\Internal\Service\Debugger\DebugSessionServiceInterface;
use Bitrix\Bizproc\Internal\Service\Debugger\NodeDataCollector;
use Bitrix\Bizproc\Internal\Service\Debugger\NodePropertyClassifier;
use Bitrix\Bizproc\Internal\Service\Debugger\NodeValueIssueDetector;
use Bitrix\Bizproc\Internal\Service\Debugger\TraceValueNormalizer;
use Bitrix\Bizproc\Internal\Service\Pilot\PilotStartDiagnosticsWriter;
use Bitrix\Bizproc\Internal\Service\ProcessControl\LoopGuardHolder;
use Bitrix\Bizproc\Internal\Service\ProcessControl\LoopGuardScope;
use Bitrix\Bizproc\Internal\Service\ProcessControl\RunStarted\RunStartedCapture;
use Bitrix\Bizproc\Public\Activity\Interface\MissingAdditionalResultProvider;
use Bitrix\Bizproc\Public\Service\Analytics\AnalyticsReporter;
use Bitrix\Bizproc\Public\Service\WorkflowTemplate\PilotVersionResolver;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Main;

/**
 * Workflow runtime.
 *
 * @method \CBPSchedulerService getSchedulerService()
 * @method \CBPStateService getStateService()
 * @method \CBPTrackingService getTrackingService()
 * @method \CBPTaskService getTaskService()
 * @method \CBPHistoryService getHistoryService()
 * @method \CBPDocumentService getDocumentService()
 * @method Bizproc\Service\Analytics getAnalyticsService()
 * @method Bizproc\Service\User getUserService()
 * @method Bizproc\Service\AiDescription getAiDescriptionService()
 */
class CBPRuntime
{
	use Bizproc\Activity\Mixins\ActivityDescriptionBuilder;
	use Bizproc\Activity\Mixins\ActivityFilterChecker;

	public const EXCEPTION_CODE_INSTANCE_TARIFF_LIMIT_EXCEED = 402;
	public const EXCEPTION_CODE_INSTANCE_NOT_FOUND = 404;
	public const EXCEPTION_CODE_INSTANCE_LOCKED = 423;
	public const EXCEPTION_CODE_INSTANCE_TERMINATED = 499;

	public const REST_ACTIVITY_PREFIX = 'rest_';

	public const ACTIVITY_API_VERSION = 4;

	private $isStarted = false;
	/** @var CBPRuntime $instance*/
	private static $instance;
	private static $featuresCache = [];

	private array $services = [];
	private $debugServices = [];
	private array $workflows = [];
	/** @var array<string, array> Condition activities by document type {@see self::searchConditionActivities()} */
	private array $conditionActivities = [];
	/** @var array<string, array<string, true>> Activities on disk known not to be conditions, by document type */
	private array $nonConditionCodes = [];
	private $workflowChains = [];
	private DebugSessionServiceInterface|null $debugSessionService = null;
	private ?NodeDataCollector $nodeDataCollector = null;
	private ?PilotVersionResolver $pilotVersionResolver = null;
	private ?PilotStartDiagnosticsWriter $pilotStartDiagnosticsWriter = null;

	/*********************  SINGLETON PATTERN  **************************************************/

	/**
	 * Private constructor prevents from instantiating this class. Singleton pattern.
	 */
	private function __construct()
	{
		$this->workflows = [];
		$this->services = [
			'SchedulerService' => null,
			'StateService' => null,
			'TrackingService' => null,
			'TaskService' => null,
			'HistoryService' => null,
			'DocumentService' => null,
			'AnalyticsService' => null,
			'UserService' => null,
			'AiDescriptionService' => null,
		];
	}

	public function makeDebugger(): DebugSessionServiceInterface
	{
		$this->debugSessionService ??= \Bitrix\Bizproc\Internal\Container::getDebugSessionService();

		return $this->debugSessionService;
	}

	/** Null while no session is current, so a workflow run outside of one traces nowhere. */
	public function getDebugSessionService(): ?DebugSessionServiceInterface
	{
		return $this->debugSessionService?->findDebugSession() === null ? null : $this->debugSessionService;
	}

	/**
	 * Collector of the data of a node for the debug journal, or null while no session is current: that is the
	 * single gate of the whole collection, and outside a session not one service of it is built.
	 * Engine callers pass the executing workflow ID so another workflow cannot collect into the current session.
	 *
	 * The meaningful cut of the values belongs to the normalizer of the traces; while it is absent the values
	 * reach the journal as they were computed.
	 */
	public function getNodeDataCollector(?string $workflowId = null): ?NodeDataCollector
	{
		$debugSessionService = $this->getDebugSessionService();
		if (
			$debugSessionService === null
			|| ($workflowId !== null && $debugSessionService->findDebugSession()?->getWorkflowId() !== $workflowId)
		)
		{
			return null;
		}

		return $this->nodeDataCollector ??= new NodeDataCollector(
			$debugSessionService,
			new NodePropertyClassifier(),
			new NodeValueIssueDetector(),
			class_exists(TraceValueNormalizer::class) ? new TraceValueNormalizer() : null,
		);
	}

	/**
	 * Static method returns runtime object. Singleton pattern.
	 *
	 * @return CBPRuntime
	 */
	public static function getRuntime()
	{
		if (!isset(self::$instance))
		{
			$c = __CLASS__;
			self::$instance = new $c();
			self::$instance->startRuntime();
		}

		return self::$instance;
	}

	public function __clone()
	{
		trigger_error('Clone in not allowed.', E_USER_ERROR);
	}

	public function __call($name, $arguments)
	{
		if (preg_match('|^get([a-z]+)service$|i', $name, $matches))
		{
			return $this->GetService($matches[1] . 'Service');
		}

		throw new Main\SystemException("Unknown method `{$name}`");
	}

	/**
	 * Method checks if feature is enabled.
	 * @param string $featureName Feature name. Checks default if empty.
	 * @return bool
	 */
	public static function isFeatureEnabled($featureName = '')
	{
		$featureName = (string)$featureName;
		if ($featureName === '')
		{
			$featureName = 'bizproc';
		}

		if (!isset(static::$featuresCache[$featureName]))
		{
			static::$featuresCache[$featureName] = (
				!Main\Loader::includeModule('bitrix24')
				|| \Bitrix\Bitrix24\Feature::isFeatureEnabled($featureName)
			);
		}

		return static::$featuresCache[$featureName];
	}

	/*********************  START / STOP RUNTIME  **************************************************/

	/**
	 * Public method starts runtime
	 */
	public function startRuntime()
	{
		if ($this->isStarted)
		{
			return;
		}

		$serviceManager = Bizproc\Service\Manager::getInstance();
		foreach ($serviceManager->getAllServiceNames() as $serviceName)
		{
			$compatibleServiceName = mb_strtoupper($serviceName[0]) . mb_substr($serviceName, 1);
			if (!$this->services[$compatibleServiceName])
			{
				$this->services[$compatibleServiceName] = $serviceManager->getService($serviceName);
			}
			if (!isset($this->debugServices[$compatibleServiceName]) && $serviceManager->hasDebugService($serviceName))
			{
				$this->debugServices[$compatibleServiceName] = $serviceManager->getDebugService($serviceName);
			}

			$this->services[$compatibleServiceName]->start($this);
		}

		$this->isStarted = true;
	}

	/**
	 * Public method stops runtime
	 * @deprecated Unused and not actual
	 */
	public function stopRuntime()
	{
		if (!$this->isStarted)
		{
			return;
		}

		foreach ($this->services as $serviceId => $service)
		{
			$service->stop();
		}

		$this->isStarted = false;
	}

	/*******************  PROCESS WORKFLOWS  *********************************************************/

	/**
	 * Creates new workflow instance from the specified template.
	 *
	 * @param int $workflowTemplateId - ID of the workflow template
	 * @param array $documentId - ID of the document
	 * @param mixed $workflowParameters - Optional parameters of the created workflow instance
	 * @param array|null $parentWorkflow - Parent Workflow information.
	 * @param VersionChoice|null $versionChoice - Version of the scheme to execute; chosen by the runtime
	 *     itself when the caller names none.
	 * @param TestRunContext|null $testRunContext - Marks the instance a test run of the template.
	 * @param LastValuesContext|null $lastValuesContext - Capture reserved for the accepted production event.
	 * @return CBPWorkflow
	 * @throws CBPArgumentNullException
	 * @throws CBPArgumentOutOfRangeException
	 * @throws Exception
	 * @throws \Bitrix\Main\ArgumentNullException
	 */
	public function createWorkflow(
		$workflowTemplateId,
		$documentId,
		$workflowParameters = [],
		$parentWorkflow = null,
		?VersionChoice $versionChoice = null,
		?TestRunContext $testRunContext = null,
		?LastValuesContext $lastValuesContext = null,
	)
	{
		$workflowTemplateId = intval($workflowTemplateId);
		if ($workflowTemplateId <= 0)
		{
			throw new Exception("workflowTemplateId");
		}
		if (!is_array($workflowParameters))
		{
			$workflowParameters = [$workflowParameters];
		}
		$workflowParameters = $this->normalizeTemplateWorkflowParameters($workflowTemplateId, $workflowParameters);

		$arDocumentId = CBPHelper::ParseDocumentId($documentId);

		$limit = \Bitrix\Main\Config\Option::get("bizproc", "limit_simultaneous_processes", "0");
		$ignoreLimits = !empty($workflowParameters[CBPDocument::PARAM_IGNORE_SIMULTANEOUS_PROCESSES_LIMIT]);
		if (!$ignoreLimits && intval($limit) > 0)
		{
			if (CBPStateService::CountDocumentWorkflows($documentId) >= $limit)
			{
				throw new Exception(GetMessage("BPCGDOC_LIMIT_SIMULTANEOUS_PROCESSES", ["#NUM#" => $limit]));
			}
		}
		unset($workflowParameters[CBPDocument::PARAM_IGNORE_SIMULTANEOUS_PROCESSES_LIMIT]);

		if (!$this->isStarted)
		{
			$this->StartRuntime();
		}

		$workflowId = $workflowParameters[CBPDocument::PARAM_PRE_GENERATED_WORKFLOW_ID] ?? null;
		if (!static::isValidWorkflowId($workflowId))
		{
			$workflowId = static::generateWorkflowId();
			unset($workflowParameters[CBPDocument::PARAM_PRE_GENERATED_WORKFLOW_ID]);
		}

		if ($parentWorkflow)
		{
			$this->addWorkflowToChain($workflowId, $parentWorkflow);
			if ($this->checkWorkflowRecursion($workflowId, $workflowTemplateId))
			{
				throw new Exception(GetMessage("BPCGDOC_WORKFLOW_RECURSION_LOCK"));
			}
		}

		$workflow = new CBPWorkflow($workflowId, $this);

		$loader = CBPWorkflowTemplateLoader::GetLoader();

		$versionChoice ??= $this->chooseTemplateVersion(
			$workflowTemplateId,
			$workflowParameters,
			$workflowId,
			!empty($parentWorkflow),
		);

		/** @var CBPCompositeActivity $rootActivity */
		[$rootActivity, $workflowVariablesTypes, $workflowParametersTypes] = $versionChoice->executableFields === null
			? $loader->LoadWorkflow($workflowTemplateId)
			: $loader->loadWorkflowFromArray($versionChoice->executableFields)
		;
		$workflowParameters = $this->revalidateChangedVersionParameters(
			$workflowParameters,
			$workflowParametersTypes,
			$arDocumentId,
		);
		foreach ($workflowParametersTypes as $parameterName => $parametersProperty)
		{
			if (!array_key_exists($parameterName, $workflowParameters))
			{
				$workflowParameters[$parameterName] = $parametersProperty['Default'] ?? null;
			}
		}

		if (!$rootActivity)
		{
			throw new Exception("EmptyRootActivity");
		}

		if ($versionChoice->carriesOwnConstants)
		{
			$rootActivity->setConstantsTypes($versionChoice->executableFields['CONSTANTS'] ?? []);
		}

		foreach(GetModuleEvents("bizproc", "OnCreateWorkflow", true)  as $arEvent)
		{
			ExecuteModuleEventEx($arEvent, [$workflowTemplateId, $documentId, &$workflowParameters, $workflowId]);
		}

		// indirect starts (the automation of a document, the delayed queue) get the marker of a handler as well;
		// a parameter of that name declared by the chosen version is its own and is never the marker
		$isLoopGuardDeclared = array_key_exists(CBPDocument::PARAM_PROCESS_CONTROL_GUARD, $workflowParametersTypes);
		if ($rootActivity instanceof LoopGuardHolder)
		{
			$rootActivity->setLoopGuardMark($this->resolveLoopGuardMark($workflowParameters, $isLoopGuardDeclared));
		}
		else
		{
			$loopOrigin = LoopGuardScope::getCurrentOrigin();
			$givenLoopOrigin = $workflowParameters[CBPDocument::PARAM_PROCESS_CONTROL_GUARD] ?? null;
			if ($loopOrigin !== null && ($givenLoopOrigin === null || $givenLoopOrigin === '') && !$isLoopGuardDeclared)
			{
				$workflowParameters[CBPDocument::PARAM_PROCESS_CONTROL_GUARD] = $loopOrigin;
			}
		}

		$workflow->initialize($rootActivity, $arDocumentId, $workflowParameters, $workflowVariablesTypes, $workflowParametersTypes, $workflowTemplateId);

		$rootActivity->setTestRunContext($testRunContext);
		RuntimeIntegration::bind($rootActivity, $lastValuesContext, $this, $workflowId);

		$starterUserId = static::starterUserIdOf($workflowParameters);

		// one start is one moment: read twice, the state and the diagnostics of the same start would
		// belong to different calendar days at midnight
		$startedAt = new Main\Type\DateTime();

		$this->getStateService()->addWorkflow(
			$workflowId,
			$workflowTemplateId,
			$arDocumentId,
			$starterUserId,
			$startedAt,
		);
		$this->getPilotStartDiagnosticsWriter()->record($workflowId, $versionChoice, $startedAt);
		// the event of the created run is taken now, from memory, and goes out only once the start is accepted
		$workflow->holdRunStartedMessage(
			(new RunStartedCapture())->capture(
				$workflow,
				$workflowParameters,
				is_array($parentWorkflow) ? $parentWorkflow : null,
				$startedAt,
			)
		);

		// Statistics derived from a start never break that start, so the guard covers the decision and the
		// loading of the counter class too, not only the write the counter guards inside itself.
		try
		{
			if (static::isCountableStart($rootActivity))
			{
				(new Bizproc\Internal\Service\AutomationStat\StartCounter())->record(
					$workflowTemplateId,
					new Main\Type\DateTime(),
				);
				AnalyticsReporter::get()->workflowStarted(
					$rootActivity,
					$workflowTemplateId,
					$workflowId,
					$starterUserId,
				);
			}
		}
		catch (Throwable)
		{
			// the counter and the reporter log everything they can reach on their own
		}

		$this->workflows[$workflowId] = $workflow;

		return $workflow;
	}

	/**
	 * Only a start that says something about the automation the portal really runs is counted. A debug run
	 * and a test run go by the same template as the production one: one is a developer stepping through the
	 * scheme, the other a trigger whose outputs the employee typed into a form.
	 *
	 * The debug mark is taken from the event type of the start - the value the persister stores as
	 * STARTED_EVENT_TYPE and {@see WorkflowInstanceTable::isDebugWorkflow()} reads back. The instance built
	 * here is never a DebugWorkflow, so its own flag would answer nothing.
	 *
	 * A start outside the automations of the new editor is not counted either: the metric sums the buckets
	 * of TYPE = Nodes templates and can never widen, so a bucket for a CRM robot or for a template of the
	 * old engine is a write on the path of every start that nothing will ever read. The type is taken from
	 * the root node of the scheme already loaded here and costs no query: it is the very mark
	 * {@see \CBPWorkflowTemplateLoader::getTemplateType()} writes TYPE by when the template is saved.
	 *
	 * The area the metric reads is narrower still - Nodes templates with an empty SYSTEM_CODE - so the buckets
	 * of a system template of an AI agent are written here and read by nobody. The system code is not in the
	 * scheme loaded for the start and asking for it would cost a query on the path of every start, so the
	 * writing side stays the wider one and the cleanup takes those rows away after 8 portal days.
	 */
	private static function isCountableStart(CBPActivity $rootActivity): bool
	{
		return
			$rootActivity->getType() === NodesToTemplate::ROOT_NODE_TYPE
			&& $rootActivity->getDocumentEventType() !== CBPDocumentEventType::Debug
			&& $rootActivity->getTestRunContext() === null
		;
	}

	private function normalizeTemplateWorkflowParameters(int $workflowTemplateId, array $workflowParameters): array
	{
		$templateParameters = $workflowParameters[$workflowTemplateId] ?? null;
		if (!is_array($templateParameters))
		{
			return $workflowParameters;
		}

		unset($workflowParameters[$workflowTemplateId]);

		return array_replace($workflowParameters, $templateParameters);
	}

	/**
	 * The mark of the chain of a run being created, see {@see LoopGuardHolder}: the handler at the start of the
	 * chain, or an empty string for a run outside any chain.
	 */
	private function resolveLoopGuardMark(array $workflowParameters, bool $isLoopGuardDeclared): string
	{
		// inside the turn of a run the frame decides: a value given by the caller is not taken for the marker
		if (LoopGuardScope::isActive())
		{
			return LoopGuardScope::getCurrentOrigin() ?? '';
		}

		$givenOrigin = $workflowParameters[CBPDocument::PARAM_PROCESS_CONTROL_GUARD] ?? null;

		return !$isLoopGuardDeclared && is_string($givenOrigin) ? $givenOrigin : '';
	}

	/**
	 * Which version of the template acts for the employee starting it.
	 */
	private function chooseTemplateVersion(
		int $workflowTemplateId,
		array $workflowParameters,
		string $workflowId,
		bool $isChildWorkflow,
	): VersionChoice
	{
		$surface = static::manualStartSurfaceOf($workflowParameters);

		return $this->getPilotVersionResolver()->resolve(
			$workflowTemplateId,
			static::starterUserIdOf($workflowParameters),
			$surface,
			$isChildWorkflow || ($surface === null && static::isAutomaticStart($workflowParameters)),
			$workflowId,
		);
	}

	private function getPilotVersionResolver(): PilotVersionResolver
	{
		return $this->pilotVersionResolver ??= new PilotVersionResolver();
	}

	private function getPilotStartDiagnosticsWriter(): PilotStartDiagnosticsWriter
	{
		return $this->pilotStartDiagnosticsWriter ??= new PilotStartDiagnosticsWriter(
			Main\Application::getInstance()->getManagedCache(),
		);
	}

	private function revalidateChangedVersionParameters(
		array $workflowParameters,
		array $templateParameters,
		array $documentId,
	): array
	{
		$preparedToken = $workflowParameters[VersionChoice::PARAMETER_SCHEMA_TOKEN] ?? null;
		unset($workflowParameters[VersionChoice::PARAMETER_SCHEMA_TOKEN]);

		if (
			!is_string($preparedToken)
			|| hash_equals(VersionChoice::parameterSchemaToken($templateParameters), $preparedToken)
		)
		{
			return $workflowParameters;
		}

		$documentType = $this->getDocumentService()->GetDocumentType($documentId);
		if (!is_array($documentType))
		{
			throw new Exception('Unable to resolve workflow document type');
		}

		$errors = [];
		$validatedParameters = CBPWorkflowTemplateLoader::checkWorkflowParameters(
			$templateParameters,
			$workflowParameters,
			$documentType,
			$errors,
		);
		if ($errors)
		{
			throw new CBPWorkflowTemplateValidationException(
				implode('. ', array_column($errors, 'message')),
				$errors,
			);
		}

		return array_replace($workflowParameters, $validatedParameters);
	}

	private static function manualStartSurfaceOf(array $workflowParameters): ?string
	{
		$surface = $workflowParameters[CBPDocument::PARAM_MANUAL_START_SURFACE] ?? null;
		$surface = is_string($surface) ? trim($surface) : '';

		return $surface === '' ? null : $surface;
	}

	/**
	 * A start the portal performs on its own: a document event, an automation, a script or a trigger.
	 * Such a start asks no question about the version and, unlike a manual start that lost its mark,
	 * is no case for the diagnostics either: otherwise every robot of the portal would leave a record
	 * behind.
	 *
	 * A start carrying the mark stays a manual one whatever its event type: the manual start by a
	 * trigger button of the scheme runs the event scenario.
	 */
	private static function isAutomaticStart(array $workflowParameters): bool
	{
		$eventType = (int)($workflowParameters[CBPDocument::PARAM_DOCUMENT_EVENT_TYPE] ?? CBPDocumentEventType::None);

		return $eventType !== CBPDocumentEventType::None && $eventType !== CBPDocumentEventType::Manual;
	}

	private static function starterUserIdOf(array $workflowParameters): int
	{
		if (!isset($workflowParameters[CBPDocument::PARAM_TAGRET_USER]))
		{
			return 0;
		}

		return (int)CBPHelper::stripUserPrefix($workflowParameters[CBPDocument::PARAM_TAGRET_USER]);
	}

	public function createDebugWorkflow(int $templateId, array $documentId, $workflowParameters = [])
	{
		$complexDocumentId = CBPHelper::ParseDocumentId($documentId);

		$workflowId = $workflowParameters[CBPDocument::PARAM_PRE_GENERATED_WORKFLOW_ID] ?? null;
		if (!static::isValidWorkflowId($workflowId))
		{
			$workflowId = static::generateWorkflowId();
			unset($workflowParameters[CBPDocument::PARAM_PRE_GENERATED_WORKFLOW_ID]);
		}

		$workflow = new DebugWorkflow($workflowId, $this);

		$loader = CBPWorkflowTemplateLoader::GetLoader();

		[$rootActivity, $workflowVariablesTypes, $workflowParametersTypes] = $loader->LoadWorkflow(
			$templateId,
			withAnalyticsContext: false,
		);

		if (is_null($rootActivity))
		{
			throw new Exception('Empty root activity');
		}

		foreach(GetModuleEvents("bizproc", "OnCreateWorkflow", true)  as $arEvent)
		{
			ExecuteModuleEventEx($arEvent, [$templateId, $documentId, &$workflowParameters, $workflowId]);
		}

		$workflow->Initialize(
			$rootActivity,
			$complexDocumentId,
			$workflowParameters,
			$workflowVariablesTypes,
			$workflowParametersTypes,
			$templateId,
		);

		$starterUserId = 0;
		if (isset($workflowParameters[CBPDocument::PARAM_TAGRET_USER]))
		{
			$starterUserId = intval(mb_substr($workflowParameters[CBPDocument::PARAM_TAGRET_USER], mb_strlen("user_")));
		}

		$this
			->GetService("StateService")
			->AddWorkflow($workflowId, $templateId, $complexDocumentId, $starterUserId)
		;

		$this->workflows[$workflowId] = $workflow;

		return $workflow;
	}

	/**
	 * Returns existing workflow instance by its ID
	 *
	 * @param string $workflowId ID of the workflow instance.
	 * @param bool $silent
	 * @return CBPWorkflow
	 * @throws Exception
	 */
	public function getWorkflow($workflowId, $silent = false)
	{
		if ($workflowId == '')
		{
			throw new Exception("workflowId");
		}

		if (!$this->isStarted)
		{
			$this->StartRuntime();
		}

		if (array_key_exists($workflowId, $this->workflows))
		{
			return $this->workflows[$workflowId];
		}

		$workflow = $this->getWorkflowInstance($workflowId);
		$rootActivity = $workflow->getPersister()->LoadWorkflow($workflowId, $silent);

		if ($rootActivity == null)
		{
			throw new Exception("Empty root activity");
		}

		$workflow->reload($rootActivity);

		$this->workflows[$workflowId] = $workflow;

		return $workflow;
	}

	public function hasWorkflow(string $workflowId): bool
	{
		if (!$workflowId)
		{
			return false;
		}

		return array_key_exists($workflowId, $this->workflows);
	}

	public function getWorkflows(): array
	{
		return $this->workflows;
	}

	protected function getWorkflowInstance(string $workflowId): CBPWorkflow
	{
		if ($this->isInstanceOfLegacyDebugger($workflowId))
		{
			return new DebugWorkflow($workflowId, $this);
		}

		return new CBPWorkflow($workflowId, $this);
	}

	/**
	 * A test run of the designer is started with the debug event type too, so the journal shows it as a debug
	 * one, but it has no state of the legacy debugger for DebugWorkflow to turn its queue with. The run is told
	 * by the context kept in the state of the instance: neither a pause nor a cleared journal takes it away.
	 */
	private function isInstanceOfLegacyDebugger(string $workflowId): bool
	{
		if (!WorkflowInstanceTable::isDebugWorkflow($workflowId))
		{
			return false;
		}

		try
		{
			$rootActivity = CBPWorkflowPersister::GetPersister()->LoadWorkflow($workflowId, true);
		}
		catch (Exception)
		{
			// the load that follows reports the broken instance on its own
			return true;
		}

		return !($rootActivity instanceof CBPActivity) || $rootActivity->getOwnTestRunContext() === null;
	}

	public function onWorkflowStatusChanged($workflowId, $status)
	{
		if (
			$status === \CBPWorkflowStatus::Completed
			|| $status === \CBPWorkflowStatus::Terminated
			|| $status === \CBPWorkflowStatus::Suspended
		)
		{
			unset($this->workflows[$workflowId]);
		}
	}

	public function onDocumentDelete(array $documentId): void
	{
		/** @var CBPWorkflow $workflow */
		foreach ($this->workflows as $workflow)
		{
			if (CBPHelper::isEqualDocument($documentId, $workflow->getDocumentId()))
			{
				$workflow->abandon();
			}
		}
	}

	public static function generateWorkflowId(): string
	{
		return uniqid('', true);
	}

	/**
	 * The only source of truth about the workflow id format: it must match what generateWorkflowId()
	 * produces. Change the two together, and do not repeat the pattern anywhere else.
	 * The D modifier is required: without it $ would also match before a trailing newline.
	 */
	public static function isValidWorkflowId(mixed $workflowId): bool
	{
		return is_string($workflowId) && preg_match('/^[0-9a-f]{13}\d\.\d{8}$/D', $workflowId) === 1;
	}

	/*******************  SERVICES  *********************************************************/

	/**
	 * Returns service instance by its code.
	 *
	 * @param mixed $name - Service code.
	 * @return mixed|CBPSchedulerService|CBPStateService|CBPTrackingService|CBPTaskService|CBPHistoryService|CBPDocumentService|Bizproc\Service\Analytics - Service instance or null if service is not found.
	 */
	public function getService($name)
	{
		if (array_key_exists($name, $this->services))
		{
			return $this->services[$name];
		}

		return null;
	}

	public function getDebugService($name)
	{
		if (array_key_exists($name, $this->debugServices))
		{
			return $this->debugServices[$name];
		}

		return null;
	}

	/**
	 * Adds new service to runtime. Runtime should be stopped.
	 *
	 * @param string $name - Service code.
	 * @param CBPRuntimeService $service - Service object.
	 */
	public function addService($name, CBPRuntimeService $service)
	{
		if ($this->isStarted)
		{
			throw new Exception("Runtime is started");
		}

		$name = trim($name);
		if ($name == '')
		{
			throw new Exception("Service code is empty");
		}
		if (!$service)
		{
			throw new Exception("Service is null");
		}

		if (array_key_exists($name, $this->services))
		{
			throw new Exception("Service is already exists");
		}

		$this->services[$name] = $service;
	}

	/*******************  EVENTS  ******************************************************************/

	/**
	 * Static method transfer event to the specified workflow instance.
	 *
	 * @param mixed $workflowId - ID of the workflow instance.
	 * @param mixed $eventName - Event name.
	 * @param mixed $arEventParameters - Event parameters.
	 */
	public static function sendExternalEvent($workflowId, $eventName, $arEventParameters = []): void
	{
		$workflow = static::getRuntime()->getWorkflow($workflowId);

		if (!self::isRunnableWorkflow($workflow))
		{
			$workflow?->terminateOnResume();

			return;
		}

		if (self::stopExternalModifiedAutomation($workflow))
		{
			return;
		}

		$workflow->sendExternalEvent($eventName, (array)$arEventParameters);
	}

	public static function startDelayedWorkflow(string $workflowId): void
	{
		$workflow = static::getRuntime()->getWorkflow($workflowId);

		if (!self::isRunnableWorkflow($workflow))
		{
			$workflow?->terminateOnResume();

			return;
		}

		if (self::stopExternalModifiedAutomation($workflow))
		{
			return;
		}

		$workflow->resume();
	}

	private static function stopExternalModifiedAutomation(CBPWorkflow $workflow): bool
	{
		$guard = new Bizproc\Automation\Engine\ExternalModifiedTemplateGuard();
		if (!$guard->shouldStopOnResume($workflow))
		{
			return false;
		}

		$guard->writeStopReason($workflow);
		$workflow->terminateOnResume(null, $guard->getStoppedReason());

		return true;
	}

	private static function isRunnableWorkflow(?CBPWorkflow $workflow): bool
	{
		if ($workflow === null)
		{
			return false;
		}

		$stateExists = CBPStateService::exists($workflow->getInstanceId());

		if (!$stateExists)
		{
			return false;
		}

		return $workflow->getDocumentService()->isDocumentExists($workflow->getDocumentId());
	}

	/*******************  UTILITIES  ***************************************************************/

	/**
	 * Includes activity file by activity code.
	 *
	 * @param string $code - Activity code.
	 */
	public function includeActivityFile($code)
	{
		$searcher = Container::instance()->getActivitySearcherService();
		$loadedActivityCode = $searcher->includeActivityFile((string)$code);
		if ($loadedActivityCode)
		{
			return true;
		}

		return false;
	}

	/**
	 * The single point every consumer must use to tell a trigger from an ordinary activity.
	 * The `Trigger` name suffix is not a contract and must not be checked instead.
	 */
	public function isTriggerActivity(string $activityCode): bool
	{
		return Container::instance()->getActivitySearcherService()->isTriggerActivity($activityCode);
	}

	public function getActivityDescription($code, $lang = false): ?array
	{
		if (!is_string($code))
		{
			return null;
		}

		if (!is_string($lang))
		{
			$lang = null;
		}

		$activityDescription = Container::instance()
			->getActivitySearcherService()
			->searchByCode($code, $lang)
		;
		if (!$activityDescription)
		{
			return null;
		}

		if (!$activityDescription->getFilter())
		{
			return $activityDescription->toArray();
		}

		if (
			mb_strpos($activityDescription->getClass() ?? '', static::REST_ACTIVITY_PREFIX) === 0
			&& !$this->checkActivityFilter($activityDescription->getFilter())
		)
		{
			$activityDescription->setExcluded(true);
		}

		return $activityDescription->toArray();
	}

	public function getActivityReturnProperties($codeOrActivity, $lang = false): array
	{
		$activity = null;
		if (is_array($codeOrActivity))
		{
			$activity = $codeOrActivity;
			$codeOrActivity = $activity['Type'];
		}

		$description = $this->GetActivityDescription($codeOrActivity, $lang);
		$props = [];
		if (isset($description['RETURN']) && is_array($description['RETURN']))
		{
			foreach ($description['RETURN'] as $id => $prop)
			{
				$props[$id] = Bizproc\FieldType::normalizeProperty($prop);
			}
		}
		if (isset($description['ADDITIONAL_RESULT']) && is_array($description['ADDITIONAL_RESULT']))
		{
			foreach($description['ADDITIONAL_RESULT'] as $propertyKey)
			{
				$additionalResult = $activity['Properties'][$propertyKey] ?? null;
				if (!is_array($additionalResult) && is_array($activity) && is_string($propertyKey))
				{
					$additionalResult = $this->resolveMissingAdditionalResult(
						(string)$activity['Type'],
						$propertyKey,
						is_array($activity['Properties'] ?? null) ? $activity['Properties'] : [],
					);
				}

				if (is_array($additionalResult))
				{
					foreach ($additionalResult as $id => $prop)
					{
						$props[$id] = Bizproc\FieldType::normalizeProperty($prop);
					}
				}
			}
		}

		return $props;
	}

	private function resolveMissingAdditionalResult(string $activityType, string $propertyKey, array $properties): ?array
	{
		$loadedCode = Container::instance()->getActivitySearcherService()->includeActivityFile($activityType);
		if (!is_string($loadedCode))
		{
			return null;
		}

		$className = 'CBP' . $loadedCode;
		if (!class_exists($className, false) || !$this->hasMissingAdditionalResultMethod($className))
		{
			return null;
		}

		/** @var MissingAdditionalResultProvider $className */
		$result = $className::getMissingAdditionalResult($propertyKey, $properties);

		return is_array($result) ? $result : null;
	}

	/**
	 * Detected by the method name rather than by the interface: activities of other modules declare the method
	 * without `implements`, so that their file still loads with a bizproc version lacking the interface.
	 */
	private function hasMissingAdditionalResultMethod(string $className): bool
	{
		if (!method_exists($className, 'getMissingAdditionalResult'))
		{
			return false;
		}

		$method = new \ReflectionMethod($className, 'getMissingAdditionalResult');

		return $method->isPublic() && $method->isStatic();
	}

	public function includeActivityAiDescriptionFile(string $code): bool
	{
		return
			Container::instance()
				->getActivitySearcherService()
				->includeActivityAiDescriptionFile($code)
		;
	}

	private function loadActivityLocalization($path, $file, $lang = false)
	{
		\Bitrix\Main\Localization\Loc::loadLanguageFile($path . '/' . $file);
	}

	public function getResourceFilePath($activityPath, $filePath)
	{
		$path = str_replace("\\", "/", $activityPath);
		$path = mb_substr($path, 0, mb_strrpos($path, "/") + 1);

		$filePath = str_replace("\\", "/", $filePath);
		$filePath = ltrim($filePath, "/");

		if (file_exists($path . $filePath) && is_file($path . $filePath))
			return [$path . $filePath, $path];
		else
			return null;
	}

	public function executeResourceFile($activityPath, $filePath, $arParameters = [])
	{
		$result = null;
		$path = $this->GetResourceFilePath($activityPath, $filePath);
		if ($path != null)
		{
			ob_start();

			foreach ($arParameters as $key => $value)
				${$key} = $value;

			$this->LoadActivityLocalization($path[1], $filePath);
			include($path[0]);
			$result = ob_get_contents();
			ob_end_clean();
		}

		return $result;
	}

	public function searchActivitiesByType($type, ?array $documentType = null)
	{
		$type = mb_strtolower(trim($type));
		if ($type === '')
		{
			return false;
		}

		$searcher = Container::instance()->getActivitySearcherService();

		$activities
			= $searcher->searchByType($type, $documentType)
				->computeDescriptionFilter($documentType)
		;

		if ($type !== Bizproc\Activity\Enum\ActivityType::CONDITION->value)
		{
			$activities = $activities->sort();
		}

		return $activities->toArray();
	}

	/**
	 * Condition activities, remembered for the process by document type: a search lists the activity folders and
	 * filters by type; it includes each `.description.php` that returns a description once per Searcher instance
	 * while the document type stays the same. Validating a template asks for them in every branching node.
	 * An empty result is not remembered. A repeated search for an unknown code finds a new or fixed activity
	 * folder: the searcher lists the folders on every search and does not remember a description that failed
	 * to load or came out empty.
	 *
	 * @internal For the condition-hosting activities (If-Else, its branches, While).
	 *
	 * @param array $codes Codes the caller is about to look up. One naming an activity that is neither in the
	 *     remembered list nor known not to be a condition - a condition installed later in a long-running
	 *     process - refreshes the list.
	 */
	public function searchConditionActivities(array $codes = [], ?array $documentType = null): array
	{
		$key = $documentType ? json_encode($documentType) : '';
		$codes = array_unique(array_map(static fn($code) => mb_strtolower((string)$code), $codes));

		$activities = $this->conditionActivities[$key] ?? null;
		if ($activities !== null && !$this->hasUnknownActivityCode($key, $codes))
		{
			return $activities;
		}

		$activities
			= $this->searchActivitiesByType(Bizproc\Activity\Enum\ActivityType::CONDITION->value, $documentType)
				?: []
		;
		if (!$activities)
		{
			unset($this->conditionActivities[$key], $this->nonConditionCodes[$key]);

			return [];
		}

		$this->conditionActivities[$key] = $activities;
		foreach ($codes as $code)
		{
			if (!isset($activities[$code]) && $this->isActivityOfOtherType($code))
			{
				$this->nonConditionCodes[$key][$code] = true;
			}
		}

		return $activities;
	}

	/**
	 * Only a description read and naming another type proves a code is no condition: a condition whose
	 * description failed to load must stay searchable, or its validation would be skipped for the process.
	 */
	private function isActivityOfOtherType(string $code): bool
	{
		$description = Container::instance()->getActivitySearcherService()->searchByCode($code);
		if ($description === null)
		{
			return false;
		}

		foreach ($description->getType() as $type)
		{
			if (mb_strtolower(trim((string)$type)) === Bizproc\Activity\Enum\ActivityType::CONDITION->value)
			{
				return false;
			}
		}

		return true;
	}

	private function hasUnknownActivityCode(string $key, array $codes): bool
	{
		$searcher = Container::instance()->getActivitySearcherService();
		foreach ($codes as $code)
		{
			if (isset($this->conditionActivities[$key][$code]) || isset($this->nonConditionCodes[$key][$code]))
			{
				continue;
			}

			// A code naming no activity is not remembered: the activity may be installed later.
			if ($searcher->isActivityExists($code))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param bool $lang Language ID.
	 * @param null|array $documentType Document type.
	 * @return array
	 * @throws \Bitrix\Main\ArgumentException
	 */
	public function getRestActivities($lang = false, $documentType = null)
	{
		$searcher = Container::instance()->getActivitySearcherService();

		$activities
			= $searcher->searchRestByType(Bizproc\Activity\Enum\ActivityType::ACTIVITY, $lang ?: null)
				->computeDescriptionFilter($documentType)
		;

		return $activities->toArray();
	}

	/**
	 * @param bool $lang Language ID.
	 * @param null|array $documentType Document type.
	 * @return array
	 * @throws \Bitrix\Main\ArgumentException
	 */
	public function getRestRobots($lang = false, $documentType = null)
	{
		$searcher = Container::instance()->getActivitySearcherService();

		$activities
			= $searcher->searchRestByType(Bizproc\Activity\Enum\ActivityType::ROBOT, $lang ?: null)
				->computeDescriptionFilter($documentType)
		;

		return $activities->toArray();
	}

	public function unserializeWorkflowStream(string $stream)
	{
		$pos = mb_strpos($stream, ";");
		$usedActivities = mb_substr($stream, 0, $pos);
		$stream = mb_substr($stream, $pos + 1);

		$searcher = Container::instance()->getActivitySearcherService();
		foreach (explode(',', $usedActivities) as $activityCode)
		{
			$searcher->includeActivityFile((string)$activityCode);
		}

		$classesList = array_map(
			static function ($name)
			{
				return 'cbp' . $name;
			},
			$searcher->getLoadedActivities(),
		);

		if (in_array('cbpstateactivity', $classesList))
		{
			$classesList[] = CBPStateEventActivitySubscriber::class;
		}
		if (in_array('cbplistenactivity', $classesList))
		{
			$classesList[] = CBPListenEventActivitySubscriber::class;
		}

		$classesList[] = \CBPWorkflow::class;
		$classesList[] = self::class;
		$classesList[] = DebugWorkflow::class;
		$classesList[] = Bizproc\BaseType\Value\Date::class;
		$classesList[] = Bizproc\BaseType\Value\DateTime::class;
		array_push($classesList, ...Bizproc\BaseType\Value\UnserializeAllowedClasses::ITERABLE_VALUES);
		$classesList[] = Main\Type\Date::class;
		$classesList[] = Main\Type\DateTime::class;
		$classesList[] = Main\Web\Uri::class;
		$classesList[] = \DateTime::class;
		$classesList[] = \DateTimeZone::class;
		$classesList[] = Bizproc\Internal\Entity\Workflow\ExecutionPayload::class;
		$classesList[] = Bizproc\Internal\Entity\Workflow\PropertyContextEntry::class;
		$classesList[] = TestRunContext::class;
		$classesList[] = LastValuesContext::class;
		$classesList[] = TemplateContext::class;

		return unserialize($stream, ['allowed_classes' => $classesList]);
	}

	private function makeRestActivityDescription($activity, $lang = false, $documentType = null): array
	{
		$description = $this->buildRestActivityDescription($activity, $lang ?: null);
		if ($description->getFilter() && !$this->checkActivityFilter($description->getFilter(), $documentType))
		{
			$description->setExcluded(true);
		}

		return $description->toArray();
	}

	private function makeRestRobotDescription($activity, $lang = false, $documentType = null)
	{
		$description = $this->buildRestRobotDescription($activity, $lang);
		if ($description->getFilter() && !$this->checkActivityFilter($description->getFilter(), $documentType))
		{
			$description->setExcluded(true);
		}

		return $description->toArray();
	}

	private function addWorkflowToChain($childId, $parent)
	{
		$this->workflowChains[$childId] = $parent;

		return $this;
	}

	private function checkWorkflowRecursion($workflowId, $currentTemplateId)
	{
		$templates = [$currentTemplateId];
		while (isset($this->workflowChains[$workflowId]))
		{
			$parent = $this->workflowChains[$workflowId];
			if (in_array($parent['templateId'], $templates))
				return true;
			$templates[] = $parent['templateId'];
			$workflowId = $parent['workflowId'];
		}

		return false;
	}
}
