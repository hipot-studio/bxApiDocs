<?php

use Bitrix\Bizproc;
use Bitrix\Bizproc\Internal\Entity\Workflow\TestRunContext;
use Bitrix\Bizproc\Internal\Entity\Workflow\LastValuesContext;
use Bitrix\Bizproc\Internal\Service\LastValues\RuntimeIntegration;
use Bitrix\Bizproc\Internal\Entity\WorkflowTemplate\VersionChoice;
use Bitrix\Bizproc\Internal\Integration\UI\ParametersFileUploaderContext;
use Bitrix\Bizproc\Internal\Service\WorkflowStart\SystemParameters;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowStopCause;
use Bitrix\Bizproc\Public\Feature\Debugger\ProcessDebuggerFlag;
use Bitrix\Bizproc\Public\Provider\PilotVisibilityProvider;
use Bitrix\Bizproc\UI\WorkflowUserView;
use Bitrix\Bizproc\Workflow\Template\Collection\Usages;
use Bitrix\Bizproc\Workflow\Template\SourceType;
use Bitrix\Main;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use Bitrix\Main\Web\Uri;

/**
 * Bizproc API Helper for external usage.
 */
class CBPDocument
{
	public const PARAM_TAGRET_USER = 'TargetUser';
	public const PARAM_MODIFIED_DOCUMENT_FIELDS = 'ModifiedDocumentField';
	public const PARAM_USE_FORCED_TRACKING = 'UseForcedTracking';
	public const PARAM_IGNORE_SIMULTANEOUS_PROCESSES_LIMIT = 'IgnoreSimultaneousProcessesLimit';
	public const PARAM_DOCUMENT_EVENT_TYPE = 'DocumentEventType';
	public const PARAM_DOCUMENT_TYPE = '__DocumentType';
	public const PARAM_PRE_GENERATED_WORKFLOW_ID = 'PreGeneratedWorkflowId';
	public const PARAM_USED_DOCUMENT_FIELDS = 'UsedDocumentField';
	public const PARAM_TRIGGER_EVENT= 'TriggerEvent';
	public const PARAM_AGENT_RUN_KIND = 'AgentRunKind';
	public const PARAM_TRIGGER_EVENT_DATA = 'TriggerEventData';

	// identifier of the surface a manual start came from; affects the version of the template only
	public const PARAM_MANUAL_START_SURFACE = 'ManualStartSurface';

	public const PARAM_START_WORKFLOW_DELAY = 'StartWorkflowDelay';

	// the user whose action launched a stage automation; such a workflow itself is started by System
	public const PARAM_AUTOMATION_INITIATOR = 'AutomationInitiator';

	// service mark of a start where the server itself has set the initiator; never a template parameter
	public const PARAM_AUTOMATION_INITIATOR_TRUSTED = 'AutomationInitiatorTrusted';

	// the handler run of a process control node at the start of the chain a run descends from;
	// trusted only while the template does not declare a parameter of that name
	public const PARAM_PROCESS_CONTROL_GUARD = 'ProcessControlGuard';

	private const START_TEMPLATES_CHUNK_SIZE = 300;

	public static function migrateDocumentType($oldType, $newType)
	{
		$templateIds = [];
		$db = CBPWorkflowTemplateLoader::GetList([], ["DOCUMENT_TYPE" => $oldType], false, false, ["ID"]);
		while ($ar = $db->Fetch())
			$templateIds[] = $ar["ID"];

		foreach ($templateIds as $id)
			CBPWorkflowTemplateLoader::Update($id, ["DOCUMENT_TYPE" => $newType]);

		if (count($templateIds) > 0)
		{
			CBPHistoryService::MigrateDocumentType($oldType, $newType, $templateIds);
			CBPStateService::MigrateDocumentType($oldType, $newType, $templateIds);
			Bizproc\Workflow\Entity\WorkflowInstanceTable::migrateDocumentType($oldType, $newType, $templateIds);
		}
	}

	/**
	 * Method returns array of workflow templates and states for specified document.
	 * If document id is set method returns array of running and terminated workflow states and also templates which started on document edit action.
	 * If document id is not set method returns array of templates which started on document add.
	 * Return array example: array(
	 *		workflow_id_or_template_id => array(
	 *			"ID" => workflow_id,
	 *			"TEMPLATE_ID" => template_id,
	 *			"TEMPLATE_NAME" => template_name,
	 *			"TEMPLATE_DESCRIPTION" => template_description,
	 *			"TEMPLATE_PARAMETERS" => template_parameters,
	 *			"STATE_NAME" => current_state_name,
	 *			"STATE_TITLE" => current_state_title,
	 *			"STATE_MODIFIED" => state_modified_datetime,
	 *			"STATE_PARAMETERS" => state_parameters,
	 *			"STATE_PERMISSIONS" => state_permissions,
	 *			"WORKFLOW_STATUS" => workflow_status,
	 *		),
	 * 		. . .
	 *	)
	 * TEMPLATE_PARAMETERS example:
	 *	array(
	 *		"param1" => array(
	 *			"Name" => "Parameter 1",
	 *			"Description" => "",
	 *			"Type" => "int",
	 *			"Required" => true,
	 *			"Multiple" => false,
	 *			"Default" => 8,
	 *			"Options" => null,
	 *		),
	 *		"param2" => array(
	 *			"Name" => "Parameter 2",
	 *			"Description" => "",
	 *			"Type" => "select",
	 *			"Required" => false,
	 *			"Multiple" => true,
	 *			"Default" => "v2",
	 *			"Options" => array(
	 *				"v1" => "V 1",
	 *				"v2" => "V 2",
	 *				"v3" => "V 3",
	 *				. . .
	 *			),
	 *		),
	 *		. . .
	 *	)
	 * STATE_PARAMETERS example:
	 *	array(
	 *		array(
	 *			"NAME" => event_name,
	 *			"TITLE" => event_title,
	 *			"PERMISSION" => array('user_1')
	 *		),
	 *		. . .
	 *	)
	 * STATE_PERMISSIONS example:
	 *	array(
	 *		operation => users_array,
	 *		. . .
	 *	)
	 *
	 * @param array $documentType - Document type array(MODULE_ID, ENTITY, DOCUMENT_TYPE)
	 * @param null|array $documentId - Document id array(MODULE_ID, ENTITY, DOCUMENT_ID).
	 * @return array - Workflow states and templates.
	 */
	public static function getDocumentStates($documentType, $documentId = null)
	{
		$arDocumentStates = [];

		if ($documentId != null)
			$arDocumentStates = CBPStateService::GetDocumentStates($documentId);

		$arTemplateStates = CBPWorkflowTemplateLoader::GetDocumentTypeStates(
			$documentType,
			(($documentId != null) ? CBPDocumentEventType::Edit : CBPDocumentEventType::Create),
		);

		return $arDocumentStates + $arTemplateStates;
	}

	public static function getActiveStates(array $documentId, $limit = 0)
	{
		$documentId = CBPHelper::ParseDocumentId($documentId);
		$workflowIds = Bizproc\Workflow\Entity\WorkflowInstanceTable::getIdsByDocument($documentId);

		if (!$workflowIds)
		{
			return [];
		}

		if ($limit > 0 && count($workflowIds) > $limit)
		{
			$workflowIds = array_slice($workflowIds, 0, $limit);
		}

		return CBPStateService::GetDocumentStates($documentId, $workflowIds);
	}

	/**
	 * Method returns workflow state for specified document.
	 *
	 * @param array $documentId - Document id array(MODULE_ID, ENTITY, DOCUMENT_ID).
	 * @param string $workflowId - Workflow id.
	 * @return array - Workflow state array.
	 */
	public static function getDocumentState($documentId, $workflowId)
	{
		$arDocumentState = CBPStateService::GetDocumentStates($documentId, $workflowId);

		return $arDocumentState;
	}

	public static function mergeDocuments($firstDocumentId, $secondDocumentId)
	{
		CBPStateService::MergeStates($firstDocumentId, $secondDocumentId);
		Bizproc\Workflow\Entity\WorkflowInstanceTable::mergeByDocument($firstDocumentId, $secondDocumentId);
		CBPHistoryService::MergeHistory($firstDocumentId, $secondDocumentId);
	}

	/**
	 * Method returns array of events available for specified user and specified state
	 *
	 * @param int $userId - User id.
	 * @param array $arGroups - User groups.
	 * @param array $arState - Workflow state.
	 * @param bool $appendExtendedGroups - Append extended groups.
	 * @return array - Events array array(array("NAME" => event_name, "TITLE" => event_title), ...).
	 * @throws Exception
	 */
	public static function getAllowableEvents($userId, $arGroups, $arState, $appendExtendedGroups = false)
	{
		if (!is_array($arState))
		{
			throw new CBPArgumentTypeException('arState');
		}
		if (!is_array($arGroups))
		{
			throw new CBPArgumentTypeException('arGroups');
		}

		$arGroups = CBPHelper::convertToExtendedGroups($arGroups);
		if ($appendExtendedGroups)
		{
			$arGroups = array_merge($arGroups, CBPHelper::getUserExtendedGroups($userId));
		}
		if (!in_array('group_u' . $userId, $arGroups, true))
		{
			$arGroups[] = 'group_u' . $userId;
		}

		$allowableEvents = [];
		if (is_array($arState['STATE_PARAMETERS']) && $arState['STATE_PARAMETERS'])
		{
			foreach ($arState['STATE_PARAMETERS'] as $parameter)
			{
				$parameter['PERMISSION'] = CBPHelper::convertToExtendedGroups($parameter['PERMISSION']);
				if (!$parameter['PERMISSION'] || array_intersect($arGroups, $parameter['PERMISSION']))
				{
					$allowableEvents[] = [
						'NAME' => $parameter['NAME'],
						'TITLE' => !empty($parameter['TITLE']) ? $parameter['TITLE'] : $parameter['NAME'],
					];
				}
			}
		}

		return $allowableEvents;
	}

	public static function addDocumentToHistory($parameterDocumentId, $name, $userId)
	{
		[$moduleId, $entity, $documentType] = CBPHelper::ParseDocumentId($parameterDocumentId);

		if ($moduleId <> '')
			CModule::IncludeModule($moduleId);

		if (!class_exists($entity))
			return false;

		$runtime = CBPRuntime::GetRuntime();
		$runtime->StartRuntime();

		$historyService = $runtime->GetService("HistoryService");
		$documentService = $runtime->GetService("DocumentService");

		$userId = intval($userId);

		$historyIndex = $historyService->AddHistory(
			[
				"DOCUMENT_ID" => $parameterDocumentId,
				"NAME" => "New",
				"DOCUMENT" => null,
				"USER_ID" => $userId,
			],
		);

		$arDocument = $documentService->GetDocumentForHistory($parameterDocumentId, $historyIndex);
		if (!is_array($arDocument))
			return false;

		$historyService->UpdateHistory(
			$historyIndex,
			[
				"NAME" => $name,
				"DOCUMENT" => $arDocument,
			],
		);

		return $historyIndex;
	}

	/**
	 * Method returns allowable operations for specified user in specified states.
	 * If specified states are not relevant to state machine returns null.
	 * If user has no access returns array().
	 * Else returns operations array(operation, ...).
	 *
	 * @param int $userId - User id.
	 * @param array $arGroups - User groups.
	 * @param array $arStates - Workflow states.
	 * @param bool $appendExtendedGroups - Append extended groups.
	 * @return array|null - Allowable operations.
	 * @throws Exception
	 */
	public static function getAllowableOperations($userId, $arGroups, $arStates, $appendExtendedGroups = false)
	{
		if (!is_array($arStates))
			throw new CBPArgumentTypeException("arStates");
		if (!is_array($arGroups))
			throw new CBPArgumentTypeException("arGroups");

		$arGroups = CBPHelper::convertToExtendedGroups($arGroups);
		if ($appendExtendedGroups)
		{
			$arGroups = array_merge($arGroups, CBPHelper::getUserExtendedGroups($userId));
		}
		if (!in_array("group_u" . $userId, $arGroups))
			$arGroups[] = "group_u" . $userId;

		$result = null;

		foreach ($arStates as $arState)
		{
			if (is_array($arState["STATE_PERMISSIONS"]) && count($arState["STATE_PERMISSIONS"]) > 0)
			{
				if ($result == null)
					$result = [];

				foreach ($arState["STATE_PERMISSIONS"] as $operation => $arOperationGroups)
				{
					$arOperationGroups = CBPHelper::convertToExtendedGroups($arOperationGroups);

					if (count(array_intersect($arGroups, $arOperationGroups)) > 0)
						$result[] = mb_strtolower($operation);
				}
			}
		}

		return $result;
	}

	/**
	 * Method check can operate user specified operation in specified state.
	 * If specified states are not relevant to state machine returns true.
	 * If user can`t do operation return false.
	 * Else returns true.
	 *
	 * @param string $operation - Operation.
	 * @param int $userId - User id.
	 * @param array $arGroups - User groups.
	 * @param array $arStates - Workflows states.
	 * @return bool
	 * @throws Exception
	 */
	public static function canOperate($operation, $userId, $arGroups, $arStates)
	{
		$operation = trim($operation);
		if ($operation == '')
			throw new CBPArgumentNullException("operation");

		$operations = self::GetAllowableOperations($userId, $arGroups, $arStates);
		if ($operations === null)
			return true;

		return in_array($operation, $operations);
	}

	private static function findActiveDebugSession(int $workflowTemplateId): ?Bizproc\Internal\Entity\Debugger\Debug
	{
		$currentUserId = Main\Engine\CurrentUser::get()?->getId();

		if ($currentUserId === null)
		{
			return null;
		}

		return Bizproc\Internal\Container::getDebugService()?->getDebug(
			(int)$currentUserId,
			$workflowTemplateId,
			isEnabled: true,
		);
	}

	/**
	 * Method starts workflow.
	 *
	 * @param int $workflowTemplateId - Template id.
	 * @param array $documentId - Document id array(MODULE_ID, ENTITY, DOCUMENT_ID).
	 * @param array $parameters - Workflow parameters.
	 * @param array $errors - Errors array(array("code" => error_code, "message" => message, "file" => file_path), ...).
	 * @param array|null $parentWorkflow - Parent workflow information.
	 * @param VersionChoice|null $versionChoice - Version of the scheme to execute; chosen by the runtime
	 *     itself when the caller names none.
	 * @param TestRunContext|null $testRunContext - Marks the instance a test run of the template.
	 * @param LastValuesContext|null $lastValuesContext - Capture reserved for the accepted production event.
	 * @return string - Workflow id.
	 */
	public static function startWorkflow(
		$workflowTemplateId,
		$documentId,
		$parameters,
		&$errors,
		$parentWorkflow = null,
		?VersionChoice $versionChoice = null,
		?TestRunContext $testRunContext = null,
		?LastValuesContext $lastValuesContext = null,
	)
	{
		$errors = [];
		$parameters = static::prepareWorkflowParameters($parameters);
		$startDelay = $parameters[static::PARAM_START_WORKFLOW_DELAY] ?? null;
		unset($parameters[static::PARAM_START_WORKFLOW_DELAY]);
		$debugSessionService = null;
		$startDebugSession = null;
		$startFailure = null;

		static $useDelays;
		$useDelays ??= (Main\Config\Option::get('bizproc', 'disable_start_workflow_delay') !== 'Y');
		$shouldStartLater = $useDelays && $startDelay !== null;

		if ($shouldStartLater)
		{
			$parameters[static::PARAM_IGNORE_SIMULTANEOUS_PROCESSES_LIMIT] = true;
		}

		$runtime = CBPRuntime::GetRuntime();
		// A workflow started from inside a debugged one must not leave the outer one tracing into its session.
		$outerDebugSession = $runtime->getDebugSessionService()?->findDebugSession();
		$suspendedDebugger = null;

		try
		{
			$debug = null;
			$disableOwnDebugSession = false;

			if ($testRunContext === null && Feature::isEnabled(ProcessDebuggerFlag::class))
			{
				$debug = static::findActiveDebugSession($workflowTemplateId);
				$disableOwnDebugSession = $debug === null;
			}

			if ($debug !== null)
			{
				$lastValuesContext = RuntimeIntegration::discardForDebug($lastValuesContext);
				$debugSessionService = $runtime->makeDebugger();
				$startDebugSession = $debugSessionService->createSession(
					$debug,
					Bizproc\Internal\Entity\Debugger\DocumentId::createFromArray($documentId),
				);
			}
			elseif ($testRunContext === null)
			{
				$suspendedDebugger = self::suspendTestRunTracing($runtime, $outerDebugSession);
			}

			$wi = $runtime->createWorkflow(
				$workflowTemplateId,
				$documentId,
				$parameters,
				$parentWorkflow,
				$versionChoice,
				$testRunContext,
				$lastValuesContext,
			);
			if ($disableOwnDebugSession)
			{
				$wi->getRootActivity()->disableOwnDebugSession();
			}
			$debugSessionService?->getDebugSession()->setWorkflowId($wi->getInstanceId());

			self::setUsedDocumentFields($wi, $workflowTemplateId);

			if ($shouldStartLater)
			{
				$wi->startLater($startDelay);
			}
			else
			{
				$wi->start();
			}

			return $wi->GetInstanceId();
		}
		catch (Exception $e)
		{
			$startFailure = $e;
			$errors[] = [
				"code" => $e->getCode(),
				"message" => $e->getMessage(),
				"file" => $e->getFile() . " [" . $e->getLine() . "]",
			];
		}
		catch (\Error $e)
		{
			$startFailure = $e;

			throw $e;
		}
		finally
		{
			try
			{
				if ($startDebugSession !== null)
				{
					self::saveStartDebugSession($debugSessionService, $startDebugSession, $startFailure);
				}
			}
			finally
			{
				($debugSessionService ?? $suspendedDebugger)?->restoreSession($outerDebugSession);
			}
		}

		return null;
	}

	private static function saveStartDebugSession(
		Bizproc\Internal\Service\Debugger\DebugSessionServiceInterface $service,
		Bizproc\Internal\Entity\Debugger\DebugSession $session,
		?\Throwable $failure,
	): void
	{
		if ($failure !== null)
		{
			$session->markStartFailed();
			try
			{
				$service->recordUnexpectedThrowable($failure, 'start');
			}
			catch (\Throwable)
			{
				// The journal must not replace the original start failure.
			}

			try
			{
				$service->finish();
			}
			catch (\Throwable)
			{
				// Saving is still attempted if finalizing the journal fails.
			}
		}

		try
		{
			$service->flush();
		}
		catch (\Throwable)
		{
			// Persistence is best effort for both successful and failed starts.
		}
	}

	public static function startDebugWorkflow($workflowTemplateId, $documentId, $parameters, &$errors): ?string
	{
		$errors = [];
		$parameters = static::prepareWorkflowParameters($parameters);

		try
		{
			$workflow = CBPRuntime::getRuntime()->createDebugWorkflow($workflowTemplateId, $documentId, $parameters);
			$workflow->start();

			return $workflow->getInstanceId();
		}
		catch (Exception $e)
		{
			$errors[] = [
				"code" => $e->getCode(),
				"message" => $e->getMessage(),
				"file" => $e->getFile() . " [" . $e->getLine() . "]",
			];
		}

		return null;
	}

	private static function prepareWorkflowParameters($parameters): array
	{
		if (!is_array($parameters))
		{
			$parameters = [$parameters];
		}

		if (!array_key_exists(static::PARAM_TAGRET_USER, $parameters))
		{
			$currentUserId = Main\Engine\CurrentUser::get()->getId();
			$parameters[static::PARAM_TAGRET_USER] = isset($currentUserId) ? "user_{$currentUserId}" : null;
		}

		if (!isset($parameters[static::PARAM_MODIFIED_DOCUMENT_FIELDS]))
		{
			$parameters[static::PARAM_MODIFIED_DOCUMENT_FIELDS] = false;
		}

		if (!isset($parameters[static::PARAM_DOCUMENT_EVENT_TYPE]))
		{
			$parameters[static::PARAM_DOCUMENT_EVENT_TYPE] = CBPDocumentEventType::None;
		}

		if (!CBPRuntime::isValidWorkflowId($parameters[static::PARAM_PRE_GENERATED_WORKFLOW_ID] ?? null))
		{
			$parameters[static::PARAM_PRE_GENERATED_WORKFLOW_ID] = CBPRuntime::generateWorkflowId();
		}

		if (!isset($parameters[static::PARAM_TRIGGER_EVENT_DATA]))
		{
			$parameters[static::PARAM_TRIGGER_EVENT_DATA] = [];
		}

		// the mark of a manual start is either a non-empty surface identifier or no key at all,
		// so an empty value never travels further as a mark of its own
		$manualStartSurface = $parameters[static::PARAM_MANUAL_START_SURFACE] ?? null;
		$manualStartSurface = is_string($manualStartSurface) ? trim($manualStartSurface) : '';
		if ($manualStartSurface === '')
		{
			unset($parameters[static::PARAM_MANUAL_START_SURFACE]);
		}
		else
		{
			$parameters[static::PARAM_MANUAL_START_SURFACE] = $manualStartSurface;
		}

		return $parameters;
	}

	/**
	 * Method auto starts workflow.
	 *
	 * @param array $documentType -  Document type array(MODULE_ID, ENTITY, DOCUMENT_TYPE).
	 * @param int $autoExecute - CBPDocumentEventType (1 = CBPDocumentEventType::Create, 2 = CBPDocumentEventType::Edit).
	 * @param array $documentId - Document id array(MODULE_ID, ENTITY, DOCUMENT_ID).
	 * @param array $arParameters - Workflow parameters.
	 * @param array $arErrors - Errors array(array("code" => error_code, "message" => message, "file" => file_path), ...).
	 */
	public static function autoStartWorkflows($documentType, $autoExecute, $documentId, $arParameters, &$arErrors)
	{
		$arErrors = [];

		$runtime = CBPRuntime::GetRuntime();

		if (!is_array($arParameters))
			$arParameters = [$arParameters];

		if (!isset($arParameters[static::PARAM_TAGRET_USER]))
			$arParameters[static::PARAM_TAGRET_USER] = is_object($GLOBALS["USER"]) ? "user_" . intval($GLOBALS["USER"]->GetID()) : null;

		if (!isset($arParameters[static::PARAM_MODIFIED_DOCUMENT_FIELDS]))
			$arParameters[static::PARAM_MODIFIED_DOCUMENT_FIELDS] = false;

		$arParameters[static::PARAM_DOCUMENT_EVENT_TYPE] = $autoExecute;

		$outerDebugSession = $runtime->getDebugSessionService()?->findDebugSession();
		$suspendedDebugger = self::suspendTestRunTracing($runtime, $outerDebugSession);

		$templates = CBPWorkflowTemplateLoader::SearchTemplatesByDocumentType($documentType, $autoExecute);
		try
		{
			foreach ($templates as $template)
			{
				try
				{
					$wi = $runtime->CreateWorkflow($template['ID'], $documentId, $arParameters);
					self::setUsedDocumentFields($wi, $template['ID']);
					$wi->Start();
				}
				catch (Exception $e)
				{
					$arErrors[] = [
						"code" => $e->getCode(),
						"message" => $e->getMessage(),
						"file" => $e->getFile() . " [" . $e->getLine() . "]",
					];
				}
			}
		}
		finally
		{
			$suspendedDebugger?->restoreSession($outerDebugSession);
		}
	}

	/**
	 * A workflow a test run starts, not debugged itself, is kept out of the trace of the run until its start
	 * is over. Anything started outside of a test run traces as before.
	 */
	private static function suspendTestRunTracing(
		CBPRuntime $runtime,
		?Bizproc\Internal\Entity\Debugger\DebugSession $outerDebugSession,
	): ?Bizproc\Internal\Service\Debugger\DebugSessionServiceInterface
	{
		if ($outerDebugSession?->isTestRun() !== true)
		{
			return null;
		}

		$debugger = $runtime->makeDebugger();
		$debugger->restoreSession(null);

		return $debugger;
	}

	public static function setUsedDocumentFields(CBPWorkflow $workflow, int $tplId): void
	{
		static $usagesCache = [];

		if (!isset($usagesCache[$tplId]))
		{
			$usages = new Usages();

			foreach ($workflow->getRootActivity()->walkRecursive() as $child)
			{
				$sources = $child->collectUsages();
				$usages->addOwnerSources($child->getName(), $sources);
			}

			$usagesCache[$tplId] = $usages->getValuesBySourceType(
				SourceType::DocumentField,
			);
		}

		$workflow->getRootActivity()->setProperties([static::PARAM_USED_DOCUMENT_FIELDS => $usagesCache[$tplId]]);
	}

	/**
	 * Method sends external event to workflow.
	 *
	 * @param string $workflowId - Workflow id.
	 * @param string $workflowEvent - Event name.
	 * @param array $arParameters - Event parameters.
	 * @param array $arErrors - Errors array(array("code" => error_code, "message" => message, "file" => file_path), ...).
	 * @param array|null $documentId - Document type array(MODULE_ID, ENTITY, DOCUMENT_TYPE).
	 */
	public static function sendExternalEvent($workflowId, $workflowEvent, $arParameters, &$arErrors, ?array $documentId = null)
	{
		$arErrors = [];

		if ($documentId !== null)
		{
			try
			{
				$workflowDocumentId = CBPStateService::getStateDocumentId($workflowId);
			}
			catch (Exception)
			{
				$workflowDocumentId = false;
			}

			if (!is_array($workflowDocumentId) || !CBPHelper::isEqualDocument($workflowDocumentId, $documentId))
			{
				$arErrors[] = [
					"code" => 0,
					"message" => GetMessage("BPCGDOC_INVALID_WF_MSGVER_1"),
					"file" => "",
				];

				return;
			}
		}

		try
		{
			CBPRuntime::SendExternalEvent($workflowId, $workflowEvent, $arParameters);
		}
		catch(Exception $e)
		{
			$arErrors[] = [
				"code" => $e->getCode(),
				"message" => $e->getMessage(),
				"file" => $e->getFile() . " [" . $e->getLine() . "]",
			];
		}
	}

	/**
	 * Method terminates workflow.
	 *
	 * @param string $workflowId -  Workflow id.
	 * @param array $documentId - Document type array(MODULE_ID, ENTITY, DOCUMENT_TYPE).
	 * @param array $arErrors - Errors array(array("code" => error_code, "message" => message, "file" => file_path), ...).
	 * @param string $stateTitle - State title (workflow status).
	 * @param WorkflowStopCause|null $cause - Why the workflow is stopped and who stopped it; null - by the system.
	 */
	public static function terminateWorkflow(
		$workflowId,
		$documentId,
		&$arErrors,
		$stateTitle = '',
		?WorkflowStopCause $cause = null,
	)
	{
		$arErrors = [];

		$runtime = CBPRuntime::GetRuntime();

		try
		{
			$workflow = $runtime->GetWorkflow($workflowId, true);
			if ($documentId)
			{
				$d = $workflow->GetDocumentId();
				if ($d[0] != $documentId[0] || $d[1] != $documentId[1] || mb_strtolower($d[2]) !== mb_strtolower($documentId[2]))
					throw new CBPArgumentOutOfRangeException(GetMessage("BPCGDOC_INVALID_WF_MSGVER_1"));
			}
			$workflow->Terminate(null, $stateTitle, $cause);
		}
		catch(Exception $e)
		{
			$arErrors[] = [
				"code" => $e->getCode(),
				"message" => $e->getMessage(),
				"file" => $e->getFile() . " [" . $e->getLine() . "]",
			];

			return false;
		}

		return true;
	}

	/**
	 * @param WorkflowStopCause|null $cause - Why the workflow is stopped, for the termination; null - by the system.
	 */
	public static function killWorkflow(
		$workflowId,
		$terminate = true,
		$documentId = null,
		?WorkflowStopCause $cause = null,
	)
	{
		$errors = [];
		if (is_array($documentId) && $documentId)
		{
			$workflowDocumentId = false;
			try
			{
				$workflowDocumentId = CBPStateService::getStateDocumentId($workflowId);
			}
			catch (Exception $e)
			{
				$errors[] = [
					"code" => $e->getCode(),
					"message" => $e->getMessage(),
					"file" => $e->getFile() . " [" . $e->getLine() . "]",
				];
			}

			if (!$errors && (!is_array($workflowDocumentId) || !CBPHelper::isEqualDocument($workflowDocumentId, $documentId)))
			{
				$errors[] = [
					"code" => 0,
					"message" => GetMessage("BPCGDOC_INVALID_WF_MSGVER_1"),
					"file" => "",
				];
			}
		}
		if ($terminate && !$errors)
		{
			// a stopped workflow has no instance and its termination fails, yet its data is to be deleted all the same
			$terminationErrors = [];
			static::TerminateWorkflow($workflowId, $documentId, $terminationErrors, '', $cause);
		}

		if (!$errors)
		{
			Bizproc\Workflow\Entity\WorkflowInstanceTable::delete($workflowId);
			CBPTaskService::DeleteByWorkflow($workflowId);
			self::killCompletedWorkflowWithoutTasks($workflowId);
		}

		return $errors;
	}

	public static function killCompletedWorkflowWithoutTasks($workflowId): void
	{
		CBPStateService::deleteWorkflow($workflowId);
		Bizproc\Workflow\Entity\WorkflowMetadataTable::deleteByWorkflowId($workflowId);
		// The marks are a companion of the state and the schema of them may be absent altogether - the code
		// of the feature reaches a portal ahead of its tables. This path removes a process on every portal,
		// so it asks the readiness instead of meeting the refusal of the base.
		if (Bizproc\Internal\Service\Pilot\PilotDiagnosticsReadiness::isReady())
		{
			Bizproc\Internal\Model\Pilot\WorkflowPilotStateTable::deleteByWorkflowId($workflowId);
		}
		Bizproc\Result\Entity\ResultTable::deleteByWorkflowId($workflowId);
		// the marker of a run removed without its final save; the daily cleanup of the states without an
		// instance comes here too and takes the rows a failed hit left behind
		(new Bizproc\Internal\Service\ProcessControl\LoopGuard())->dropMarker((string)$workflowId);
		if (!Bizproc\Debugger\Session\Manager::isDebugWorkflow($workflowId))
		{
			CBPTrackingService::deleteByWorkflow($workflowId);
		}

		$event = new Event('bizproc', 'onAfterWorkflowKill', ['ID' => $workflowId]);
		EventManager::getInstance()->send($event);
	}

	/**
	 * Method removes all related document data.
	 * @param array $documentId - Document id array(MODULE_ID, ENTITY, DOCUMENT_ID).
	 * @param array $errors - Errors array(array("code" => error_code, "message" => message, "file" => file_path), ...).
	 */
	public static function onDocumentDelete($documentId, &$errors)
	{
		$errors = [];

		$instanceIds = Bizproc\Workflow\Entity\WorkflowInstanceTable::getIdsByDocument($documentId);
		foreach ($instanceIds as $instanceId)
		{
			static::TerminateWorkflow($instanceId, $documentId, $errors, '', WorkflowStopCause::documentDeleted());
		}

		$debugSession = Bizproc\Debugger\Session\Manager::getActiveSession();
		if ($debugSession && $debugSession->isFixedDocument($documentId))
		{
			Bizproc\Debugger\Listener::getInstance()->onDocumentDeleted();
		}

		\CBPHistoryService::DeleteByDocument($documentId);

		Bizproc\Workflow\Entity\WorkflowUserTable::onDocumentDelete($documentId);

		// Deferred deletion
		Bizproc\Workflow\Entity\WorkflowStateTable::maskAsZombie($documentId);

		//touch runtime
		CBPRuntime::getRuntime()->onDocumentDelete($documentId);
	}

	public static function postTaskForm($arTask, $userId, $arRequest, &$arErrors, $userName = "")
	{
		$activity = $arTask['ACTIVITY'] ?? '';

		if (is_string($activity) && is_array($arTask) && Bizproc\Task\Manager::hasTask($activity))
		{
			$task = Bizproc\Task\Manager::getTask($activity, $arTask, (int)$userId);
			$result = $task?->postTaskForm(is_array($arRequest) ? $arRequest : []);
			if (!$result || !$result->isSuccess())
			{
				$arErrors = [];
				foreach ($result->getErrors() as $error)
				{
					$arErrors[] = [
						'code' => $error->getCode(),
						'message' => $error->getMessage(),
						'file' => null,
						'customData' => $error->getCustomData(),
					];
				}

				return false;
			}

			return true;
		}

		$originalUserId = CBPTaskService::getOriginalTaskUserId($arTask['ID'], $userId);

		return CBPActivity::CallStaticMethod(
			$activity,
			'PostTaskForm',
			[$arTask, $originalUserId, $arRequest, &$arErrors, $userName, $userId],
		);
	}

	public static function showTaskForm($arTask, $userId, $userName = "", $arRequest = null)
	{
		return CBPActivity::CallStaticMethod(
			$arTask["ACTIVITY"],
			"ShowTaskForm",
			[
				$arTask,
				$userId,
				$userName,
				$arRequest,
			],
		);
	}

	/**
	 * @param int $userId Task User Id.
	 * @param int $status Task user status.
	 * @param int|array $ids Task ids.
	 * @param array $errors Error collection.
	 * @param string|null $buttonId Button of the task node the tasks are answered with; others ignore it.
	 * @return bool
	 */
	public static function setTasksUserStatus($userId, $status, $ids = [], &$errors = [], ?string $buttonId = null)
	{
		$filter = [
			'USER_ID' => $userId,
			'STATUS' => CBPTaskStatus::Running,
			'USER_STATUS' => CBPTaskUserStatus::Waiting,
		];
		if ($ids)
		{
			$ids = array_filter(array_map('intval', (array)$ids));
			if ($ids)
				$filter['ID'] = $ids;
		}

		$iterator = CBPTaskService::GetList(['ID'=>'ASC'],
			$filter,
			false,
			false,
			// the task node finds the answered button among the buttons of the task
			['ID', 'NAME', 'WORKFLOW_ID', 'ACTIVITY', 'ACTIVITY_NAME', 'IS_INLINE', 'PARAMETERS']);
		while ($task = $iterator->fetch())
		{
			if ($task['IS_INLINE'] == 'Y')
			{
				$taskErrors = [];
				$request = ['INLINE_USER_STATUS' => $status];
				if ($buttonId !== null && $buttonId !== '')
				{
					// the control the task node reads the pressed button from (CBPTaskNode::CONTROL_BUTTON)
					$request['bptn_button'] = $buttonId;
				}
				self::PostTaskForm($task, $userId, $request, $taskErrors);
				if (!empty($taskErrors))
					foreach ($taskErrors as $error)
						$errors[] = GetMessage('BPCGDOC_ERROR_ACTION_MSGVER_1', ['#NAME#' => $task['NAME'], '#ERROR#' => $error['message']]);
			}
			else
				$errors[] = GetMessage('BPCGDOC_ERROR_TASK_IS_NOT_INLINE_MSGVER_1', ['#NAME#' => $task['NAME']]);

		}

		return true;
	}

	/**
	 * @param int $fromUserId Task current user.
	 * @param int $toUserId Task target user.
	 * @param array|int $ids Task ids.
	 * @param array $errors Error collection.
	 * @param null | array $allowedDelegationType
	 * @return bool
	 * @throws Exception
	 */
	public static function delegateTasks(int $fromUserId, int $toUserId, array|int $ids = [], array &$errors = [], ?array $allowedDelegationType = null): bool
	{
		$filter = [
			'USER_ID' => $fromUserId,
			'STATUS' => CBPTaskStatus::Running,
			'USER_STATUS' => CBPTaskUserStatus::Waiting,
		];

		if ($ids)
		{
			$ids = array_filter(array_map('intval', (array)$ids));
			if ($ids)
			{
				$filter['ID'] = $ids;
			}
		}

		$isSinglePostfix = count($ids) === 1 ? '_SINGLE_MSGVER_1' : '_MSGVER_1';

		$iterator = CBPTaskService::GetList(
			['ID'=>'ASC'],
			$filter,
			false,
			false,
			['ID', 'NAME', 'WORKFLOW_ID', 'ACTIVITY_NAME', 'DELEGATION_TYPE'],
		);
		$found = false;
		$trackingService = null;
		$sendImNotify = CModule::IncludeModule("im");
		$workflowIdsToSync = [];

		while ($task = $iterator->fetch())
		{
			$taskId = $task['ID'];
			$taskName = $task['NAME'];
			$delegationType = (int)$task['DELEGATION_TYPE'];

			if ($delegationType === CBPTaskDelegationType::ExactlyNone)
			{
				$errors[] = Main\Localization\Loc::getMessage('BPCGDOC_ERROR_DELEGATE_2_SINGLE_MSGVER_1');

				continue;
			}

			if ($allowedDelegationType && !in_array($delegationType, $allowedDelegationType, true))
			{
				$errors[] = GetMessage(
					"BPCGDOC_ERROR_DELEGATE_{$delegationType}{$isSinglePostfix}",
					['#NAME#' => $taskName],
				);
			}
			elseif (!CBPTaskService::delegateTask($taskId, $fromUserId, $toUserId))
			{
				$errors[] = GetMessage("BPCGDOC_ERROR_DELEGATE{$isSinglePostfix}", ['#NAME#' => $taskName]);
			}
			else
			{
				$workflowId = $task['WORKFLOW_ID'];
				$activityName = $task['ACTIVITY_NAME'];

				if (!$found)
				{
					$runtime = CBPRuntime::GetRuntime();
					$runtime->StartRuntime();
					/** @var CBPTrackingService $trackingService */
					$trackingService = $runtime->GetService('TrackingService');
				}
				$found = true;

				$trackingService->Write(
					$workflowId,
					CBPTrackingType::Custom,
					$activityName,
					CBPActivityExecutionStatus::Executing,
					CBPActivityExecutionResult::None,
					GetMessage('BPCGDOC_DELEGATE_LOG_TITLE'),
					GetMessage(
						'BPCGDOC_DELEGATE_LOG_MSGVER_1',
						[
							'#NAME#' => $taskName,
							'#FROM#' => '{=user:user_' . $fromUserId . '}',
							'#TO#' => '{=user:user_' . $toUserId . '}',
						],
					),
				);
				$workflowIdsToSync[$workflowId] = true;
				$workflow = WorkflowUserView::create($workflowId, $toUserId);

				if ($sendImNotify && $workflow !== null)
				{
					$processName = $workflow->getProcessName();

					CIMNotify::Add([
						'MESSAGE_TYPE' => IM_MESSAGE_SYSTEM,
						'FROM_USER_ID' => $fromUserId,
						'TO_USER_ID' => $toUserId,
						'NOTIFY_TYPE' => IM_NOTIFY_FROM,
						'NOTIFY_MODULE' => 'bizproc',
						'NOTIFY_EVENT' => 'delegate_task',
						'NOTIFY_TAG' => "BIZPROC|TASK|{$taskId}",
						'MESSAGE' => GetMessage(
							'BPCGDOC_DELEGATE_NOTIFY_TEXT_SIMPLE',
							[
								'#TASK_NAME#' => $taskName,
								'#PROCESS_NAME#' => $processName,
							],
						),
						'PARAMS' => [
							'COMPONENT_ID' => 'BizprocEntity',
							'COMPONENT_PARAMS' => [
								'SUBJECT' => GetMessage('BPCGDOC_DELEGATE_NOTIFY_TEXT_DEFAULT'),
								'ENTITY' => [
									'TITLE' => $processName,
									'HREF' => "/company/personal/bizproc/{$taskId}/",
									'CONTENT_TYPE' => 'text',
									'CONTENT' => [
										'VALUE' => $taskName,
									],
								],
							],
						],
					]);
				}
			}
		}

		if ($workflowIdsToSync)
		{
			foreach (array_keys($workflowIdsToSync) as $workflowId)
			{
				Bizproc\Workflow\Entity\WorkflowUserTable::syncOnTaskUpdated($workflowId);
			}
		}

		return $found;
	}

	public static function getTaskControls($arTask, $userId = 0)
	{
		$activity = $arTask['ACTIVITY'] ?? '';

		if (is_string($activity) && is_array($arTask) && Bizproc\Task\Manager::hasTask($activity))
		{
			return Bizproc\Task\Manager::getTask($activity, $arTask, (int)$userId)?->getTaskControls();
		}

		return CBPActivity::CallStaticMethod($activity, 'getTaskControls', [$arTask, $userId]);
	}

	/**
	 * Method validates parameters values from StartWorkflowParametersShow.
	 *
	 * @param int $templateId - Template id.
	 * @param array $arWorkflowParameters - Workflow parameters.
	 * @param $documentType - Document type array(MODULE_ID, ENTITY, DOCUMENT_TYPE).
	 * @param array $arErrors - Errors array(array("code" => error_code, "message" => message, "file" => file_path), ...).
	 * @param array|null $documentId - The document the workflow is started for
	 *   array(MODULE_ID, ENTITY, DOCUMENT_ID), null for a start without a document.
	 * @return array - Valid Parameters values.
	 */
	public static function startWorkflowParametersValidate(
		$templateId,
		$arWorkflowParameters,
		$documentType,
		&$arErrors,
		?array $documentId = null,
	)
	{
		$arErrors = [];

		$templateId = intval($templateId);
		if ($templateId <= 0)
		{
			$arErrors[] = [
				"code" => "",
				"message" => GetMessage("BPCGDOC_EMPTY_WD_ID_MSGVER_1"),
			];

			return [];
		}

		if (!isset($arWorkflowParameters) || !is_array($arWorkflowParameters))
			$arWorkflowParameters = [];

		$arWorkflowParametersValues = [];

		$arRequest = $_REQUEST;
		foreach ($_FILES as $k => $v)
		{
			if (array_key_exists("name", $v))
			{
				if (is_array($v["name"]))
				{
					$ks = array_keys($v["name"]);
					for ($i = 0, $cnt = count($ks); $i < $cnt; $i++)
					{
						$ar = [];
						foreach ($v as $k1 => $v1)
							$ar[$k1] = $v1[$ks[$i]];

						$arRequest[$k][] = $ar;
					}
				}
				else
				{
					$arRequest[$k] = $v;
				}
			}
		}

		// system start parameters are set by the server only: a form neither fills nor requires them
		$userParameters = SystemParameters::withoutSystem($arWorkflowParameters);
		if (count($userParameters) > 0)
		{
			$arErrorsTmp = [];
			$ar = [];

			foreach ($userParameters as $parameterKey => $arParameter)
			{
				$key = "bizproc" . $templateId . "_" . $parameterKey;
				$ar[$parameterKey] = $arRequest[$key] ?? null;
			}

			// the start is known to the server only, so no value of the request can stand for it
			$ar[ParametersFileUploaderContext::REQUEST_KEY] = new ParametersFileUploaderContext(
				$templateId,
				(array)$documentType,
				$documentId,
			);

			$arWorkflowParametersValues = CBPWorkflowTemplateLoader::CheckWorkflowParameters(
				$userParameters,
				$ar,
				$documentType,
				$arErrors,
			);
		}

		$arWorkflowParametersValues = SystemParameters::shield($arWorkflowParametersValues, $arWorkflowParameters);

		return $arWorkflowParametersValues;
	}

	/**
	 * Method shows parameters form. Validates in StartWorkflowParametersValidate.
	 *
	 * @param int $templateId - Template id.
	 * @param array $arWorkflowParameters - Workflow parameters.
	 * @param string $formName - Form name.
	 * @param bool $bVarsFromForm - false on first form open, else - true.
	 * @param null|array $documentType Document type array(MODULE_ID, ENTITY, DOCUMENT_TYPE).
	 */
	public static function startWorkflowParametersShow($templateId, $arWorkflowParameters, $formName, $bVarsFromForm, $documentType = null)
	{
		$templateId = intval($templateId);
		if ($templateId <= 0)
			return;

		if (!isset($arWorkflowParameters) || !is_array($arWorkflowParameters))
			$arWorkflowParameters = [];

		if ($formName == '')
			$formName = "start_workflow_form1";

		if ($documentType == null)
		{
			$dbResult = CBPWorkflowTemplateLoader::GetList([], ["ID" => $templateId], false, false, ["ID", "MODULE_ID", "ENTITY", "DOCUMENT_TYPE"]);
			if ($arResult = $dbResult->Fetch())
				$documentType = $arResult["DOCUMENT_TYPE"];
		}

		$arParametersValues = [];
		$keys = array_keys($arWorkflowParameters);
		foreach ($keys as $key)
		{
			$v = ($bVarsFromForm ? $_REQUEST["bizproc" . $templateId . "_" . $key] : $arWorkflowParameters[$key]["Default"]);
			if (!is_array($v))
			{
				$arParametersValues[$key] = $v;
			}
			else
			{
				$keys1 = array_keys($v);
				foreach ($keys1 as $key1)
					$arParametersValues[$key][$key1] = $v[$key1];
			}
		}

		$runtime = CBPRuntime::GetRuntime();
		$runtime->StartRuntime();
		$documentService = $runtime->GetService("DocumentService");

		foreach ($arWorkflowParameters as $parameterKey => $arParameter)
		{
			$parameterKeyExt = "bizproc" . $templateId . "_" . $parameterKey;
			?><tr>
				<td align="right" width="40%" valign="top" class="field-name"><?= $arParameter["Required"] ? "<span class=\"required\">*</span> " : ""?><?= htmlspecialcharsbx($arParameter["Name"]) ?>:<?if ($arParameter["Description"] <> '') echo "<br /><small>" . htmlspecialcharsbx($arParameter["Description"]) . "</small><br />";?></td>
				<td width="60%" valign="top"><?php
			echo $documentService->GetFieldInputControl(
				$documentType,
				$arParameter,
				['Form' => $formName, 'Field' => $parameterKeyExt],
				$arParametersValues[$parameterKey] ?? null,
				false,
				true,
			);
			?></td></tr><?php
		}
	}

	public static function addShowParameterInit($module, $type, $document_type, $entity = "", $document_id = '')
	{
		$GLOBALS["BP_AddShowParameterInit_" . $module . "_" . $entity . "_" . $document_type] = 1;
		CUtil::InitJSCore(["window", "ajax"]);

		$dts = self::signDocumentType([$module, $entity, $document_type]);
?>
<script src="/bitrix/js/bizproc/bizproc.js"></script>
<script>
	function BPAShowSelector(id, type, mode, arCurValues)
	{
		<?if($type=="only_users"):?>
		var def_mode = "only_users";
		<?else:?>
		var def_mode = "";
		<?endif?>

		if (!mode)
			mode = def_mode;
		var module = '<?=CUtil::JSEscape($module)?>';
		var entity = '<?=CUtil::JSEscape($entity)?>';
		var documentType = '<?=CUtil::JSEscape($document_type)?>';
		var documentId = '<?=CUtil::JSEscape($document_id)?>';
		var field = document.getElementById(id);
		var hideAuthor = type === 'user' && field && field.getAttribute('data-bp-hide-author') === 'Y';

		var loadAccessLib = (typeof BX.Access === 'undefined');

		var contentUrl = '/bitrix/tools/bizproc/compatible_selector.php?mode=public&bxpublic=Y&lang=<?=LANGUAGE_ID?>'
 			+'&dts=<?=CUtil::JSEscape($dts)?>'
			+(loadAccessLib? '&load_access_lib=Y':'');

		if (mode == "only_users")
		{
			var post = {
				'document_type': documentType,
				'document_id': documentId,
				'fieldName': id,
				'fieldType': type,
				'only_users': 'Y',
				'sessid': '<?= bitrix_sessid() ?>'
			};
			if (hideAuthor)
				post.hideAuthor = 'Y';

			BX.WindowManager.setStartZIndex(1150);
			(new BX.CDialog({
				'content_url': contentUrl,
				'content_post': post,
				'height': 400,
				'width': 485
			})).Show();
		}
		else
		{
			if (typeof arWorkflowConstants === 'undefined')
				arWorkflowConstants = {};

			var workflowTemplateNameCur = workflowTemplateName;
			var workflowTemplateDescriptionCur = workflowTemplateDescription;
			var workflowTemplateAutostartCur = workflowTemplateAutostart;
			var arWorkflowParametersCur = arWorkflowParameters;
			var arWorkflowVariablesCur = arWorkflowVariables;
			var arWorkflowConstantsCur = arWorkflowConstants;
			var arWorkflowTemplateCur = Array(rootActivity.Serialize());

			if (arCurValues)
			{
				if (arCurValues['workflowTemplateName'])
					workflowTemplateNameCur = arCurValues['workflowTemplateName'];
				if (arCurValues['workflowTemplateDescription'])
					workflowTemplateDescriptionCur = arCurValues['workflowTemplateDescription'];
				if (arCurValues['workflowTemplateAutostart'])
					workflowTemplateAutostartCur = arCurValues['workflowTemplateAutostart'];
				if (arCurValues['arWorkflowParameters'])
					arWorkflowParametersCur = arCurValues['arWorkflowParameters'];
				if (arCurValues['arWorkflowVariables'])
					arWorkflowVariablesCur = arCurValues['arWorkflowVariables'];
				if (arCurValues['arWorkflowConstants'])
					arWorkflowConstantsCur = arCurValues['arWorkflowConstants'];
				if (arCurValues['arWorkflowTemplate'])
					arWorkflowTemplateCur = arCurValues['arWorkflowTemplate'];
			}

			var p = {
				'document_type': documentType,
				'document_id': documentId,
				'fieldName': id,
				'fieldType': type,
				'selectorMode': mode,
				'workflowTemplateName': workflowTemplateNameCur,
				'workflowTemplateDescription': workflowTemplateDescriptionCur,
				'workflowTemplateAutostart': workflowTemplateAutostartCur,
				'sessid': '<?= bitrix_sessid() ?>'
			};
			if (hideAuthor)
				p.hideAuthor = 'Y';

			JSToPHPHidd(p, arWorkflowParametersCur, 'arWorkflowParameters');
			JSToPHPHidd(p, arWorkflowVariablesCur, 'arWorkflowVariables');
			JSToPHPHidd(p, arWorkflowConstantsCur, 'arWorkflowConstants');
			JSToPHPHidd(p, arWorkflowTemplateCur, 'arWorkflowTemplate');

			(new BX.CDialog({
				'content_url': contentUrl,
				'content_post': p,
				'height': 425,
				'width': 485
			})).Show();
		}
	}
</script>
<?php
	}

	public static function showParameterField($type, $name, $values, $arParams = [])
	{
		$id = !empty($arParams['id']) ? $arParams['id'] : md5(uniqid('', true));

		$cols = !empty($arParams['size']) ? intval($arParams['size']) : 70;
		$defaultRows = $type == "user" ? 3 : 1;
		$rows = max((isset($arParams['rows']) && $arParams['rows']>0 ? intval($arParams['rows']) : $defaultRows), min(5, ceil(mb_strlen((string)$values) / $cols)));

		if($type == "user")
		{
			$s = '<table cellpadding="0" cellspacing="0" border="0" width="100%"><tr><td valign="top">';
			$s .= '<textarea onkeydown="i' . 'f(event.keyCode==45)BPAShowSelector(\'' . Cutil::JSEscape(htmlspecialcharsbx($id)) . '\', \'' . Cutil::JSEscape($type) . '\');" ';
			$s .= 'rows="' . $rows . '" ';
			$s .= 'cols="' . $cols . '" ';
			$s .= 'name="' . htmlspecialcharsbx($name) . '" ';
			$s .= 'id="' . htmlspecialcharsbx($id) . '" ';
			$s .= 'style="width: 100%"';
			$s .= '>' . htmlspecialcharsbx($values) . '</textarea>';
			$s .= '</td><td valign="top" style="padding-left:4px" width="30">';
			$s .= CBPHelper::renderControlSelectorButton($id, $type, ['title' => GetMessage("BIZPROC_AS_SEL_FIELD_BUTTON") . ' (Insert)']);
			$s .= '</td></tr></table>';
		}
		elseif($type == "bool")
		{
			$s = '<table cellpadding="0" cellspacing="0" border="0" width="100%"><tr><td valign="top" width="30">';
			$s .= '<select name="' . htmlspecialcharsbx($name) . '"><option value=""></option><option value="Y"' . ($values=='Y' ? ' selected' : '') . '>' . GetMessage('MAIN_YES') . '</option><option value="N"' . ($values=='N' ? ' selected' : '') . '>' . GetMessage('MAIN_NO') . '</option>';
			$s .= '</td><td style="padding-left:4px"><textarea ';
			$s .= 'rows="' . $rows . '" ';
			$s .= 'cols="' . $cols . '" ';
			$s .= 'name="' . htmlspecialcharsbx($name) . '_X" ';
			$s .= 'id="' . htmlspecialcharsbx($id) . '" ';
			$s .= 'style="width: 100%"';
			$s .= '>' . ($values=="Y" || $values=="N" ? "" : htmlspecialcharsbx($values));
			$s .= '</textarea></td>';
			$s .= '<td valign="top" style="padding-left:4px" width="30">';
			$s .= CBPHelper::renderControlSelectorButton($id, $type);
			$s .= '</td></tr></table>';
		}
		elseif ($type == 'datetime')
		{
			$s = '<table cellpadding="0" cellspacing="0" border="0" width="100%"><tr><td valign="top"><textarea ';
			$s .= 'rows="' . $rows . '" ';
			$s .= 'cols="' . $cols . '" ';
			$s .= 'name="' . htmlspecialcharsbx($name) . '" ';
			$s .= 'id="' . htmlspecialcharsbx($id) . '" ';
			$s .= 'style="width: 100%"';
			$s .= '>' . htmlspecialcharsbx($values);
			$s .= '</textarea></td><td valign="top" style="padding-left:4px" width="20">' . CAdminCalendar::Calendar(htmlspecialcharsbx($name), "", "", true) . '</td>';
			$s .= '<td valign="top" style="padding-left:4px" width="30">';
			$s .= CBPHelper::renderControlSelectorButton($id, $type);
			$s .= '</td></tr></table>';
		}
		else
		{
			$s = '<table cellpadding="0" cellspacing="0" border="0" width="100%"><tr><td valign="top"><textarea ';
			$s .= 'rows="' . $rows . '" ';
			$s .= 'cols="' . $cols . '" ';
			if (!empty($arParams['maxlength']))
			{
				$s .= 'maxlength="' . intval($arParams['maxlength']) . '" ';
			}
			$s .= 'name="' . htmlspecialcharsbx($name) . '" ';
			$s .= 'id="' . htmlspecialcharsbx($id) . '" ';
			$s .= 'style="width: 100%"';
			$s .= '>' . htmlspecialcharsbx($values);
			$s .= '</textarea></td>';
			$s .= '<td valign="top" style="padding-left:4px" width="30">';
			$s .= CBPHelper::renderControlSelectorButton($id, $type);
			$s .= '</td></tr></table>';
		}

		return $s;
	}

	public static function _ReplaceTaskURL($str, $documentType)
	{
		$baseHref = rtrim((string)(new Uri(''))->toAbsolute(), '/');

		return str_replace(
			['#HTTP_HOST#', '#TASK_URL#', '#BASE_HREF#'],
			[$_SERVER['HTTP_HOST'], ($documentType[0]=="iblock" ? "/bitrix/admin/bizproc_task.php?workflow_id={=Workflow:id}" : "/company/personal/bizproc/{=Workflow:id}/"), $baseHref],
			$str,
			);
	}

	public static function addDefaultWorkflowTemplates($documentType, $additionalModuleId = null)
	{
		if (!empty($additionalModuleId))
		{
			$additionalModuleId = preg_replace("/[^a-z0-9_.]/i", "", $additionalModuleId);
			$arModule = [$additionalModuleId, $documentType[0], 'bizproc'];
		}
		else
		{
			$arModule = [$documentType[0], 'bizproc'];
		}

		$bIn = false;
		foreach ($arModule as $sModule)
		{
			if (file_exists($_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/' . $sModule . '/templates'))
			{
				if($handle = opendir($_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/' . $sModule . '/templates'))
				{
					$bIn = true;
					while(false !== ($file = readdir($handle)))
					{
						if(!is_file($_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/' . $sModule . '/templates/' . $file))
							continue;
						$arFields = false;
						include($_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/' . $sModule . '/templates/' . $file);
						if(is_array($arFields))
						{
							/*
							 * If DOCUMENT_TYPE not defined, use current documentType
							 * Overwise check if DOCUMENT_TYPE equals to current documentType
							 */
							if (!array_key_exists("DOCUMENT_TYPE", $arFields))
								$arFields["DOCUMENT_TYPE"] = $documentType;
							elseif($arFields["DOCUMENT_TYPE"] != $documentType)
								continue;

							$arFields["SYSTEM_CODE"] = $file;
							if(is_object($GLOBALS['USER']))
								$arFields["USER_ID"] = $GLOBALS['USER']->GetID();
							$arFields["MODIFIER_USER"] = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);
							try
							{
								// standard templates come with a module and were published by nobody
								CBPWorkflowTemplateLoader::Add($arFields, markFirstPublication: false);
							}
							catch (Exception $e)
							{
							}
						}
					}
					closedir($handle);
				}
			}
			if ($bIn)
				break;
		}
	}

	/**
	 * Method returns array of workflow templates for specified document type.
	 * Return array example:
	 *    array(
	 *        array(
	 *            "ID" => workflow_id,
	 *            "NAME" => template_name,
	 *            "DESCRIPTION" => template_description,
	 *            "MODIFIED" => modified datetime,
	 *            "USER_ID" => modified by user id,
	 *            "USER_NAME" => modified by user name,
	 *            "AUTO_EXECUTE" => flag CBPDocumentEventType,
	 *            "AUTO_EXECUTE_TEXT" => auto_execute_text,
	 *        ),
	 *        . . .
	 *    )
	 *
	 * @param array $documentType - Document type array(MODULE_ID, ENTITY, DOCUMENT_TYPE).
	 * @param bool $showSystemTemplates Shows system templates.
	 * @return array - Templates array.
	 */
	public static function getWorkflowTemplatesForDocumentType($documentType, $showSystemTemplates = true)
	{
		$arResult = [];
		$filter = [
			"DOCUMENT_TYPE" => $documentType,
			"ACTIVE" => "Y",
			'<AUTO_EXECUTE' => CBPDocumentEventType::Automation,
		];

		if (!$showSystemTemplates)
		{
			$filter['IS_SYSTEM'] = 'N';
		}

		$dbWorkflowTemplate = CBPWorkflowTemplateLoader::GetList(
			['SORT'=>'ASC','NAME'=>'ASC'],
			$filter,
			false,
			false,
			["ID", "NAME", "DESCRIPTION", "MODIFIED", "USER_ID", "AUTO_EXECUTE", "USER_NAME", "USER_LAST_NAME", "USER_LOGIN", "USER_SECOND_NAME", 'PARAMETERS'],
		);
		while ($arWorkflowTemplate = $dbWorkflowTemplate->GetNext())
		{
			$arWorkflowTemplate["USER"] = "(" . $arWorkflowTemplate["USER_LOGIN"] . ")" . (($arWorkflowTemplate["USER_NAME"] <> '' || $arWorkflowTemplate["USER_LAST_NAME"] <> '') ? " " : "") . CUser::FormatName(COption::GetOptionString("bizproc", "name_template", CSite::GetNameFormat(false), SITE_ID), ["NAME" => $arWorkflowTemplate["USER_NAME"], "LAST_NAME" => $arWorkflowTemplate["USER_LAST_NAME"], "SECOND_NAME" => $arWorkflowTemplate["USER_SECOND_NAME"]], false, false);

			$arWorkflowTemplate["AUTO_EXECUTE_TEXT"] = "";

			if ($arWorkflowTemplate["AUTO_EXECUTE"] == CBPDocumentEventType::None)
				$arWorkflowTemplate["AUTO_EXECUTE_TEXT"] .= GetMessage("BPCGDOC_AUTO_EXECUTE_NONE");

			if (($arWorkflowTemplate["AUTO_EXECUTE"] & CBPDocumentEventType::Create) != 0)
			{
				if ($arWorkflowTemplate["AUTO_EXECUTE_TEXT"] <> '')
					$arWorkflowTemplate["AUTO_EXECUTE_TEXT"] .= ", ";
				$arWorkflowTemplate["AUTO_EXECUTE_TEXT"] .= GetMessage("BPCGDOC_AUTO_EXECUTE_CREATE");
			}

			if (($arWorkflowTemplate["AUTO_EXECUTE"] & CBPDocumentEventType::Edit) != 0)
			{
				if ($arWorkflowTemplate["AUTO_EXECUTE_TEXT"] <> '')
					$arWorkflowTemplate["AUTO_EXECUTE_TEXT"] .= ", ";
				$arWorkflowTemplate["AUTO_EXECUTE_TEXT"] .= GetMessage("BPCGDOC_AUTO_EXECUTE_EDIT");
			}

			if (($arWorkflowTemplate["AUTO_EXECUTE"] & CBPDocumentEventType::Delete) != 0)
			{
				if ($arWorkflowTemplate["AUTO_EXECUTE_TEXT"] <> '')
					$arWorkflowTemplate["AUTO_EXECUTE_TEXT"] .= ", ";
				$arWorkflowTemplate["AUTO_EXECUTE_TEXT"] .= GetMessage("BPCGDOC_AUTO_EXECUTE_DELETE");
			}

			$arWorkflowTemplate['HAS_PARAMETERS'] = count($arWorkflowTemplate['PARAMETERS']) > 0;

			$arResult[] = $arWorkflowTemplate;
		}

		return $arResult;
	}

	public static function getNumberOfWorkflowTemplatesForDocumentType($documentType)
	{
		$n = CBPWorkflowTemplateLoader::GetList(
			[],
			["DOCUMENT_TYPE" => $documentType, "ACTIVE"=>"Y"],
			[],
		);

		return $n;
	}

	/**
	 * Method deletes workflow template.
	 *
	 * @param int $id - Template id.
	 * @param array $documentType - Document type array(MODULE_ID, ENTITY, DOCUMENT_TYPE).
	 * @param array $arErrors - Errors array(array("code" => error_code, "message" => message, "file" => file_path), ...).
	 */
	public static function deleteWorkflowTemplate($id, $documentType, &$arErrors)
	{
		$arErrors = [];

		$dbTemplates = CBPWorkflowTemplateLoader::GetList(
			[],
			["ID" => $id, "DOCUMENT_TYPE" => $documentType],
			false,
			false,
			["ID"],
		);
		$arTemplate = $dbTemplates->Fetch();
		if (!$arTemplate)
		{
			$arErrors[] = [
				"code" => 0,
				"message" => str_replace("#ID#", $id, GetMessage("BPCGDOC_INVALID_WF_ID_MSGVER_1")),
				"file" => "",
			];

			return;
		}

		try
		{
			CBPWorkflowTemplateLoader::Delete($id);
		}
		catch (Exception $e)
		{
			$arErrors[] = [
				"code" => $e->getCode(),
				"message" => $e->getMessage(),
				"file" => $e->getFile() . " [" . $e->getLine() . "]",
			];
		}
	}

	/**
	 * Method updates workflow template.
	 *
	 * @param int $id - Template id.
	 * @param array $documentType - Document type array(MODULE_ID, ENTITY, DOCUMENT_TYPE).
	 * @param array $arFields - Data for update.
	 * @param array $arErrors - Errors array(array("code" => error_code, "message" => message, "file" => file_path), ...).
	 */
	public static function updateWorkflowTemplate(
		$id,
		$documentType,
		$arFields,
		&$arErrors,
		?\Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeAttribution $changeAttribution = null,
	)
	{
		$arErrors = [];

		$dbTemplates = CBPWorkflowTemplateLoader::GetList(
			[],
			["ID" => $id, "DOCUMENT_TYPE" => $documentType],
			false,
			false,
			["ID"],
		);
		$arTemplate = $dbTemplates->Fetch();
		if (!$arTemplate)
		{
			$arErrors[] = [
				"code" => 0,
				"message" => str_replace("#ID#", $id, GetMessage("BPCGDOC_INVALID_WF_ID_MSGVER_1")),
				"file" => "",
			];

			return;
		}

		try
		{
			CBPWorkflowTemplateLoader::Update($id, $arFields, changeAttribution: $changeAttribution);
		}
		catch (Exception $e)
		{
			$arErrors[] = [
				"code" => $e->getCode(),
				"message" => $e->getMessage(),
				"file" => $e->getFile() . " [" . $e->getLine() . "]",
			];
		}
	}

	/**
	 * Method checks can user operate specified document with specified operation.
	 *
	 * @param int $operation - operation CBPCanUserOperateOperation.
	 * @param int $userId - User id.
	 * @param array $parameterDocumentId - Document id array(MODULE_ID, ENTITY, DOCUMENT_ID).
	 * @param array $arParameters - Additional parameters.
	 * @return bool
	 */
	public static function canUserOperateDocument($operation, $userId, $parameterDocumentId, $arParameters = [])
	{
		return CBPRuntime::getRuntime()->getDocumentService()->canUserOperateDocument(
			$operation, $userId, $parameterDocumentId, $arParameters,
		);
	}

	/**
	 * Method checks can user operate specified document type with specified operation.
	 *
	 * @param int $operation - operation CBPCanUserOperateOperation.
	 * @param int $userId - User id.
	 * @param array $parameterDocumentType - Document type array(MODULE_ID, ENTITY, DOCUMENT_TYPE).
	 * @param array $arParameters - Additional parameters.
	 * @return bool
	 */
	public static function canUserOperateDocumentType($operation, $userId, $parameterDocumentType, $arParameters = [])
	{
		return CBPRuntime::getRuntime()->getDocumentService()->canUserOperateDocumentType(
			$operation, $userId, $parameterDocumentType, $arParameters,
		);
	}

	/**
	 * Get document admin page URL.
	 *
	 * @param array $parameterDocumentId - Document id array(MODULE_ID, ENTITY, DOCUMENT_ID).
	 * @return ?string - URL.
	 */
	public static function getDocumentAdminPage($parameterDocumentId)
	{
		return CBPRuntime::getRuntime()->getDocumentService()->getDocumentAdminPage(
			$parameterDocumentId,
		);
	}

	/**
	 * @param array $parameterDocumentId Document Id.
	 * @return mixed|string
	 * @throws CBPArgumentNullException
	 */
	public static function getDocumentName($parameterDocumentId)
	{
		return CBPRuntime::getRuntime()->getDocumentService()->getDocumentName(
			$parameterDocumentId,
		);
	}

	/**
	 * Method returns task array for specified user and specified workflow state.
	 * Return array example:
	 *	array(
	 *		array(
	 *			"ID" => task_id,
	 *			"NAME" => task_name,
	 *			"DESCRIPTION" => task_description,
	 *		),
	 *		. . .
	 *	)
	 *
	 * @param int $userId - User id.
	 * @param string $workflowId - Workflow id.
	 * @return array - Tasks.
	 */
	public static function getUserTasksForWorkflow($userId, $workflowId)
	{
		$userId = intval($userId);
		if ($userId <= 0)
			return [];

		$workflowId = trim($workflowId);
		if ($workflowId == '')
			return [];

		$arResult = [];

		$dbTask = CBPTaskService::GetList(
			[],
			["WORKFLOW_ID" => $workflowId, "USER_ID" => $userId, 'STATUS' => CBPTaskStatus::Running],
			false,
			false,
			["ID", "WORKFLOW_ID", "NAME", "DESCRIPTION"],
		);
		while ($arTask = $dbTask->GetNext())
			$arResult[] = $arTask;

		return $arResult;
	}

	public static function prepareFileForHistory($documentId, $fileId, $historyIndex)
	{
		return CBPHistoryService::PrepareFileForHistory($documentId, $fileId, $historyIndex);
	}

	public static function isAdmin()
	{
		global $APPLICATION;

		return $APPLICATION->GetGroupRight("bizproc") >= "W";
	}

	public static function getDocumentFromHistory($historyId, &$arErrors)
	{
		$arErrors = [];

		try
		{
			$historyId = intval($historyId);
			if ($historyId <= 0)
				throw new CBPArgumentNullException("historyId");

			return CBPHistoryService::GetById($historyId);
		}
		catch (Exception $e)
		{
			$arErrors[] = [
				"code" => $e->getCode(),
				"message" => $e->getMessage(),
				"file" => $e->getFile() . " [" . $e->getLine() . "]",
			];
		}

		return null;
	}

	public static function getAllowableUserGroups($parameterDocumentType)
	{
		return CBPRuntime::getRuntime()->getDocumentService()->getAllowableUserGroups(
			$parameterDocumentType,
		);
	}

	public static function onAfterTMDayStart(array $data): void
	{
		if (!CModule::IncludeModule("im"))
		{
			return;
		}

		$userId = (int)$data['USER_ID'];

		$iterator = Bizproc\Workflow\Entity\WorkflowInstanceTable::getList(
			[
				'select' => [new \Bitrix\Main\Entity\ExpressionField('CNT', 'COUNT(\'x\')')],
				'filter' => [
					'=STARTED_BY' => $userId,
					'<OWNED_UNTIL' => Main\Type\DateTime::createFromTimestamp(
						time() - Bizproc\Workflow\Entity\WorkflowInstanceTable::LOCKED_TIME_INTERVAL,
					),
				],
			],
		);
		$row = $iterator->fetch();
		if (!empty($row['CNT']))
		{
			$path = IsModuleInstalled('bitrix24')
				? '/bizproc/bizproc/?type=is_locked'
				: Option::get('bizproc', 'locked_wi_path', '/bizproc/bizproc/?type=is_locked');

			CIMNotify::Add([
				'FROM_USER_ID' => 0,
				'TO_USER_ID' => $userId,
				'NOTIFY_TYPE' => IM_NOTIFY_SYSTEM,
				'NOTIFY_MODULE' => 'bizproc',
				'NOTIFY_EVENT' => 'wi_locked',
				'TITLE' => Main\Localization\Loc::getMessage('BPCGDOC_WI_LOCKED_NOTICE_MESSAGE_DEFAULT_TITLE'),
				'MESSAGE' => Main\Localization\Loc::getMessage(
					'BPCGDOC_WI_LOCKED_NOTICE_MESSAGE_DEFAULT',
					['#PATH#' => $path, '#CNT#' => $row['CNT']],
				),
			]);
		}
	}

	/**
	 * @deprecated
	 * Temporary notification for B24 portal Admins
	 * Ex: CAgent::AddAgent("\CBPDocument::sendB24LimitsNotifyToAdmins();", "bizproc", "N", 43200);
	 * @return string
	 */
	public static function sendB24LimitsNotifyToAdmins()
	{
		return '';
	}

	/**
	 * Method returns map of document fields aliases.
	 * @param array $fields Document fields.
	 * @return array Aliases.
	 */
	public static function getDocumentFieldsAliasesMap($fields)
	{
		if (empty($fields) || !is_array($fields))
		{
			return [];
		}

		$aliases = [];
		foreach ($fields as $key => $property)
		{
			if (isset($property['Alias']))
			{
				$aliases[$property['Alias']] = $key;
			}
		}

		return $aliases;
	}

	/**
	 * Bizproc expression checker. Required for usage from external modules!
	 * Examples: {=Document:IBLOCK_ID}, {=Document:CREATED_BY>printable}, {=SequentialWorkflowActivity1:DocumentApprovers>user,printable}
	 * @param $value
	 * @return bool
	 */
	public static function isExpression($value)
	{
		//go to internal alias
		return CBPActivity::isExpression($value);
	}

	public static function parseExpression($expression)
	{
		$matches = null;
		if (is_string($expression) && preg_match(CBPActivity::ValuePattern, $expression, $matches))
		{
			$result = [
				'object' => $matches['object'],
				'field' => $matches['field'],
				'modifiers' => [],
			];
			if (!empty($matches['mod1']))
				$result['modifiers'][] = $matches['mod1'];
			if (!empty($matches['mod2']))
				$result['modifiers'][] = $matches['mod2'];

			return $result;
		}

		return false;
	}

	public static function signParameters(array $parameters)
	{
		return self::signArray($parameters, 'bizproc_wf_params');
	}

	/**
	 * @param string $unsignedData
	 * @return array
	 */
	public static function unSignParameters($unsignedData)
	{
		return self::unSignArray($unsignedData, 'bizproc_wf_params');
	}

	public static function signDocumentType(array $documentType)
	{
		return self::signArray($documentType, 'bizproc_document_type');
	}

	/**
	 * @param string $unsignedData
	 * @return array|null Document type.
	 */
	public static function unSignDocumentType($unsignedData): ?array
	{
		$dt =  self::unSignArray($unsignedData, 'bizproc_document_type');

		return $dt ?: null;
	}

	private static function signArray(array $source, $salt)
	{
		$signer = new Main\Security\Sign\Signer();
		$jsonData = Main\Web\Json::encode($source);

		return $signer->sign($jsonData, $salt);
	}

	private static function unSignArray(?string $unsignedSource, $salt)
	{
		if ($unsignedSource === null || $unsignedSource === '')
		{
			return [];
		}

		$signer = new Main\Security\Sign\Signer();

		try
		{
			$unsigned = $signer->unsign($unsignedSource, $salt);
			$result = Main\Web\Json::decode($unsigned);
		}
		catch (\Exception $e)
		{
			$result = [];
		}

		return $result;
	}

	public static function getTemplatesForStart(
		$userId,
		$documentType,
		$documentId = null,
		array $parameters = [],
		?Bizproc\Starter\Dto\ContextDto $manualStartContext = null,
	)
	{
		return self::getTemplatesForStartLimited(
			$userId,
			$documentType,
			$documentId,
			$parameters,
			[],
			$manualStartContext,
		);
	}

	/**
	 * Returns startable templates narrowed before access checks and enrichment.
	 *
	 * @param array{templateId?: int, templateIds?: int[], searchQuery?: string, limit?: int} $selection
	 * @return array<int, array{id: int, name: string, description: string, hasParameters: bool,
	 *     isConstantsTuned: bool}>
	 */
	public static function getTemplatesForStartLimited(
		$userId,
		$documentType,
		$documentId = null,
		array $parameters = [],
		array $selection = [],
		?Bizproc\Starter\Dto\ContextDto $manualStartContext = null,
	)
	{
		$limit = isset($selection['limit']) ? (int)$selection['limit'] : null;
		if ($limit !== null && $limit < 1)
		{
			return [];
		}

		if (!isset($parameters['UserGroups']))
		{
			$currentUser = \Bitrix\Main\Engine\CurrentUser::get();
			$currentUserId = $currentUser->getId();

			$parameters['UserGroups'] = (
				$currentUserId !== null && ((int)$currentUserId === (int)$userId)
					? $currentUser->getUserGroups()
					: CUser::GetUserGroup($userId)
			);
		}
		if (!isset($parameters['DocumentStates']))
		{
			$parameters['DocumentStates'] = static::GetDocumentStates($documentType, $documentId);
		}
		$op = CBPCanUserOperateOperation::StartWorkflow;

		$filter = [
			'DOCUMENT_TYPE' => $documentType,
			'ACTIVE' => 'Y',
			'IS_SYSTEM' => 'N',
			'<AUTO_EXECUTE' => CBPDocumentEventType::Automation,
		];

		if (isset($selection['templateId']))
		{
			$templateId = (int)$selection['templateId'];
			if ($templateId < 1)
			{
				return [];
			}

			$filter['ID'] = $templateId;
		}
		elseif (array_key_exists('templateIds', $selection))
		{
			$templateIds = array_values(array_unique(array_filter(
				array_map(
					'intval',
					is_array($selection['templateIds']) ? $selection['templateIds'] : [],
				),
				static fn(int $templateId): bool => $templateId > 0,
			)));
			if ($templateIds === [])
			{
				return [];
			}

			$filter['ID'] = $templateIds;
		}

		$searchQuery = trim((string)($selection['searchQuery'] ?? ''));
		if ($searchQuery !== '')
		{
			$filter['%NAME'] = $searchQuery;
		}

		$templates = [];
		$manualStartAccess = new Bizproc\Internal\Service\WorkflowTemplate\ManualStartAccessService();
		$policyDocumentType = is_array($documentType) ? $documentType : [];
		$policyDocumentId = is_array($documentId) ? $documentId : null;
		$dbWorkflowTemplate = CBPWorkflowTemplateLoader::GetList(
			['SORT' => 'ASC', 'NAME' => 'ASC'],
			array_merge(
				$filter,
				// the list is the manual start point of the document, so the templates a pilot acts on are
				// narrowed here to the ones this employee may see; the key of the condition is its own and
				// does not meet the ones above
				(new PilotVisibilityProvider())->getVisibilityFilter((int)$userId),
			),
			false,
			false,
			["ID", "NAME", "DESCRIPTION", "PARAMETERS", "TYPE"],
		);
		$isModelActive = $manualStartAccess->isModelActiveOn($policyDocumentType, $manualStartContext);
		$chunkSize = self::getStartTemplatesChunkSize($isModelActive);
		foreach (self::fetchRowsInChunks($dbWorkflowTemplate, $chunkSize) as $chunk)
		{
			if ($isModelActive)
			{
				$manualStartAccess->prewarm(
					(int)$userId,
					array_column($chunk, 'TYPE', 'ID'),
					$policyDocumentType,
					$manualStartContext,
				);
			}

			foreach ($chunk as $arWorkflowTemplate)
			{
				$templateId = (int)$arWorkflowTemplate['ID'];
				$parameters['WorkflowTemplateId'] = $arWorkflowTemplate['ID'];

				$isPolicyApplied = $manualStartAccess->isPolicyApplied(
					$templateId,
					$policyDocumentType,
					$manualStartContext,
					(string)($arWorkflowTemplate['TYPE'] ?? ''),
				);

				if ($isPolicyApplied)
				{
					if (
						!$manualStartAccess->canStart(
							(int)$userId,
							$templateId,
							$policyDocumentType,
							$policyDocumentId,
							$parameters,
						)
					)
					{
						continue;
					}
				}
				elseif ($documentId)
				{
					if (!self::CanUserOperateDocument($op, $userId, $documentId, $parameters))
					{
						continue;
					}
				}
				elseif (!self::CanUserOperateDocumentType($op, $userId, $documentType, $parameters))
				{
					continue;
				}

				$templates[] = [
					'id' => $arWorkflowTemplate['ID'],
					'name' => $arWorkflowTemplate['NAME'],
					'description' => $arWorkflowTemplate['DESCRIPTION'],
					'hasParameters' => count($arWorkflowTemplate['PARAMETERS']) > 0,
					'isConstantsTuned' => CBPWorkflowTemplateLoader::isConstantsTuned($arWorkflowTemplate["ID"]),
				];

				if ($limit !== null && count($templates) >= $limit)
				{
					break 2;
				}
			}
		}

		return $templates;
	}

	// without the model rows are streamed one by one, so a limited selection stops at the first match
	private static function getStartTemplatesChunkSize(bool $isModelActive): int
	{
		return $isModelActive ? self::START_TEMPLATES_CHUNK_SIZE : 1;
	}

	private static function fetchRowsInChunks($iterator, int $chunkSize): Generator
	{
		$chunk = [];
		while ($row = $iterator->fetch())
		{
			$chunk[] = $row;
			if (count($chunk) >= $chunkSize)
			{
				yield $chunk;
				$chunk = [];
			}
		}

		if ($chunk)
		{
			yield $chunk;
		}
	}

	public static function getUserGroups(array $parameterDocumentType, array $parameterDocumentId, int $userId)
	{
		return CBPRuntime::getRuntime()->getDocumentService()->getUserGroups(
			$parameterDocumentType, $parameterDocumentId, $userId,
		);
	}
}
