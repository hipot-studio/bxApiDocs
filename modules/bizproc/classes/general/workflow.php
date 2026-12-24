<?php

use Bitrix\Bizproc\Internal\Service\LastValues\ExternalEventCapture;
use Bitrix\Bizproc;
use Bitrix\Bizproc\Internal\Entity\Workflow\ExecutionPayload;
use Bitrix\Bizproc\Internal\Service\Analytics\RunFilter;
use Bitrix\Bizproc\Internal\Entity\Workflow\RunFaultHolder;
use Bitrix\Bizproc\Internal\Exception\Workflow\ExecLimitExceededException;
use Bitrix\Bizproc\Internal\Service\ProcessControl\LoopGuard;
use Bitrix\Bizproc\Internal\Service\ProcessControl\LoopGuardScope;
use Bitrix\Bizproc\Internal\Service\ProcessControl\RunStarted\RunStartedCapture;
use Bitrix\Bizproc\Internal\Service\ProcessControl\RunStarted\RunStartedMessage;
use Bitrix\Bizproc\Internal\Service\WorkflowRun\FinishReasonResolver;
use Bitrix\Bizproc\Internal\Service\WorkflowRun\RunLifecycleNotifier;
use Bitrix\Bizproc\Internal\Service\WorkflowRun\RunSnapshotFactory;
use Bitrix\Bizproc\Internal\Service\WorkflowState\TasksPresence;
use Bitrix\Bizproc\Public\Activity\BaseComplexActivity;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowFaultType;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunFault;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunOutcome;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunSnapshot;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowStopCause;
use Bitrix\Bizproc\Public\ProcessData\Service\ProcessDataCatalogService;
use Bitrix\Bizproc\Public\ProcessData\Service\ProcessDataMechanicsResolver;
use Bitrix\Bizproc\Public\Service\Analytics\AnalyticsReporter;
use Bitrix\Bizproc\Workflow\Entity\WorkflowFilterTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserTable;
use Bitrix\Main;
use Bitrix\Main\Localization\Loc;

/**
 * Workflow instance.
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
class CBPWorkflow
{
	private const MAX_FAULT_HANDLING_ATTEMPTS = 3;

	/**
	 * Why an activity was not executed. Every reason shares the path a deactivated activity has always
	 * taken - closed right away, control handed on - so an unmet condition is a completion, not a fault.
	 */
	private const SKIP_REASON_DEACTIVATED = 'deactivated';
	private const SKIP_REASON_UNRESOLVED_DOCUMENT = 'unresolved_document';
	private const SKIP_REASON_CONDITION = 'condition';

	/** Messages of the plain exception the nodes stopping their own process throw to leave their execution. */
	private const STOP_MARKER_MESSAGES = ['TerminateActivity', 'TerminateWorkflow'];

	private bool $isNew = false;
	private bool $isAbandoned = false;
	private string $instanceId;

	protected CBPRuntime $runtime;
	protected CBPWorkflowPersister $persister;

	protected ?CBPCompositeActivity $rootActivity;

	protected array $activitiesQueue = [];
	protected array $eventsQueue = [];
	private array $faultHandlingAttempts = [];
	private ?Exception $lastLoggedFault = null;
	private bool $isPauseTraceMuted = false;

	/**
	 * The activity each fault was raised in first, before it rose to the parents: a fault of a closed child
	 * (the limit of the steps, an exception of a handler of the close) reaches the root with the root only.
	 */
	private ?WeakMap $faultOrigins = null;
	private bool $isFinishNotified = false;
	/** The run is in the storage: loaded from it or saved there unfinished by this instance. */
	private bool $isStored = false;
	/** Whether the final save of this instance is the one that ended the run: null - no final save yet. */
	private ?bool $ownsFinish = null;

	private array $activitiesNamesMap = [];
	/** @var array<string, array> the ids of the output ports declared by each type of node */
	private array $declaredOutputPorts = [];

	/**
	 * The outcome of the run for the product analytics ({@see self::reportFinish()}). It lives in the memory of
	 * the run alone: the instance is stored without the workflow ({@see self::__sleep()}).
	 */
	private ?Throwable $terminationError = null;
	private ?string $faultOriginType = null;
	private bool $finishReported = false;

	/**
	 * The event of the created run, held from the creation till the start is accepted and sent once. It lives in the
	 * memory of the run alone, like the outcome above.
	 */
	private ?RunStartedMessage $runStartedMessage = null;

	/** Lives with the process object for the hit: a failed early write turns the next ones off. */
	private ?Bizproc\Internal\Service\Debugger\EarlyTraceWriter $earlyTraceWriter = null;

	/** The origin of the chain of the run, resolved once; the instance is stored without it, like the above. */
	private ?string $loopOriginWorkflowId = null;
	private bool $isLoopOriginResolved = false;

	/************************  PROPERTIES  *******************************/

	public function getInstanceId()
	{
		return $this->instanceId;
	}

	/**
	 * @return CBPRuntime
	 */
	public function getRuntime()
	{
		return $this->runtime;
	}

	public function getRootActivity(): CBPCompositeActivity
	{
		return $this->rootActivity;
	}

	private function getWorkflowStatus()
	{
		return $this->rootActivity->getWorkflowStatus();
	}

	protected function setWorkflowStatus($newStatus)
	{
		$previousStatus = $this->getWorkflowStatus();
		$isFirstExecution = $this->rootActivity->executionStatus === CBPActivityExecutionStatus::Initialized;
		$this->rootActivity->setWorkflowStatus($newStatus);
		$this->getRuntime()->onWorkflowStatusChanged($this->getInstanceId(), $newStatus);
		$this->syncStatus($newStatus);
		$this->reportFinish((int)$newStatus);
		if ((int)$previousStatus !== (int)$newStatus)
		{
			$this->traceStatusChanged((int)$previousStatus, (int)$newStatus, $isFirstExecution);
		}
	}

	/**
	 * Only an actual transition is traced: a planned start is traced by {@see self::startLater()} itself.
	 * An abandoned instance - its document deleted under the run - is put aside, not paused.
	 */
	private function traceStatusChanged(int $previousStatus, int $newStatus, bool $isFirstExecution): void
	{
		$state = match ($newStatus)
		{
			CBPWorkflowStatus::Running => $isFirstExecution ? 'started' : 'resumed',
			CBPWorkflowStatus::Suspended => $previousStatus === CBPWorkflowStatus::Running && !$this->isAbandoned()
				? 'suspended'
				: null,
			CBPWorkflowStatus::Completed => 'completed',
			CBPWorkflowStatus::Terminated => 'stopped',
			default => null,
		};
		if ($state === null || ($this->isPauseTraceMuted && in_array($state, ['resumed', 'suspended'], true)))
		{
			return;
		}

		$this->traceStateChanged($state);
	}

	/**
	 * One outcome an instance: a fault reaching the closed root terminates the workflow, and the run completes
	 * it afterwards, so the final status set second reports nothing. A run the analytics does not speak about
	 * asks neither the locator nor the flag of the markup.
	 */
	private function reportFinish(int $status): void
	{
		if ($this->finishReported || !CBPWorkflowStatus::isFinished($status))
		{
			return;
		}

		$this->finishReported = true;

		try
		{
			if (!RunFilter::isReportable($this->getRootActivity(), $this))
			{
				return;
			}

			AnalyticsReporter::get()->workflowFinished(
				$this,
				$status,
				$this->terminationError,
				$this->faultOriginType,
			);
		}
		catch (Throwable)
		{
			// the reporter logs everything it can reach on its own
		}
	}

	public function getService($name)
	{
		return $this->runtime->getService($name);
	}

	public function __call($name, $arguments)
	{
		if (preg_match('|^get([a-z]+)service$|i', $name, $matches))
		{
			return $this->getService($matches[1] . 'Service');
		}

		throw new Main\SystemException("Unknown method `{$name}`");
	}

	public function getDocumentId()
	{
		return $this->rootActivity->getDocumentId();
	}

	public function getDocumentType()
	{
		return $this->rootActivity->getDocumentType();
	}

	public function getTemplateId(): int
	{
		return (int)$this->rootActivity->getWorkflowTemplateId();
	}

	public function getStartedBy(): ?int
	{
		$startedBy = (int)CBPHelper::stripUserPrefix($this->rootActivity->{\CBPDocument::PARAM_TAGRET_USER});

		return $startedBy ?: null;
	}

	public function getPersister(): CBPWorkflowPersister
	{
		return $this->persister;
	}

	/************************  CONSTRUCTORS  ****************************************************/

	/**
	 * Public constructor initializes a new workflow instance with the specified ID.
	 *
	 * @param mixed $instanceId - ID of the new workflow instance.
	 * @param mixed $runtime - Runtime object.
	 */
	public function __construct($instanceId, CBPRuntime $runtime)
	{
		if (!$instanceId)
		{
			throw new Exception("instanceId");
		}

		$this->instanceId = $instanceId;
		$this->runtime = $runtime;
		$this->persister = CBPWorkflowPersister::GetPersister();
	}

	/**
	 * Remove workflow object from serialized data
	 * @return array
	 */
	public function __sleep()
	{
		return [];
	}

	/************************  CREATE / LOAD WORKFLOW  ****************************************/

	public function initialize(
		CBPActivity $rootActivity,
		$documentId,
		$workflowParameters = [],
		$workflowVariablesTypes = [],
		$workflowParametersTypes = [],
		$workflowTemplateId = 0,
	)
	{
		$this->rootActivity = $rootActivity;
		$rootActivity->setWorkflow($this);
		TasksPresence::markNewWorkflow($rootActivity);
		if (method_exists($rootActivity, 'setWorkflowTemplateId'))
		{
			$rootActivity->setWorkflowTemplateId($workflowTemplateId);
		}

		if (method_exists($rootActivity, 'setTemplateUserId'))
		{
			$rootActivity->setTemplateUserId(
				CBPWorkflowTemplateLoader::getTemplateUserId($workflowTemplateId),
			);
		}

		$arDocumentId = CBPHelper::parseDocumentId($documentId);

		$rootActivity->setDocumentId($arDocumentId);

		$documentService = $this->getService("DocumentService");
		$documentType = $workflowParameters[CBPDocument::PARAM_DOCUMENT_TYPE]
			?? $documentService->getDocumentType($arDocumentId);

		unset($workflowParameters[CBPDocument::PARAM_DOCUMENT_TYPE]);

		if ($documentType !== null)
		{
			$rootActivity->setDocumentType($documentType);
			$rootActivity->setFieldTypes($documentService->getDocumentFieldTypes($documentType));
		}

		$rootActivity->setProperties($workflowParameters);

		$rootActivity->setVariablesTypes($workflowVariablesTypes);
		if (is_array($workflowVariablesTypes))
		{
			foreach ($workflowVariablesTypes as $k => $v)
			{
				//set defaults on start
				$rootActivity->setVariable(
					$k,
					$this->internalizeVariableValue($documentType, $arDocumentId, $v, $v["Default"] ?? null),
				);
			}
		}

		$rootActivity->setPropertiesTypes($workflowParametersTypes);

		$this->initializePairs(
			$rootActivity,
			$documentType,
			$arDocumentId,
			$workflowParameters,
			$workflowParametersTypes,
			$workflowVariablesTypes,
			(int)$workflowTemplateId,
		);
	}

	private function internalizeVariableValue($documentType, array $documentId, $variableType, $value)
	{
		$fieldTypeObject = $documentType
			? $this->getService('DocumentService')->getFieldTypeObject($documentType, $variableType)
			: null;

		if (!$fieldTypeObject)
		{
			return $value;
		}

		$fieldTypeObject->setDocumentId($documentId);

		return $fieldTypeObject->internalizeValue('Variable', $value);
	}

	/**
	 * A key standing both in the parameters and in the variables is a pair only on a template of the new
	 * mechanics; the template is read once and only when such a key was actually met. The feature flag does
	 * not stand here on purpose: a template already marked keeps starting the same way after the flag goes
	 * off, otherwise its working values would silently arrive empty.
	 */
	private function initializePairs(
		CBPActivity $rootActivity,
		$documentType,
		array $documentId,
		$workflowParameters,
		$workflowParametersTypes,
		$workflowVariablesTypes,
		int $workflowTemplateId,
	): void
	{
		if (
			!is_array($workflowVariablesTypes)
			|| !is_array($workflowParametersTypes)
			|| !is_array($workflowParameters)
		)
		{
			return;
		}

		$pairs = array_filter(
			(new ProcessDataCatalogService())->findStartValuePairs($workflowParametersTypes, $workflowVariablesTypes),
			static fn($parameterKey) => array_key_exists($parameterKey, $workflowParameters),
		);

		if (!$pairs || !(new ProcessDataMechanicsResolver())->isNewMechanics($workflowTemplateId))
		{
			return;
		}

		foreach ($pairs as $variableKey => $parameterKey)
		{
			$rootActivity->setVariable(
				$variableKey,
				$this->internalizeVariableValue(
					$documentType,
					$documentId,
					$workflowVariablesTypes[$variableKey],
					$workflowParameters[$parameterKey],
				),
			);
		}
	}

	public function reload(CBPActivity $rootActivity)
	{
		$this->rootActivity = $rootActivity;
		$this->isStored = true;
		$this->goOnInOwnDebugSession(fn() => $rootActivity->setWorkflow($this));

		switch ($this->getWorkflowStatus())
		{
			case CBPWorkflowStatus::Completed:
			case CBPWorkflowStatus::Terminated:
				throw new Exception("InvalidAttemptToLoad");
		}
	}

	/************************  EXECUTE WORKFLOW  ************************************************/

	public function startLater(int $delay = 0)
	{
		if ($this->getWorkflowStatus() !== CBPWorkflowStatus::Created)
		{
			throw new Exception("CanNotStartInstanceTwice");
		}

		$this->isNew = true;
		$this->initializeRoot();
		$this->setWorkflowStatus(CBPWorkflowStatus::Suspended);
		$this->save();
		$this->getSchedulerService()->subscribeStartWorkflow($this->getInstanceId(), $delay);
		$this->sendRunStartedMessage();
		$this->traceStateChanged('planned', ['delay' => $delay]);
	}

	/**
	 * Starts new workflow instance.
	 */
	public function start(): void
	{
		if ($this->getWorkflowStatus() !== CBPWorkflowStatus::Created)
		{
			throw new Exception("CanNotStartInstanceTwice");
		}

		$this->isNew = true;
		$this->initializeRoot();
		$this->sendRunStartedMessage();
		$this->run();
	}

	/**
	 * @internal the runtime hands over the event of the run it has just created, null when nobody hears it
	 */
	public function holdRunStartedMessage(?RunStartedMessage $message): void
	{
		$this->runStartedMessage = $message;
	}

	/**
	 * The start is accepted: the held event goes to the queue once, in the transaction of the caller. A failure is
	 * logged and never stops the run.
	 */
	private function sendRunStartedMessage(): void
	{
		$message = $this->runStartedMessage;
		$this->runStartedMessage = null;
		if ($message === null)
		{
			return;
		}

		try
		{
			$message->send(RunStartedCapture::QUEUE);
		}
		catch (Throwable $exception)
		{
			RunStartedCapture::logFailure('send', $message->workflowId, $exception);
		}
	}

	private function initializeRoot(): void
	{
		$this->initializeActivity($this->rootActivity);
		$this->rootActivity->setReadOnlyData(
			$this->rootActivity->pullProperties(),
		);
	}

	/**
	 * Resume existing workflow.
	 */
	public function resume(): void
	{
		if ($this->getWorkflowStatus() !== CBPWorkflowStatus::Suspended)
		{
			throw new Exception("CanNotResumeInstance");
		}

		$this->goOnInOwnDebugSession($this->run(...));
	}

	/**
	 * A continuation uses its own session and restores the caller's session even when the journal fails.
	 */
	private function goOnInOwnDebugSession(callable $continuation): void
	{
		$outerSession = $this->runtime->getDebugSessionService()?->findDebugSession();
		if ($outerSession?->getWorkflowId() === $this->getInstanceId())
		{
			$continuation();

			return;
		}

		$runSession = null;
		try
		{
			$runSession = $this->findOwnDebugSessionToRestore();
		}
		catch (Throwable)
		{
			// A failed lookup must not redirect tracing into the caller's session.
		}

		if ($runSession === null && $outerSession === null)
		{
			$continuation();

			return;
		}

		$debugger = $this->runtime->makeDebugger();
		$debugger->restoreSession($runSession);

		try
		{
			$continuation();
		}
		catch (Throwable $exception)
		{
			$this->recordUnexpectedThrowable($exception);

			throw $exception;
		}
		finally
		{
			try
			{
				if ($runSession !== null)
				{
					$debugger->saveSession($runSession);
				}
			}
			catch (Throwable)
			{
				// Saving the journal must preserve the outcome of the continuation.
			}
			finally
			{
				$debugger->restoreSession($outerSession);
			}
		}
	}

	private function findOwnDebugSessionToRestore(): ?Bizproc\Internal\Entity\Debugger\DebugSession
	{
		$isTestRun = $this->rootActivity->getOwnTestRunContext() !== null;
		if (!$isTestRun && ($this->rootActivity->isOwnDebugSessionDisabled()
			|| !Main\Config\Feature::isEnabled(Bizproc\Public\Feature\Debugger\ProcessDebuggerFlag::class)))
		{
			return null;
		}

		$pool = Main\Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$repository = Bizproc\Internal\Container::getDebugSessionRepository();
			if ($repository === null)
			{
				return null;
			}

			$filter = new Bizproc\Public\Provider\Params\DebugSession\DebugSessionFilter([
				'WORKFLOW_ID' => $this->getInstanceId(),
				'IS_ENDED' => false,
			]);
			$pageSize = 100;
			$before = null;
			do
			{
				$sessions = $repository->getStartTimePage($filter, $pageSize, $before, ['*']);
				foreach ($sessions as $session)
				{
					if ($session->isTestRun() === $isTestRun && !$session->isEnded())
					{
						return $session;
					}
					$before = [
						'start' => sprintf('%.6F', $session->getStartTime()->getValue()),
						'id' => $session->getId(),
					];
				}
			}
			while (count($sessions) === $pageSize);

			return null;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function save()
	{
		$this->noteWaitsOfOwnTestRun();
		$this->persister->saveWorkflow($this->rootActivity, true);
		$this->noteStorageOfSave();
		$this->saveDebugSession();
	}

	private function saveDebugSession(): void
	{
		try
		{
			$debugger = $this->runtime->getDebugSessionService();
			$session = $debugger?->findDebugSession();
			if ($session === null || $session->getWorkflowId() !== $this->getInstanceId())
			{
				return;
			}

			if ($this->isFinished() && $this->ownsFinish === true)
			{
				$debugger->finish();
			}

			$debugger->saveSession($session);
		}
		catch (Throwable)
		{
			// The journal must not change the result of saving or finishing the workflow.
		}
	}

	/**
	 * Two hits may finish one run: the final save removes the instance without asking its owner. The hit that
	 * removed it - or the hit of a run never stored - is the one that ended the run and tells about the end.
	 */
	private function noteStorageOfSave(): void
	{
		if (!$this->isFinished())
		{
			$this->isStored = true;

			return;
		}

		$this->ownsFinish = !$this->isStored || $this->persister->getLastDeletedCount() === 1;
	}

	/**
	 * The status of a test run lists the delays without loading the instance: they go into the session of the run,
	 * which is saved as the run goes on ({@see self::goOnInOwnDebugSession()}, the start of the run).
	 */
	private function noteWaitsOfOwnTestRun(): void
	{
		$session = $this->runtime->getDebugSessionService()?->findDebugSession();
		if ($session?->isTestRun() === true && $session->getWorkflowId() === $this->getInstanceId())
		{
			$session->setWaitingBlockIds($this->isFinished() ? [] : $this->getDebugEventIds());
		}
	}

	/**
	 * @throws Main\SystemException
	 * @throws CBPInvalidOperationException
	 * @throws Bizproc\Internal\Exceptions\Debugger\DebuggerException
	 */
	private function run(): void
	{
		LoopGuardScope::run($this->getLoopOriginWorkflowId(), $this->runInFrame(...));
	}

	/**
	 * The run takes its turn in its own frame of the chain: whatever it creates meanwhile, however indirectly,
	 * belongs to its chain ({@see LoopGuardScope}).
	 */
	private function runInFrame(): void
	{
		try
		{
			$this->setWorkflowStatus(CBPWorkflowStatus::Running);

			if ($this->rootActivity->executionStatus === CBPActivityExecutionStatus::Initialized)
			{
				$this->executeActivity($this->rootActivity);
			}

			$this->runQueue();
		}
		catch (Error $e)
		{
			$this->recordUnexpectedThrowable($e);

			throw $e;
		}
		catch (Exception $e)
		{
			$this->terminateByFault($e, WorkflowFaultType::Other);

			throw $e;
		}

		$completedRun = null;
		if ($this->rootActivity->executionStatus === CBPActivityExecutionStatus::Closed)
		{
			$this->setWorkflowStatus(CBPWorkflowStatus::Completed);
			$completedRun = $this->takeRunSnapshot();
		}
		elseif ($this->getWorkflowStatus() === CBPWorkflowStatus::Running)
		{
			$this->setWorkflowStatus(CBPWorkflowStatus::Suspended);
		}

		$this->save();

		$this->notifyRunFinished($completedRun, null, false, null);
	}

	private function getLoopOriginWorkflowId(): ?string
	{
		if (!$this->isLoopOriginResolved)
		{
			$this->loopOriginWorkflowId = (new LoopGuard())->getOriginWorkflowId($this->rootActivity);
			$this->isLoopOriginResolved = true;
		}

		return $this->loopOriginWorkflowId;
	}

	public function isNew()
	{
		return $this->isNew || ($this->getWorkflowStatus() === CBPWorkflowStatus::Created);
	}

	public function abandon(): void
	{
		$this->isAbandoned = true;
	}

	public function isAbandoned(): bool
	{
		return $this->isAbandoned;
	}

	public function isFinished(): bool
	{
		if ($this->isAbandoned())
		{
			return true;
		}

		return CBPWorkflowStatus::isFinished((int)$this->getWorkflowStatus());
	}

	/**********************  EXTERNAL EVENTS  **************************************************************/

	/**
	 * Resume the workflow instance and transfer the specified event to it.
	 *
	 * @param string $eventName - Event name.
	 * @param array $eventParameters - Event parameters.
	 */
	public function sendExternalEvent(string $eventName, array $eventParameters = []): void
	{
		$this->goOnInOwnDebugSession(fn() => $this->receiveExternalEvent($eventName, $eventParameters));
	}

	private function receiveExternalEvent(string $eventName, array $eventParameters): void
	{
		$this->addCompactTrace(
			Bizproc\Internal\Entity\Debugger\TraceType::Log,
			'CBPWorkflow::sendExternalEvent',
			['event_name' => $eventName, 'event_result' => 'received'],
		);

		$this->addEventToQueue($eventName, $eventParameters);

		if ($this->getWorkflowStatus() === CBPWorkflowStatus::Running)
		{
			return;
		}

		// Nothing waits for the event: the instance still goes through the resume that saves and releases it,
		// but a resume that only finds no handler is no pause and resume of the process.
		$this->isPauseTraceMuted = empty($this->rootActivity->arEventsMap[$eventName]);
		try
		{
			$this->resume();
		}
		finally
		{
			$this->isPauseTraceMuted = false;
		}
	}

	/***********************  SEARCH ACTIVITY BY NAME  ****************************************************/

	private function fillNameActivityMapInternal(CBPActivity $activity)
	{
		$this->activitiesNamesMap[$activity->getName()] = $activity;

		// The children of an activity are the ones its container holds, whatever class the activity is of:
		// a node served by the unified settings panel owns children without being a composite activity.
		$arSubActivities = $activity->collectNestedActivities();
		if (is_array($arSubActivities))
		{
			foreach ($arSubActivities as $subActivity)
			{
				$this->fillNameActivityMapInternal($subActivity);
			}
		}
	}

	private function fillNameActivityMap()
	{
		if (!is_array($this->activitiesNamesMap))
		{
			$this->activitiesNamesMap = [];
		}

		if (count($this->activitiesNamesMap) > 0)
		{
			return;
		}

		$this->fillNameActivityMapInternal($this->rootActivity);
	}

	/**
	 * Returns activity by its name.
	 *
	 * @param mixed $activityName - Activity name.
	 *
	 * @return CBPActivity - Returns activity object or null if activity is not found.
	 * @throws CBPArgumentNullException
	 */
	public function getActivityByName($activityName)
	{
		if (empty($activityName))
		{
			throw new CBPArgumentNullException('activityName');
		}
		if (!is_string($activityName))
		{
			return null;
		}

		$activity = null;

		$this->fillNameActivityMap();

		if (array_key_exists($activityName, $this->activitiesNamesMap))
		{
			$activity = $this->activitiesNamesMap[$activityName];
		}

		return $activity;
	}

	/************************  ACTIVITY EXECUTION  *************************************************/

	/**
	 * Initializes the specified activity by calling its method Initialize.
	 *
	 * @param CBPActivity $activity
	 */
	public function initializeActivity(CBPActivity $activity)
	{
		if ($activity->executionStatus !== CBPActivityExecutionStatus::Initialized)
		{
			$exception = new Exception("InvalidInitializingState");
			$this->traceInvalidActivityState($activity, $exception);

			throw $exception;
		}

		$activity->initialize();
	}

	/**
	 * Plans specified activity for execution.
	 *
	 * @param CBPActivity $activity - Activity object.
	 * @param mixed $eventParameters - Optional parameters.
	 *
	 * @throws CBPInvalidOperationException
	 */
	public function executeActivity(CBPActivity $activity, array $eventParameters = []): ExecutionPayload
	{
		if ($activity->executionStatus !== CBPActivityExecutionStatus::Initialized)
		{
			$exception = new CBPInvalidOperationException('InvalidExecutionState');
			$this->traceInvalidActivityState($activity, $exception);

			throw $exception;
		}

		$payload = new ExecutionPayload();

		$activity->setStatus(CBPActivityExecutionStatus::Executing, $eventParameters);
		$this->addItemToQueue([$activity, CBPActivityExecutorOperationType::Execute, $payload]);

		return $payload;
	}

	/**
	 * Close specified activity.
	 *
	 * @param CBPActivity $activity - Activity object.
	 * @param mixed $arEventParameters - Optional parameters.
	 *
	 * @throws CBPInvalidOperationException
	 */
	public function closeActivity(CBPActivity $activity, $arEventParameters = [])
	{
		switch ($activity->executionStatus)
		{
			case CBPActivityExecutionStatus::Executing:
				$activity->markCompleted($arEventParameters);

				return;

			case CBPActivityExecutionStatus::Canceling:
				$activity->markCanceled($arEventParameters);

				return;

			case CBPActivityExecutionStatus::Closed:
				return;

			case CBPActivityExecutionStatus::Faulting:
				$activity->markFaulted($arEventParameters);

				return;
		}

		$exception = new CBPInvalidOperationException('InvalidClosingState');
		$this->traceInvalidActivityState($activity, $exception);

		throw $exception;
	}

	/**
	 * Cancel specified activity.
	 *
	 * @param CBPActivity $activity - Activity object.
	 * @param mixed $arEventParameters - Optional parameters.
	 */
	public function cancelActivity(CBPActivity $activity, $arEventParameters = [])
	{
		if ($activity->executionStatus !== CBPActivityExecutionStatus::Executing)
		{
			$exception = new Exception("InvalidCancelingState");
			$this->traceInvalidActivityState($activity, $exception);

			throw $exception;
		}

		$activity->setStatus(CBPActivityExecutionStatus::Canceling, $arEventParameters);
		$this->addItemToQueue([$activity, CBPActivityExecutorOperationType::Cancel]);
	}

	public function faultActivity(CBPActivity $activity, Exception $e, $arEventParameters = [])
	{
		$this->faultOrigins ??= new WeakMap();
		$this->faultOrigins[$e] ??= $activity;
		// an escalation to the parents keeps the activity the fault started in
		$this->faultOriginType ??= $activity->getType();

		$this->traceActivityFault($activity, $e);

		if ($activity->executionStatus === CBPActivityExecutionStatus::Closed)
		{
			// The incident leaves this activity (escalation or terminate): its attempts are over.
			unset($this->faultHandlingAttempts[$activity->getName()]);

			if ($activity->parent === null)
			{
				$this->terminateByFault($e, WorkflowFaultType::NodeError, $activity);
			}
			else
			{
				$this->FaultActivity($activity->parent, $e, $arEventParameters);
			}
		}
		else
		{
			$activity->setStatus(CBPActivityExecutionStatus::Faulting);
			$this->addItemToQueue([$activity, CBPActivityExecutorOperationType::HandleFault, $e]);
		}
	}

	/************************  ACTIVITIES QUEUE  ***********************************************/

	private function addItemToQueue($item)
	{
		$this->activitiesQueue[] = $item;
	}

	protected function runQueue()
	{
		$canRun = $this->runStep();

		while ($canRun)
		{
			$canRun = $this->runStep();
		}
	}

	protected function runStep(): bool
	{
		$item = null;
		try
		{
			if (empty($this->activitiesQueue))
			{
				$this->ProcessQueuedEvents();
			}

			$item = array_shift($this->activitiesQueue);

			if ($item === null)
			{
				return false;
			}

			try
			{
				$this->runQueuedItem($item[0], $item[1], $item[2] ?? null);
			}
			catch (Exception $e)
			{
				if ($item[1] === CBPActivityExecutorOperationType::HandleFault)
				{
					// Fault handling failed again: limit the retries, otherwise the queue loops forever.
					$activityName = $item[0]->getName();
					$this->faultHandlingAttempts[$activityName]
						= ($this->faultHandlingAttempts[$activityName] ?? 0) + 1;

					if ($this->faultHandlingAttempts[$activityName] >= self::MAX_FAULT_HANDLING_ATTEMPTS)
					{
						$this->writeFaultToLog($e);
						$this->traceActivityFault($item[0], $e);
						$this->terminateByFault($e, WorkflowFaultType::NodeError, $item[0]);

						return false;
					}
				}

				$this->faultActivity($item[0], $e);
			}

			return !$this->isFinished();
		}
		catch (Error $e)
		{
			$this->recordUnexpectedThrowable($e, $item === null ? null : $item[0]->getName());

			throw $e;
		}
	}

	/**
	 * @throws Exception
	 */
	private function runQueuedItem(CBPActivity $activity, $activityOperation, Exception|ExecutionPayload|null $payload = null): void
	{
		match ($activityOperation)
		{
			CBPActivityExecutorOperationType::Execute => $this->runExecuteActivityOperation($activity, $payload),
			CBPActivityExecutorOperationType::Cancel => $this->runCancelActivityOperation($activity),
			CBPActivityExecutorOperationType::HandleFault => $this->runHandleFaultActivityOperation($activity, $payload),
		};
	}

	/**
	 * @param CBPActivity $activity
	 * @param ExecutionPayload|null $payload
	 * @return void
	 * @throws CBPArgumentNullException
	 * @throws CBPInvalidOperationException
	 * @throws Main\SystemException
	 */
	private function runExecuteActivityOperation(CBPActivity $activity, ?ExecutionPayload $payload = null): void
	{
		if ($activity->executionStatus !== CBPActivityExecutionStatus::Executing)
		{
			return;
		}

		$newStatus = CBPActivityExecutionStatus::Closed;
		$skipReason = null;
		if (!$activity->isActivated())
		{
			$skipReason = self::SKIP_REASON_DEACTIVATED;
		}
		elseif ($activity->hasUnresolvedDocumentContext())
		{
			// The node names a document of its own and that name leads nowhere. Falling back to the document
			// of the process is what let an action - a deletion among them - work over the wrong document, so
			// the node does not run at all. A node naming no document keeps the document of the process, and
			// templates written before this all do.
			$skipReason = self::SKIP_REASON_UNRESOLVED_DOCUMENT;
		}
		else
		{
			$this->publishNodeFilterResults($activity);

			// After the document: the condition of a node may read a field of the very document it names.
			// The picked node of a test run is not judged by a condition written for an event that never happened.
			$isTestRunStartNode = $activity->getTestRunContext()?->isStartNode($activity) ?? false;
			if (!$isTestRunStartNode && !$this->isNodeConditionMet($activity))
			{
				$skipReason = self::SKIP_REASON_CONDITION;
			}
		}

		$testRunResult = null;
		if ($skipReason === null)
		{
			$testRunResult = Bizproc\Internal\Service\TestRun\ActivityDecisionApplicator::apply($activity, $payload);
			if ($testRunResult !== null && $testRunResult['status'] !== null)
			{
				$skipReason = $testRunResult['reason'];
				$newStatus = $testRunResult['status'];
			}
		}

		if ($skipReason === null)
		{
			/** @var CBPTrackingService $trackingService */
			$trackingService = $this->getService('TrackingService');
			$trackingService->write(
				$this->getInstanceId(),
				CBPTrackingType::ExecuteActivity,
				$activity->getName(),
				$activity->executionStatus,
				$activity->executionResult,
				$activity->getTitle(),
				'',
			);
			$payload ??= new ExecutionPayload();
			if ($testRunResult !== null)
			{
				$this->traceTestRunSubstitution($activity, $testRunResult);
			}
			$this->traceActivityStart($activity, $payload);
			$newStatus = Bizproc\Internal\Service\TestRun\ExecutionScope::runActivity(
				$activity,
				static fn() => $activity->executeWithPayload($payload),
			);
		}
		else
		{
			$activity->markSkippedByEngine();
			$this->writeActivitySkipTracking($activity, $skipReason);
			$this->traceActivitySkip($activity, $skipReason, $testRunResult);
		}

		if ($newStatus === CBPActivityExecutionStatus::Closed)
		{
			$this->closeActivity($activity);

			return;
		}

		if ($newStatus === CBPActivityExecutionStatus::Cancelled)
		{
			$activity->setStatus(CBPActivityExecutionStatus::Canceling);
			$this->closeActivity($activity);

			return;
		}

		if ($newStatus !== CBPActivityExecutionStatus::Executing)
		{
			throw new Exception('InvalidExecutionStatus');
		}
	}

	/**
	 * Journals a node the engine reached but did not run, naming the reason. Whether the record is kept at
	 * all is decided by the log settings of the portal, under the rule of the ExecuteActivity record this
	 * one stands in for ({@see CBPTrackingService::canWrite()}). The record replaces the whole
	 * Execute/Close pair: a skipped node journals no CloseActivity ({@see CBPActivity::markSkippedByEngine()}),
	 * otherwise the newer close record reads as "completed" and unbalances the level pairing of the dump.
	 */
	private function writeActivitySkipTracking(CBPActivity $activity, string $skipReason): void
	{
		/** @var CBPTrackingService $trackingService */
		$trackingService = $this->getService('TrackingService');
		$trackingService->write(
			$this->getInstanceId(),
			CBPTrackingType::SkipActivity,
			$activity->getName(),
			$activity->executionStatus,
			$activity->executionResult,
			$activity->getTitle(),
			self::getSkipReasonNote($skipReason),
		);
	}

	private static function getSkipReasonNote(string $skipReason): string
	{
		return Bizproc\Internal\Service\Debugger\TraceMessageCatalog::skipReason($skipReason);
	}

	/**
	 * Publishes what the filter of the node selected into the properties of that node. Done before the
	 * condition is evaluated - the condition may compare a field of what the filter selected, which is the
	 * order a complex node has always had.
	 */
	private function publishNodeFilterResults(CBPActivity $activity): void
	{
		// A complex activity publishes the selection from its own execute(); doing it here as well would
		// make the resolver query it a second time.
		if (!$activity instanceof BaseComplexActivity)
		{
			BaseComplexActivity::initializeFilterResultPropertiesOf($activity);
		}
	}

	/**
	 * Whether the condition of the node is met. An empty condition and an absent property mean the same
	 * thing and cost a single array read.
	 *
	 * Fails closed: `MixedCondition` is a condition of the module, not an activity of the template, and a
	 * portal missing it can evaluate no condition at all - running the node would ignore what the user
	 * configured.
	 *
	 * A node that names a record of its own has its condition decided on that record here too, by the code the
	 * check before the start decides it by ({@see Bizproc\Internal\Service\Activity\NodeConditionEvaluator}):
	 * the document of the process is a pseudo-document carrying no field of the record, so the two verdicts
	 * would otherwise diverge and an accepted node be skipped without publishing a single return. The
	 * condition is decided again rather than remembered - the record may have changed since the start was
	 * accepted, and the node then answers to it as it is now.
	 */
	private function isNodeConditionMet(CBPActivity $activity): bool
	{
		$condition = $activity->getRawPropertyValue(
			Bizproc\Internal\Service\Activity\UnifiedPanelDescriptorProvider::CONDITION_PROPERTY,
		);
		if (!is_array($condition) || $condition === [])
		{
			return true;
		}

		if (!$this->runtime->includeActivityFile('MixedCondition'))
		{
			return false;
		}

		$mixedCondition = new CBPMixedCondition($condition);
		if (!Bizproc\Internal\Service\Activity\ComplexActivityService::declaresConditionDocumentChannel($activity))
		{
			return $mixedCondition->evaluate($activity);
		}

		// Read off the root of the process before the evaluator puts the stub of the record in its place
		// ({@see Bizproc\Activity\BaseTrigger::getEventData()} reads the very same property).
		$parameters = new Bizproc\Activity\Trigger\TriggerParameters(
			$this->rootActivity->{CBPDocument::PARAM_TRIGGER_EVENT_DATA} ?? [],
		);

		return (new Bizproc\Internal\Service\Activity\NodeConditionEvaluator())->isMet(
			$mixedCondition,
			$activity,
			$parameters,
			$this->getTemplateId(),
			$this->getDocumentId(),
		);
	}

	/**
	 * @param CBPActivity $activity
	 * @return void
	 * @throws Exception
	 */
	private function runCancelActivityOperation(CBPActivity $activity): void
	{
		if ($activity->executionStatus !== CBPActivityExecutionStatus::Canceling)
		{
			return;
		}

		/** @var CBPTrackingService $trackingService */
		$trackingService = $this->getService("TrackingService");
		$trackingService->write(
			$this->getInstanceId(),
			CBPTrackingType::CancelActivity,
			$activity->getName(),
			$activity->executionStatus,
			$activity->executionResult,
			$activity->getTitle(),
		);

		$newStatus = Bizproc\Internal\Service\TestRun\ExecutionScope::runActivity(
			$activity,
			static fn() => $activity->cancel(),
		);

		if ($newStatus === CBPActivityExecutionStatus::Closed)
		{
			$this->closeActivity($activity);
		}
		elseif ($newStatus !== CBPActivityExecutionStatus::Canceling)
		{
			throw new Exception("InvalidExecutionStatus");
		}
	}

	/**
	 * @param CBPActivity $activity
	 * @param Exception|null $exception
	 * @return void
	 * @throws Exception
	 */
	private function runHandleFaultActivityOperation(CBPActivity $activity, ?Exception $exception): void
	{
		if ($activity->executionStatus !== CBPActivityExecutionStatus::Faulting)
		{
			return;
		}

		$this->writeFaultTracking(
			$activity->getName(),
			$activity->executionStatus,
			$activity->executionResult,
			$activity->getTitle(),
			$exception,
		);

		if ($exception !== null && !$this->isFinished())
		{
			$this->registerRunFault(
				WorkflowFaultType::NodeError,
				$exception,
				$activity,
				CBPWorkflowStatus::Running,
			);
		}

		$newStatus = Bizproc\Internal\Service\TestRun\ExecutionScope::runActivity(
			$activity,
			static fn() => $activity->handleFault($exception),
		);

		if ($newStatus === CBPActivityExecutionStatus::Closed)
		{
			$this->closeActivity($activity);
		}
		elseif ($newStatus !== CBPActivityExecutionStatus::Faulting)
		{
			throw new Exception("InvalidExecutionStatus");
		}

		// Fault handled: reset the counter, the next incident gets a fresh budget.
		unset($this->faultHandlingAttempts[$activity->getName()]);
		$this->faultOriginType = null;
	}

	/**
	 * Best effort tracking write on the fault path: a journal failure here must not
	 * fault the workflow again, otherwise HandleFault loops forever. The failure and
	 * the original activity exception are written to the file log instead.
	 */
	private function writeFaultTracking(
		string $activityName,
		int $executionStatus,
		int $executionResult,
		string $title,
		?Exception $activityException,
	): void
	{
		try
		{
			/** @var CBPTrackingService $trackingService */
			$trackingService = $this->getService("TrackingService");
			$trackingService->write(
				$this->getInstanceId(),
				CBPTrackingType::FaultActivity,
				$activityName,
				$executionStatus,
				$executionResult,
				$title,
				(
					$activityException
						? ($activityException->getCode() ? "[" . $activityException->getCode() . "] " : '')
							. $activityException->getMessage()
						: ""
				),
			);
		}
		catch (Throwable $trackingException)
		{
			$exceptionHandler = Main\Application::getInstance()->getExceptionHandler();
			$exceptionHandler->writeToLog($trackingException);
			if ($activityException !== null)
			{
				$exceptionHandler->writeToLog($activityException);
			}
		}
	}

	/**
	 * Stops the instance a later hit was to go on with - an event or a delayed start that finds the document or
	 * the state gone, an automation changed from outside: a test run traces the stop into its own session, the
	 * way its resume would, not into the session of that hit.
	 */
	public function terminateOnResume(?Exception $e = null, $stateTitle = ''): void
	{
		$this->goOnInOwnDebugSession(fn() => $this->terminate($e, $stateTitle));
	}

	public function terminate(?Exception $e = null, $stateTitle = '', ?WorkflowStopCause $cause = null)
	{
		$this->goOnInOwnDebugSession(fn() => $this->doTerminate($e, $stateTitle, $cause));
	}

	/**
	 * @param ?WorkflowFaultType $faultType the kind of error a stop by an exception reports, other by default
	 * @param ?CBPActivity $faultActivity the activity the error of a stop by an exception happened in
	 */
	private function doTerminate(
		?Exception $e,
		$stateTitle,
		?WorkflowStopCause $cause,
		?WorkflowFaultType $faultType = null,
		?CBPActivity $faultActivity = null,
	): void
	{
		// the kill mode passes no title of its own: the title of the node that stops the run comes with the cause
		$title = (string)$stateTitle !== '' ? (string)$stateTitle : (string)$cause?->stateTitle;

		if ($e !== null)
		{
			$this->traceUnhandledException($e);
		}

		$wasFinished = $this->isFinished();

		CBPTaskService::deleteByWorkflow($this->getInstanceId(), \CBPTaskStatus::Running);

		$this->terminationError = $e;
		$this->setWorkflowStatus(CBPWorkflowStatus::Terminated);
		$terminatedRun = $this->takeRunSnapshot();

		$this->save();

		/** @var CBPStateService $stateService */
		$stateService = $this->GetService("StateService");
		$stateService->SetState(
			$this->instanceId,
			[
				"STATE" => "Terminated",
				"TITLE" => $title ?: Loc::getMessage("BPCGWF_TERMINATED_MSGVER_1"),
				"PARAMETERS" => [],
			],
			false,
		);

		if ($e)
		{
			$this->writeFaultTracking(
				"none",
				CBPActivityExecutionStatus::Faulting,
				CBPActivityExecutionResult::Faulted,
				Loc::getMessage('BPCGWF_EXCEPTION_TITLE') ?? '',
				$e,
			);

			// a hit that lost the end has nowhere to save the record of the error: its signal would be the second
			if (!$wasFinished && $this->ownsFinish === true)
			{
				$this->registerRunFault(
					$faultType ?? WorkflowFaultType::Other,
					$e,
					$faultActivity,
					CBPWorkflowStatus::Terminated,
					$terminatedRun,
				);
			}
		}

		$this->notifyRunFinished($terminatedRun, $cause, $e !== null, $title !== '' ? $title : null);
	}

	private function terminateByFault(Exception $e, WorkflowFaultType $type, ?CBPActivity $activity = null): void
	{
		$this->doTerminate($e, '', null, $type, $activity);
	}

	/**
	 * The first unhandled error of a run of a root that keeps it is recorded once and signalled at that moment.
	 *
	 * @param ?CBPActivity $activity the activity the error happened in; the node reported is its ancestor among
	 *     the children of the root, or else the one of the activity the error was raised in first
	 * @param ?WorkflowRunSnapshot $run taken before the save of the run, null - taken now
	 */
	private function registerRunFault(
		WorkflowFaultType $type,
		Throwable $e,
		?CBPActivity $activity,
		int $statusAtFault,
		?WorkflowRunSnapshot $run = null,
	): void
	{
		$root = $this->rootActivity;
		if (!$root instanceof RunFaultHolder || self::isTerminateActivitySignal($e))
		{
			return;
		}

		if ($e instanceof ExecLimitExceededException)
		{
			$type = WorkflowFaultType::StepLimit;
		}

		$node
			= $type === WorkflowFaultType::Other
				? null
				: $this->findTopLevelNode($activity) ?? $this->findTopLevelNode($this->faultOrigins[$e] ?? null);
		$fault = WorkflowRunFault::fromThrowable($type, $e, $node?->getName(), $node?->getTitle(), $statusAtFault);
		if (!$root->markRunFault($fault))
		{
			return;
		}

		$run ??= $this->takeRunSnapshot();
		if ($run !== null)
		{
			(new RunLifecycleNotifier())->notifyFaulted($fault, $run);
		}
	}

	/**
	 * TerminateActivity stops the run first and then throws to leave its branch: a stop, not an error.
	 */
	private static function isTerminateActivitySignal(Throwable $e): bool
	{
		return $e::class === Exception::class && $e->getMessage() === 'TerminateActivity';
	}

	private function findTopLevelNode(?CBPActivity $activity): ?CBPActivity
	{
		while ($activity !== null && $activity->parent !== null)
		{
			if ($activity->parent === $this->rootActivity)
			{
				return $activity;
			}

			$activity = $activity->parent;
		}

		return null;
	}

	/**
	 * Of a run whose root keeps its first error only: the runs of the old designer and the robots get no events.
	 */
	private function takeRunSnapshot(): ?WorkflowRunSnapshot
	{
		if (!$this->rootActivity instanceof RunFaultHolder || $this->isFinishNotified)
		{
			return null;
		}

		try
		{
			return (new RunSnapshotFactory())->fromWorkflow($this);
		}
		catch (Throwable $exception)
		{
			Main\Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}

		return null;
	}

	/**
	 * @param ?string $stateTitle the title of the state of a stop; null - the run completed or was stopped untitled
	 */
	private function notifyRunFinished(
		?WorkflowRunSnapshot $run,
		?WorkflowStopCause $cause,
		bool $byException,
		?string $stateTitle,
	): void
	{
		$root = $this->rootActivity;
		if ($run === null || $this->isFinishNotified || $this->ownsFinish !== true || !$root instanceof RunFaultHolder)
		{
			return;
		}

		$this->isFinishNotified = true;

		$firstFault = $root->getRunFault();
		$outcome = new WorkflowRunOutcome(
			$run,
			(new FinishReasonResolver())->resolve($run->status, $cause, $byException, $firstFault),
			$cause?->userId,
			$cause?->initiatorWorkflowId,
			$firstFault,
			$stateTitle,
		);

		(new RunLifecycleNotifier())->notifyFinished($outcome);
	}

	/**
	 * @param CBPActivity $activity
	 * @throws CBPArgumentNullException
	 * @throws Exception
	 */
	public function finalizeActivity(CBPActivity $activity)
	{
		$activity->finalize();
	}

	/************************  EVENTS QUEUE  ********************************************************/

	private function addEventToQueue($eventName, $arEventParameters = [])
	{
		$this->eventsQueue[] = [$eventName, $arEventParameters];
	}

	private function processQueuedEvents()
	{
		while (true)
		{
			$event = array_shift($this->eventsQueue);
			if ($event === null)
			{
				return;
			}

			[$eventName, $eventParameters] = $event;

			$this->processQueuedEvent($eventName, $eventParameters);
		}
	}

	private function processQueuedEvent($eventName, $eventParameters = [])
	{
		if (empty($this->rootActivity->arEventsMap[$eventName]))
		{
			$this->addCompactTrace(
				Bizproc\Internal\Entity\Debugger\TraceType::Log,
				'CBPWorkflow::externalEventUnhandled',
				['event_name' => (string)$eventName, 'event_result' => 'unhandled'],
			);

			return;
		}

		foreach ($this->rootActivity->arEventsMap[$eventName] as $eventHandler)
		{
			if (!empty($eventParameters['DebugEvent']) && $eventHandler instanceof IBPActivityDebugEventListener)
			{
				$eventHandler->onDebugEvent($eventParameters);

				continue;
			}

			if ($eventHandler instanceof IBPActivityExternalEventListener)
			{
				ExternalEventCapture::beforeHandler($eventHandler, $eventParameters);
				Bizproc\Internal\Service\TestRun\ExecutionScope::runActivity(
					$eventHandler,
					static fn() => $eventHandler->onExternalEvent($eventParameters),
				);
			}
		}
	}

	private function traceStateChanged(string $state, array $extra = []): void
	{
		$context = ['workflow_id' => $this->getInstanceId(), 'state' => $state];
		if ($this->getTemplateId() > 0)
		{
			$context['template_id'] = $this->getTemplateId();
		}

		$this->addCompactTrace(
			Bizproc\Internal\Entity\Debugger\TraceType::Log,
			'CBPWorkflow::stateChanged',
			$context + $extra,
		);
	}

	/** The start is traced right before the node runs: an exception thrown by the node does not take it back. */
	private function traceActivityStart(CBPActivity $activity, ExecutionPayload $payload): void
	{
		if ($activity === $this->rootActivity || !$this->hasDebugSession())
		{
			return;
		}

		$context = ['name' => $activity->getName(), 'type' => $activity->getType()];
		if ($activity->getTitle() !== '')
		{
			$context['title'] = $activity->getTitle();
		}
		if ($payload->getInputPort() !== null)
		{
			$context['input_port'] = $payload->getInputPort();
		}
		if ((string)$payload->getParentName() !== '')
		{
			$context['parent_name'] = $payload->getParentName();
		}

		$activity->markDebugTraceExecutionStarted();
		$startTrace = $this->addCompactTrace(
			Bizproc\Internal\Entity\Debugger\TraceType::Log,
			'CBPWorkflow::executeActivity',
			$context,
		);

		if ($startTrace !== null)
		{
			$this->runtime->getNodeDataCollector($this->getInstanceId())?->captureEngineInputs($activity, $startTrace);
		}

		($this->earlyTraceWriter ??= new Bizproc\Internal\Service\Debugger\EarlyTraceWriter())->writeBeforeNode(
			$activity,
			$this->getInstanceId(),
			$this->runtime->getDebugSessionService(),
		);
	}

	private function traceActivitySkip(CBPActivity $activity, string $skipReason, ?array $testRunResult = null): void
	{
		if ($activity === $this->rootActivity)
		{
			return;
		}

		$this->addCompactTrace(
			Bizproc\Internal\Entity\Debugger\TraceType::Log,
			'CBPWorkflow::skipActivity',
			['name' => $activity->getName(), 'result' => 'skipped', 'reason' => $skipReason]
				+ $this->getTestRunDecisionDetails($testRunResult),
		);
	}

	/**
	 * A substituted node runs on its test values; the record of that decision goes right before its start.
	 * {@see Bizproc\Internal\Service\TestRun\ActivityDecisionApplicator::apply()}
	 */
	private function traceTestRunSubstitution(CBPActivity $activity, array $testRunResult): void
	{
		if ($activity === $this->rootActivity || !$this->isProtectedDebugSession())
		{
			return;
		}

		$this->addCompactTrace(
			Bizproc\Internal\Entity\Debugger\TraceType::Log,
			'CBPWorkflow::testRunDecision',
			['name' => $activity->getName(), 'result' => 'substituted', 'reason' => $testRunResult['reason']]
				+ $this->getTestRunDecisionDetails($testRunResult),
		);
	}

	/** The block of what a node would have done is written to the trace of a protected session only. */
	private function getTestRunDecisionDetails(?array $testRunResult): array
	{
		if ($testRunResult === null || !$this->isProtectedDebugSession())
		{
			return [];
		}

		return array_filter(
			[
				'decision' => $testRunResult['decision'],
				'reason_code' => $testRunResult['reasonCode'],
				'port' => $testRunResult['port'],
				'intent' => $testRunResult['intent'],
			],
			static fn(mixed $value): bool => $value !== null,
		);
	}

	/**
	 * The outcome of an executed node, once it is closed for good: after its children, with the final result.
	 * Called by the node itself ({@see CBPActivity::setStatus()}) for an execution that has traced its start.
	 */
	public function traceActivityClosed(CBPActivity $activity): void
	{
		if ($activity === $this->rootActivity || !$this->hasDebugSession())
		{
			return;
		}

		$context = ['name' => $activity->getName(), 'status' => 'closed'];
		$result = match ($activity->executionResult)
		{
			CBPActivityExecutionResult::Succeeded => 'succeeded',
			CBPActivityExecutionResult::Canceled => 'canceled',
			CBPActivityExecutionResult::Faulted => 'faulted',
			default => null,
		};
		if ($result === null)
		{
			// A closing without a known result is no success: the outcome is left neutral, and the file log
			// tells which result it was.
			Main\Application::getInstance()->getExceptionHandler()->writeToLog(new Main\SystemException(
				'Activity ' . $activity->getName() . ' closed with unknown execution result '
				. CBPActivityExecutionResult::out($activity->executionResult),
			));
		}
		else
		{
			$context['result'] = $result;
		}
		// only a succeeded node has left by a port
		if ($result === 'succeeded' && $this->isOutputPortDeclared($activity))
		{
			$context['output_port'] = $activity->getOutputPortId();
		}

		$outcomeTrace = $this->addCompactTrace(
			Bizproc\Internal\Entity\Debugger\TraceType::Log,
			'CBPWorkflow::closeActivity',
			$context,
		);

		if ($outcomeTrace !== null)
		{
			$this->runtime->getNodeDataCollector($this->getInstanceId())?->captureOutputs($activity, $outcomeTrace);
		}
	}

	/** By the ports the node declares, so the first output port, numbered 0, is told from no port at all. */
	private function isOutputPortDeclared(CBPActivity $activity): bool
	{
		$portId = Bizproc\Internal\Entity\Port\PortType::Output->value . $activity->getOutputPortId();

		return in_array($portId, $this->getDeclaredOutputPorts((string)$activity->getType()), true);
	}

	/** Read once per type of node: the description of a REST activity is a query. */
	private function getDeclaredOutputPorts(string $type): array
	{
		if (isset($this->declaredOutputPorts[$type]))
		{
			return $this->declaredOutputPorts[$type];
		}

		$portIds = [];
		$description = $this->runtime->getActivityDescription($type);
		$ports = $description['NODE_SETTINGS']['ports'] ?? [];
		foreach (is_array($ports) ? $ports : [] as $port)
		{
			if (
				is_array($port)
				&& ($port['type'] ?? null) === Bizproc\Activity\Enum\ActivityPortType::Output->value
				&& isset($port['id'])
			)
			{
				$portIds[] = $port['id'];
			}
		}

		return $this->declaredOutputPorts[$type] = $portIds;
	}

	private function traceInvalidActivityState(CBPActivity $activity, Exception $exception): void
	{
		$this->recordUnexpectedThrowable($exception, $activity->getName());
	}

	/**
	 * The primary error of a node: its confirmed name and a static code, never the exception itself.
	 * A node that has stopped the process itself ("Terminate the process", "Delete the document") throws only
	 * to leave its own execution: the process is stopped, the stop is already traced, and the execution the stop
	 * cut short ends as canceled. Anything but that marker is a failure after the stop and goes to the log, once.
	 */
	private function traceActivityFault(CBPActivity $activity, Exception $exception): void
	{
		if ((int)$this->getWorkflowStatus() === CBPWorkflowStatus::Terminated)
		{
			if (!self::isStopMarker($exception))
			{
				// the stop itself failed after the status had changed: no node error, but not hidden either
				$this->writeFaultToLog($exception);
			}
			$this->traceExecutionsCutShort($activity);

			return;
		}

		$this->recordUnexpectedThrowable($exception, $activity->getName());
	}

	/**
	 * The exception a node throws only to leave its own execution once it has stopped its process. The robots of
	 * RPA throw it with a text of their own and the code of a stopped instance, as the core reads it elsewhere.
	 */
	private static function isStopMarker(Exception $exception): bool
	{
		if ($exception->getCode() === CBPRuntime::EXCEPTION_CODE_INSTANCE_TERMINATED)
		{
			return true;
		}

		return $exception::class === Exception::class
			&& in_array($exception->getMessage(), self::STOP_MARKER_MESSAGES, true);
	}

	/** One failure goes to the log once, however many levels of the escalation it passes. */
	private function writeFaultToLog(Exception $exception): void
	{
		if ($this->lastLoggedFault === $exception)
		{
			return;
		}

		$this->lastLoggedFault = $exception;
		Main\Application::getInstance()->getExceptionHandler()->writeToLog($exception);
	}

	/**
	 * A node and the containers above it never close once the process is stopped under them: their traced
	 * executions end as canceled, so the scheme does not show them running for good.
	 */
	private function traceExecutionsCutShort(CBPActivity $activity): void
	{
		for ($node = $activity; $node !== null && $node !== $this->rootActivity; $node = $node->parent)
		{
			if (!$node->endDebugTraceExecution() || !$this->hasDebugSession())
			{
				continue;
			}

			$this->addCompactTrace(
				Bizproc\Internal\Entity\Debugger\TraceType::Log,
				'CBPWorkflow::closeActivity',
				['name' => $node->getName(), 'status' => 'closed', 'result' => 'canceled'],
			);
		}
	}

	/**
	 * A failure of the lifecycle keeps its confirmed node and a static code.
	 * A container rethrowing the exception of its child does not trace it once more.
	 */
	public function traceLifecycleError(string $key, string $activityName, ?Throwable $exception = null): void
	{
		if ($exception !== null)
		{
			$this->recordUnexpectedThrowable($exception, $activityName);

			return;
		}

		$this->addCompactTrace(
			Bizproc\Internal\Entity\Debugger\TraceType::Error,
			$key,
			['name' => $activityName],
		);
	}

	/** An exception of the process the node fault path has not traced yet; no node is made up for it. */
	private function traceUnhandledException(Exception $exception): void
	{
		$this->recordUnexpectedThrowable($exception);
	}

	private function recordUnexpectedThrowable(Throwable $throwable, ?string $confirmedNode = null): void
	{
		try
		{
			$this->runtime->getDebugSessionService()?->recordUnexpectedThrowable(
				$throwable,
				$confirmedNode === null ? 'process' : 'node',
				$confirmedNode,
			);
		}
		catch (Throwable)
		{
			// The debugger must not replace the original failure.
		}
	}

	private function hasDebugSession(): bool
	{
		return $this->runtime->getDebugSessionService() !== null;
	}

	private function addCompactTrace(
		Bizproc\Internal\Entity\Debugger\TraceType $type,
		string $key,
		array $context,
	): ?Bizproc\Internal\Entity\Debugger\DebugTrace
	{
		$debugger = $this->runtime->getDebugSessionService();
		if ($debugger === null)
		{
			return null;
		}

		$isProtected = $debugger->findDebugSession()?->usesTestRunSideEffectsPolicy() ?? false;

		return $debugger->addTrace(
			$type,
			$key,
			Bizproc\Internal\Service\Debugger\TraceMessageCatalog::forTrace($type, $key, $context, $isProtected),
			$context,
		);
	}

	private function isProtectedDebugSession(): bool
	{
		return $this->runtime->getDebugSessionService()?->findDebugSession()?->usesTestRunSideEffectsPolicy() ?? false;
	}

	private function syncStatus(int $status): void
	{
		if ($status < CBPWorkflowStatus::Completed) // skip Created and Running
		{
			return;
		}

		$hasUsers = WorkflowUserTable::syncOnWorkflowUpdated($this, $status);
		if ($hasUsers)
		{
			WorkflowFilterTable::addByWorkflowId($this->getInstanceId());
		}
	}

	/**
	 * Add new event handler to the specified event.
	 *
	 * @param mixed $eventName - Event name.
	 * @param IBPActivityExternalEventListener $eventHandler - Event handler.
	 */
	public function addEventHandler($eventName, IBPActivityExternalEventListener $eventHandler)
	{
		if (!is_array($this->rootActivity->arEventsMap))
		{
			$this->rootActivity->arEventsMap = [];
		}

		if (!array_key_exists($eventName, $this->rootActivity->arEventsMap))
		{
			$this->rootActivity->arEventsMap[$eventName] = [];
		}

		$this->rootActivity->arEventsMap[$eventName][] = $eventHandler;
	}

	public function getEventsMap(): array
	{
		return is_array($this->rootActivity->arEventsMap) ? $this->rootActivity->arEventsMap : [];
	}

	public function getDebugEventIds(): array
	{
		$ids = [];

		foreach ($this->getEventsMap() as $id => $handlers)
		{
			foreach ($handlers as $handler)
			{
				if ($handler instanceof \IBPActivityDebugEventListener)
				{
					$ids[] = $id;

					break;
				}
			}
		}

		return $ids;
	}

	/**
	 * Remove the event handler from the specified event.
	 *
	 * @param mixed $eventName - Event name.
	 * @param IBPActivityExternalEventListener $eventHandler - Event handler.
	 */
	public function removeEventHandler($eventName, IBPActivityExternalEventListener $eventHandler)
	{
		if (!is_array($this->rootActivity->arEventsMap))
		{
			$this->rootActivity->arEventsMap = [];
		}

		if (!array_key_exists($eventName, $this->rootActivity->arEventsMap))
		{
			$this->rootActivity->arEventsMap[$eventName] = [];
		}

		$idx = array_search($eventHandler, $this->rootActivity->arEventsMap[$eventName], true);
		if ($idx !== false)
		{
			unset($this->rootActivity->arEventsMap[$eventName][$idx]);
		}

		if (count($this->rootActivity->arEventsMap[$eventName]) <= 0)
		{
			unset($this->rootActivity->arEventsMap[$eventName]);
		}
	}

	public function isDebug(): bool
	{
		return false;
	}
}
