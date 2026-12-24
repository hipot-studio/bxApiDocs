<?php

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Integration\AiAssistant\ActivityAiAutoDescriber;
use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Bizproc\Internal\Service\ProcessControl\LoopGuard;
use Bitrix\Bizproc\Public\Activity\Interface\NodeFailureReporter;
use Bitrix\Bizproc\Public\Activity\Mixins\NodeFailureReporting;
use Bitrix\Bizproc\Public\Dto\ManualStartTrigger;
use Bitrix\Bizproc\Public\Provider\WorkflowTemplate\ManualStartTriggerProvider;
use Bitrix\Bizproc\Public\Service\Workflow\StarterService;
use Bitrix\Bizproc\Starter\Dto\ContextDto;
use Bitrix\Bizproc\Starter\Dto\DocumentDto;
use Bitrix\Bizproc\Starter\Dto\ParentWorkflowDto;
use Bitrix\Bizproc\Starter\Enum\Face;
use Bitrix\Bizproc\Starter\Result\StartResult;

use Bitrix\Crm\Integration\Analytics\Dictionary;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Collection;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPStartWorkflowActivity extends CBPActivity implements
	IBPEventActivity,
	IBPActivityExternalEventListener,
	IBPConfigurableActivity,
	NodeFailureReporter
{
	use NodeFailureReporting;

	private static $templatesCache = [];
	protected $wfId = null;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'DocumentId' => null,
			'TemplateId' => 0,
			'TriggerName' => '',
			'TemplateParameters' => [],
			'UseSubscription' => 'N',

			'WorkflowId' => null,
		];

		$this->SetPropertiesTypes([
			'WorkflowId' => [
				'Type' => 'string',
			],
		]);
	}

	protected function ReInitialize()
	{
		parent::ReInitialize();
		$this->WorkflowId = null;
	}

	public function OnExternalEvent($eventParameters = [])
	{
		if ($this->executionStatus == CBPActivityExecutionStatus::Closed || $this->wfId != $eventParameters[0])
		{
			return;
		}

		$this->Unsubscribe($this);
		$this->workflow->CloseActivity($this);
	}

	public function Subscribe(IBPActivityExternalEventListener $eventHandler)
	{
		if ($eventHandler == null)
		{
			throw new Exception('eventHandler');
		}

		$schedulerService = $this->workflow->GetService("SchedulerService");
		$schedulerService->SubscribeOnEvent($this->workflow->GetInstanceId(), $this->name, 'bizproc', "OnWorkflowComplete", $this->wfId);

		$this->workflow->AddEventHandler($this->name, $eventHandler);
	}

	public function Unsubscribe(IBPActivityExternalEventListener $eventHandler)
	{
		if ($eventHandler == null)
		{
			throw new Exception('eventHandler');
		}

		$schedulerService = $this->workflow->GetService("SchedulerService");
		$schedulerService->UnSubscribeOnEvent($this->workflow->GetInstanceId(), $this->name, 'bizproc', "OnWorkflowComplete", $this->wfId);

		$this->wfId = null;
		$this->workflow->RemoveEventHandler($this->name, $eventHandler);
	}

	public function Cancel()
	{
		if ($this->UseSubscription == 'Y')
		{
			$this->Unsubscribe($this);
		}

		return CBPActivityExecutionStatus::Closed;
	}

	public function Execute()
	{
		if (!$this->TemplateId)
		{
			$this->failWithMessage('BPSWFA_ERROR_TEMPLATE');

			return CBPActivityExecutionStatus::Closed;
		}

		$documentType = $this->getDocumentType();

		$template = self::getTemplate($this->TemplateId);

		if (!$template)
		{
			if ($this->workflow->isDebug())
			{
				$this->writeDebugInfo($this->getDebugInfo([
					'Entity' => '',
					'DocumentType' => ''
				]));
			}

			$this->failWithMessage('BPSWFA_TEMPLATE_NOT_FOUND_ERROR');

			return CBPActivityExecutionStatus::Closed;
		}

		$logMap = [];
		if ($this->workflow->isDebug())
		{
			$logMap = $this->getDebugInfo([
				'Entity' => implode('@', [$template['MODULE_ID'], $template['ENTITY']]),
				'DocumentType' => implode('@', $template['DOCUMENT_TYPE']),
			]);
		}

		if (!$this->DocumentId)
		{
			$this->writeDebugInfo($logMap);

			$this->failWithMessage('BPSWFA_ERROR_DOCUMENT_ID');

			return CBPActivityExecutionStatus::Closed;
		}

		$rootActivity = $this->GetRootActivity();
		$rootDocumentId = $rootActivity->GetDocumentId();
		$templateId = 0;
		if (method_exists($rootActivity, 'GetWorkflowTemplateId'))
		{
			$templateId = $rootActivity->GetWorkflowTemplateId();
			if ((int)$templateId === (int)$this->TemplateId)
			{
				$this->writeDebugInfo($logMap);

				$this->failWithMessage('BPSWFA_SELFSTART_ERROR');

				return CBPActivityExecutionStatus::Closed;
			}
		}

		$trigger = null;
		$targetDocumentType = $template['DOCUMENT_TYPE'];
		$triggerName = (string)$this->TriggerName;
		if (!CBPHelper::isEmptyValue($triggerName))
		{
			$trigger = (new ManualStartTriggerProvider())->findTrigger((int)$this->TemplateId, $triggerName);
			if (!$trigger)
			{
				$this->writeDebugInfo($logMap);

				$this->failWithMessage('BPSWFA_TRIGGER_NOT_FOUND_ERROR');

				return CBPActivityExecutionStatus::Closed;
			}

			$targetDocumentType = $trigger->documentType;
		}

		$documentId = $targetDocumentType;
		$documentId[2] = $this->DocumentId;

		//if Multiple, take only first Id
		if (is_array($documentId[2]))
		{
			$documentId[2] = reset($documentId[2]);
		}

		/** @var CBPDocumentService $documentService */
		$documentService = CBPRuntime::GetRuntime()->GetService('DocumentService');
		$documentId = $documentService->normalizeDocumentId($documentId, $targetDocumentType[2]);

		//hotfix 141709
		if (
			preg_match('/^_[0-9]+$/', $documentId[2])
			&& $documentId[0] === 'crm'
			&& strpos($targetDocumentType[2], 'DYNAMIC_') === 0
		)
		{
			$documentId[2] = $targetDocumentType[2] . $documentId[2];
		}

		//check Document type
		try
		{
			$realDocumentType = $documentService->GetDocumentType($documentId)[2];
		}
		catch (Exception $e)
		{
			$realDocumentType = null;
		}

		if (!$realDocumentType || $realDocumentType != $targetDocumentType[2])
		{
			$this->writeDebugInfo($logMap);

			$mismatchCode = $trigger ? 'BPSWFA_TRIGGER_DOCTYPE_ERROR' : 'BPSWFA_DOCTYPE_ERROR_1';
			$this->failWithMessage($realDocumentType ? $mismatchCode : 'BPSWFA_DOCTYPE_NOT_FOUND_ERROR');

			return CBPActivityExecutionStatus::Closed;
		}

		$this->writeDebugInfo($logMap);

		$parameters = $this->TemplateParameters;
		if (!is_array($parameters))
		{
			$parameters = [];
		}

		if ($template['PARAMETERS'])
		{
			foreach ($template['PARAMETERS'] as $key => $parameter)
			{
				if ($parameter['Type'] == FieldType::USER && !empty($parameters[$key]))
				{
					$userIds = CBPHelper::ExtractUsers($parameters[$key], $rootDocumentId);
					if (is_array($userIds))
					{
						foreach ($userIds as $i => $uid)
						{
							$userIds[$i] = 'user_' . $uid;
						}
					}
					$parameters[$key] = $userIds;
				}
			}
		}

		if (!empty($parameters) && $this->workflow->isDebug())
		{
			$this->writeDebugInfo($this->getDebugInfo($parameters, $template['PARAMETERS']));
		}

		$result =
			$trigger
				? $this->startWorkflowByTrigger($template, $trigger, $documentId, $parameters)
				: $this->startWorkflow($template, $documentId, $parameters)
		;
		$errors = $result->getErrors();
		$workflowIds = $result->getWorkflowIds();
		$this->wfId = (string)($workflowIds[0] ?? '');
		$this->WorkflowId = $this->wfId !== '' ? $this->wfId : null;

		$errorMessage = null;
		if ($errors)
		{
			$errorMessage = $errors[0]->getMessage();
		}
		elseif ($this->wfId === '')
		{
			$errorMessage = ErrorMessage::CREATE_WORKFLOW->get();
		}

		if ($errorMessage !== null)
		{
			if ($this->UseSubscription === 'Y')
			{
				throw new Exception($errorMessage);
			}

			$this->fail(new Error(
				Loc::getMessage('BPSWFA_START_ERROR', ['#MESSAGE#' => $errorMessage]) ?? $errorMessage
			));

			return CBPActivityExecutionStatus::Closed;
		}

		$workflowIsCompleted = false;
		$info = CBPRuntime::GetRuntime()->GetService('StateService')->getWorkflowStateInfo($this->wfId);
		if ($info['WORKFLOW_STATUS'] === null)
		{
			$workflowIsCompleted = true;
		}

		if (
			Loader::includeModule('crm')
			&& method_exists(CCrmBizProcHelper::class, 'sendOperationsAnalytics')
		)
		{
			\CCrmBizProcHelper::sendOperationsAnalytics(
				Dictionary::EVENT_ENTITY_CREATE,
				$this,
				$documentType[2] ?? '',
			);
		}

		if ($workflowIsCompleted || $this->UseSubscription != 'Y' || !$this->wfId)
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$this->Subscribe($this);

		return CBPActivityExecutionStatus::Executing;
	}

	private function failWithMessage(string $messageId): void
	{
		$this->fail(new Error(Loc::getMessage($messageId) ?? '', $messageId));
	}

	protected function getShownFailureCodes(): array
	{
		return [
			'BPSWFA_ERROR_TEMPLATE',
			'BPSWFA_TEMPLATE_NOT_FOUND_ERROR',
			'BPSWFA_ERROR_DOCUMENT_ID',
			'BPSWFA_SELFSTART_ERROR',
			'BPSWFA_DOCTYPE_NOT_FOUND_ERROR',
			'BPSWFA_DOCTYPE_ERROR_1',
			'BPSWFA_TRIGGER_NOT_FOUND_ERROR',
			'BPSWFA_TRIGGER_DOCTYPE_ERROR',
		];
	}

	protected function getFailureMessage(): string
	{
		return Loc::getMessage('BPSWFA_NODE_START_FAILED') ?? 'Could not start the workflow';
	}

	protected function startWorkflow(
		array $template,
		array $documentId,
		array $parameters,
	): StartResult
	{
		if (
			($template['TYPE'] ?? null) === WorkflowTemplateType::Nodes->value
			&& !in_array(
				(int)$template['ID'],
				Container::instance()
					->getManualStartTemplateAvailabilityService()
					->getAvailableTemplateIds([(int)$template['ID'] => $template['DOCUMENT_TYPE']]),
				true,
			)
		)
		{
			return new StartResult();
		}

		return (new StarterService())
			->getStarterForManualDocumentScenario(
				templateIds: [(int)$template['ID']],
				context: new ContextDto('bizproc', Face::BIZPROC),
				document: new DocumentDto(
					complexDocumentId: $documentId,
					complexDocumentType: $template['DOCUMENT_TYPE'],
				),
				parameters: [(int)$template['ID'] => $parameters],
			)
			->setUser($this->getTargetUserId())
			->setSystemParameters($this->addTrustedParameters([], $this->getDeclaredParameters($template)))
			->setParentWorkflow($this->createParentWorkflow())
			->setValidateParameters(false)
			->setCheckConstants(false)
			->start()
		;
	}

	protected function startWorkflowByTrigger(
		array $template,
		ManualStartTrigger $trigger,
		array $documentId,
		array $parameters,
	): StartResult
	{
		return (new StarterService())
			->getStarterForManualTrigger(
				templateId: (int)$template['ID'],
				triggerType: $trigger->type,
				context: new ContextDto('bizproc', Face::BIZPROC),
				document: new DocumentDto(
					complexDocumentId: $documentId,
					complexDocumentType: $trigger->documentType,
				),
				userId: $this->getTargetUserId(),
				parameters: $parameters,
				triggerName: $trigger->name,
			)
			->setSystemParameters($this->addTrustedParameters([], $this->getDeclaredParameters($template)))
			->setParentWorkflow($this->createParentWorkflow())
			->setValidateParameters(false)
			->setCheckConstants(false)
			->start()
		;
	}

	private function getTargetUserId(): int
	{
		return $this->extractTargetUserId($this->getRootActivity()->{CBPDocument::PARAM_TAGRET_USER} ?? null);
	}

	private function createParentWorkflow(): ParentWorkflowDto
	{
		$rootActivity = $this->getRootActivity();
		$parentTemplateId =
			method_exists($rootActivity, 'getWorkflowTemplateId')
				? (int)$rootActivity->getWorkflowTemplateId()
				: 0
		;

		return new ParentWorkflowDto($this->getWorkflowInstanceId(), $parentTemplateId);
	}

	private function getDeclaredParameters(array $template): array
	{
		return is_array($template['PARAMETERS'] ?? null) ? $template['PARAMETERS'] : [];
	}

	/**
	 * The parameters the child may trust because they are set here and never by the settings of the node.
	 *
	 * @param array $declaredParameters the parameters the template of the child declares
	 */
	protected function addTrustedParameters(array $parameters, array $declaredParameters = []): array
	{
		// a workflow started by a stage automation keeps acting on behalf of its initiator
		$initiatorId = $this->getAutomationInitiatorId();
		if ($initiatorId > 0)
		{
			$parameters[CBPDocument::PARAM_AUTOMATION_INITIATOR] = 'user_' . $initiatorId;
		}
		else
		{
			// an explicit null: neither the robot settings nor a same-named template parameter may set it
			$parameters[CBPDocument::PARAM_AUTOMATION_INITIATOR] = null;
		}
		// the value above is set here and not by the robot settings, so the child may trust it
		$parameters[CBPDocument::PARAM_AUTOMATION_INITIATOR_TRUSTED] = true;

		// a run started by a process control handler, at any depth, is heard by no process control node;
		// an explicit null keeps the settings of the node from marking the child. A parameter of that name
		// declared by the template of the child is its own: the marker goes to the mark of the root instead
		if (!array_key_exists(CBPDocument::PARAM_PROCESS_CONTROL_GUARD, $declaredParameters))
		{
			$parameters[CBPDocument::PARAM_PROCESS_CONTROL_GUARD] =
				(new LoopGuard())->getOriginWorkflowId($this->getRootActivity())
			;
		}

		return $parameters;
	}

	protected function extractTargetUserId(mixed $targetUser): int
	{
		if (!is_scalar($targetUser))
		{
			return 0;
		}

		return (int)CBPHelper::stripUserPrefix((string)$targetUser);
	}

	public static function GetPropertiesDialog(
		$documentType,
		$activityName,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$currentValues = null,
		$formName = "",
		$popupWindow = null,
		$siteId = ''
	)
	{
		$dialog = new \Bitrix\Bizproc\Activity\PropertiesDialog(__FILE__, [
			'documentType' => $documentType,
			'activityName' => $activityName,
			'workflowTemplate' => $arWorkflowTemplate,
			'workflowParameters' => $arWorkflowParameters,
			'workflowVariables' => $arWorkflowVariables,
			'currentValues' => $currentValues,
			'formName' => $formName,
			'siteId' => $siteId,
		]);

		$currentTemplateId = '';
		$templateParametersRender = '';

		if (!is_array($currentValues))
		{
			$currentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
			if (isset($currentActivity['Properties']['DocumentId']))
			{
				$currentValues['document_id'] = $currentActivity['Properties']['DocumentId'];
			}
			if (isset($currentActivity['Properties']['TemplateId']))
			{
				$currentValues['template_id'] = $currentActivity['Properties']['TemplateId'];
			}
			if (isset($currentActivity['Properties']['TemplateParameters']))
			{
				$currentValues['template'] = $currentActivity['Properties']['TemplateParameters'];
			}
			if (isset($currentActivity['Properties']['UseSubscription']))
			{
				$currentValues['use_subscription'] = $currentActivity['Properties']['UseSubscription'];
			}
		}
		else
		{
			$currentValues['template'] = self::extractTemplateParameterValues(
				$documentType,
				$currentValues['template_id'],
				$currentValues
			);
		}

		if (!empty($currentValues['template_id']))
		{
			$template = self::getTemplate($currentValues['template_id']);
			if ($template)
			{
				$currentTemplateId = $template['ID'];

				if (!is_array($currentValues['template']))
				{
					$currentValues['template'] = [];
				}
			}
		}

		if ($currentTemplateId)
		{
			if ($formName === 'bizproc_automation_robot_dialog')
			{
				$templateParametersRender = self::renderRobotTemplateParametersForm(
					$dialog,
					$currentTemplateId,
					$currentValues['template']
				);
			}
			else
			{
				$templateParametersRender = self::renderTemplateParametersForm(
					$documentType,
					$currentTemplateId,
					$formName,
					$currentValues['template']
				);
			}
		}

		$dialog->setMap([
			'DOCUMENT_ID' => [
				'Name' => Bitrix\Main\Localization\Loc::getMessage('BPSWFA_PD_DOCUMENT_ID'),
				'FieldName' => 'document_id',
				'Type' => FieldType::STRING,
				'Required' => true,
			],
		]);

		$dialog->setRuntimeData([
			'isAdmin' => static::checkAdminPermissions(),
			'documentType' => $documentType,

			'entities' => [],
			'types' => [],
			'templates' => [],

			'documentId' => !empty($currentValues['document_id']) ? $currentValues['document_id'] : null,
			'useSubscription' => $currentValues['use_subscription'] ?? 'N',
			'currentEntity' => '',
			'currentType' => '',
			'currentTemplateId' => $currentTemplateId,
			'templateParametersRender' => $templateParametersRender,

			'formName' => $formName,
		]);

		return $dialog;
	}

	private static function getEntities(CBPDocumentService $documentService): array
	{
		$entities = [];

		$entityIterator = CBPWorkflowTemplateLoader::GetList(
			['MODULE_ID' => 'ASC'],
			['<AUTO_EXECUTE' => CBPDocumentEventType::Automation],
			['MODULE_ID', 'ENTITY'],
			false,
			['MODULE_ID', 'ENTITY']
		);

		while ($row = $entityIterator->fetch())
		{
			$entityName = $documentService->getEntityName($row['MODULE_ID'], $row['ENTITY']);
			if ($entityName)
			{
				$entities[$row['MODULE_ID'] . '@' . $row['ENTITY']] = $entityName;
			}
		}

		asort($entities);

		return $entities;
	}

	public static function GetPropertiesDialogValues(
		$documentType,
		$activityName,
		&$workflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$currentValues,
		&$errors
	)
	{
		$errors = [];

		$properties = [
			'DocumentId' => $currentValues['document_id'],
			'TemplateId' => $currentValues['template_id'],
			'UseSubscription' => isset($currentValues['use_subscription']) && $currentValues['use_subscription'] == 'Y' ? 'Y' : 'N',
			'TemplateParameters' => self::extractTemplateParameterValues($documentType, $currentValues['template_id'], $currentValues, $errors),
		];
		$isNewDesignerForm = array_key_exists('trigger_name', $currentValues);
		if ($isNewDesignerForm)
		{
			$triggerName = $currentValues['trigger_name'];
			$properties['TriggerName'] = is_scalar($triggerName) ? (string)$triggerName : '';
		}

		if (count($errors) > 0)
		{
			return false;
		}

		$errors = self::ValidateProperties($properties, new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser));
		if (
			$isNewDesignerForm
			&& CBPHelper::isEmptyValue($properties['TriggerName'])
			&& (new ManualStartTriggerProvider())->isTriggerChoiceRequired((int)$properties['TemplateId'])
		)
		{
			$errors[] = [
				'code' => 'NotExist',
				'parameter' => 'TriggerName',
				'message' => Loc::getMessage('BPSWFA_TRIGGER_REQUIRED_ERROR') ?? '',
			];
		}
		if (count($errors) > 0)
		{
			return false;
		}

		$currentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($workflowTemplate, $activityName);
		$currentActivity["Properties"] = $properties;

		return true;
	}

	public static function ValidateProperties($testProperties = [], ?CBPWorkflowTemplateUser $user = null)
	{
		$errors = [];

		if (!static::checkAdminPermissions())
		{
			$errors[] = [
				"code" => "AccessDenied",
				"parameter" => "Admin",
				"message" => GetMessage("BPSWFA_ACCESS_DENIED_1"),
			];

			return array_merge($errors, parent::ValidateProperties($testProperties, $user));
		}

		if (empty($testProperties['DocumentId']))
		{
			$errors[] = ["code" => "NotExist", "parameter" => "DocumentId", "message" => GetMessage("BPSWFA_ERROR_DOCUMENT_ID")];
		}

		if (empty($testProperties['TemplateId']))
		{
			$errors[] = ["code" => "NotExist", "parameter" => "TemplateId", "message" => GetMessage("BPSWFA_ERROR_TEMPLATE")];
		}

		$template = self::getTemplate($testProperties['TemplateId']);
		if ($template && $template['PARAMETERS'])
		{
			foreach ($template['PARAMETERS'] as $key => $parameter)
			{
				$value = $testProperties['TemplateParameters'][$key] ?? null;
				if (CBPHelper::getBool($parameter['Required']) && CBPHelper::isEmptyValue($value))
				{
					$errors[] = [
						"code" => "NotExist",
						"parameter" => "TemplateParameters_" . $key,
						"message" => GetMessage("BPSWFA_TEMPLATE_PARAMETERS_ERROR", ['#NAME#' => $parameter['Name']]),
					];
				}
			}
		}

		$triggerName = (string)($testProperties['TriggerName'] ?? '');
		if (
			$template
			&& !CBPHelper::isEmptyValue($triggerName)
			&& !(new ManualStartTriggerProvider())->findTrigger((int)($testProperties['TemplateId'] ?? 0), $triggerName)
		)
		{
			$errors[] = [
				'code' => 'NotExist',
				'parameter' => 'TriggerName',
				'message' => Loc::getMessage('BPSWFA_TRIGGER_NOT_FOUND_ERROR') ?? '',
			];
		}

		return array_merge($errors, parent::ValidateProperties($testProperties, $user));
	}

	public static function getAjaxResponse($request)
	{
		$result = false;
		if (!static::checkAdminPermissions())
		{
			return $result;
		}

		if (!empty($request['entity']))
		{
			$result = ['types' => self::getTypesList($request['entity'])];
		}

		if (!empty($request['document']))
		{
			$result = ['templates' => self::getTemplatesList($request['document'])];
		}

		if (!empty($request['template_id']) && !empty($request['form_name']))
		{
			if (isset($request['isRobot']) && $request['isRobot'] === 'y')
			{
				$result = self::renderRobotTemplateParametersForm(
					self::jsObjectToPropertiesDialog($request['properties_dialog']),
					$request['template_id']
				);
			}
			else
			{
				$result = self::renderTemplateParametersForm(
					$request['document_type'],
					$request['template_id'],
					$request['form_name']
				);
			}
		}

		if (!empty($request['template_triggers']))
		{
			$result = self::getTemplateTriggerSettings((int)$request['template_triggers']);
		}

		if (!empty($request['template_parameters']))
		{
			$result = ['parameters' => [], 'warning' => null];

			$formDocumentType = $request['document_type'] ?? null;
			$isDocumentType =
				is_array($formDocumentType)
				&& count($formDocumentType) === 3
				&& count(array_filter($formDocumentType, 'is_string')) === 3
			;
			$template = $isDocumentType ? self::getTemplate($request['template_parameters']) : null;
			if ($template)
			{
				$result = self::buildTemplateParameterControls(array_values($formDocumentType), $template, null);
			}
		}

		return $result;
	}

	protected static function jsObjectToPropertiesDialog(array $dialog)
	{
		return new \Bitrix\Bizproc\Activity\PropertiesDialog(__FILE__, [
			'documentType' => $dialog['documentType'],
			'activityName' => $dialog['activityName'],
			'workflowTemplate' => $dialog['workflowTemplate'] ?? [],
			'workflowParameters' => $dialog['workflowParameters'] ?? [],
			'currentValues' => $dialog['currentValues'] ?? [],
			'formName' => $dialog['formName'],
			'siteId' => $dialog['siteId'],
		]);
	}

	private static function checkAdminPermissions()
	{
		$user = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);

		return $user->isAdmin();
	}

	private static function getTypesList($entityId)
	{
		$runtime = CBPRuntime::GetRuntime();
		/** @var CBPDocumentService $documentService */
		$documentService = $runtime->GetService("DocumentService");

		[$moduleId, $entity] = explode('@', $entityId);
		$result = [];

		$iterator = CBPWorkflowTemplateLoader::GetList(
			['MODULE_ID' => 'ASC'],
			['MODULE_ID' => $moduleId, 'ENTITY' => $entity],
			['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE'],
			false,
			['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE']
		);
		while ($row = $iterator->fetch())
		{
			$name = $documentService->getDocumentTypeName($row['DOCUMENT_TYPE']);
			if ($name)
				$result[] = ['name' => $name, 'id' => implode('@', $row['DOCUMENT_TYPE'])];
		}

		return $result;
	}

	private static function getTemplatesList($document)
	{
		$result = [];
		$documentType = explode('@', $document);

		$iterator = CBPWorkflowTemplateLoader::GetList(
			['NAME' => 'ASC'],
			[
				'DOCUMENT_TYPE' => $documentType,
				'<AUTO_EXECUTE' => CBPDocumentEventType::Automation,
			],
			false,
			false,
			['ID', 'NAME', 'TYPE']
		);
		$templates = [];
		while ($row = $iterator->fetch())
		{
			$templates[] = $row;
		}

		$nodeDocumentTypes = [];
		foreach ($templates as $template)
		{
			if (($template['TYPE'] ?? null) === WorkflowTemplateType::Nodes->value)
			{
				$nodeDocumentTypes[(int)$template['ID']] = $documentType;
			}
		}
		$availableNodeTemplateIds = Container::instance()
			->getManualStartTemplateAvailabilityService()
			->getAvailableTemplateIds($nodeDocumentTypes)
		;
		Collection::normalizeArrayValuesByInt($availableNodeTemplateIds, false);
		$availableNodeTemplateIdSet = array_fill_keys($availableNodeTemplateIds, true);

		foreach ($templates as $template)
		{
			if (
				($template['TYPE'] ?? null) === WorkflowTemplateType::Nodes->value
				&& !isset($availableNodeTemplateIdSet[(int)$template['ID']])
			)
			{
				continue;
			}

			$result[] = ['name' => $template['NAME'], 'id' => $template['ID']];
		}

		return $result;
	}

	private static function getTemplate($id)
	{
		$id = (int)$id;
		if (!isset(self::$templatesCache[$id]))
		{
			$iterator = CBPWorkflowTemplateLoader::GetList(
				[],
				["ID" => $id],
				false,
				false,
				["ID", 'NAME', "MODULE_ID", "ENTITY", "DOCUMENT_TYPE", 'PARAMETERS', 'TYPE'],
			);
			self::$templatesCache[$id] = $iterator->fetch();
		}

		return self::$templatesCache[$id];
	}

	private static function extractTemplateParameterValues($documentType, $templateId, $request, &$errors = [])
	{
		$template = self::getTemplate($templateId);
		$result = [];

		if ($template && $template['PARAMETERS'])
		{
			$runtime = CBPRuntime::GetRuntime();
			/** @var CBPDocumentService $documentService */
			$documentService = $runtime->GetService("DocumentService");

			foreach ($template['PARAMETERS'] as $key => $parameter)
			{
				$dt = $parameter['Type'] == FieldType::USER ? $documentType : $template['DOCUMENT_TYPE'];
				$result[$key] = $documentService->GetFieldInputValue(
					$dt,
					$parameter,
					'bpswfatemplate_' . $key,
					$request,
					$errors
				);
			}
		}

		return $result;
	}

	private static function renderTemplateParametersForm(
		$documentType,
		$templateId,
		$formName,
		array $currentValues = []
	)
	{
		$result = '';
		$template = self::getTemplate($templateId);
		if ($template)
		{
			if (!empty($template['PARAMETERS']))
			{
				$runtime = CBPRuntime::GetRuntime();
				/** @var CBPDocumentService $documentService */
				$documentService = $runtime->GetService("DocumentService");

				$result .= '<tr><td colspan="2" align="center">' . GetMessage('BPSWFA_TEMPLATE_PARAMETERS') . ':</td></tr>';
				foreach ($template['PARAMETERS'] as $key => $parameter)
				{
					$parameterKeyExt = 'bpswfatemplate_' . $key;
					$parameterValue = $currentValues[$key] ?? $parameter['Default'];
					$dt = $parameter['Type'] == FieldType::USER ? $documentType : $template['DOCUMENT_TYPE'];

					$result .= '<tr>
					<td align="right" width="40%" valign="top" class="adm-detail-content-cell-l">'
						. ($parameter['Required'] ? '<span class="adm-required-field">*' : '') . htmlspecialcharsbx($parameter['Name'])
						. ($parameter['Required'] ? '</span>' : '') . ':</td>
					<td width="60%" valign="top" class="adm-detail-content-cell-r">' . $documentService->GetFieldInputControl(
							$dt,
							$parameter,
							['Form' => $formName, 'Field' => $parameterKeyExt],
							$parameterValue,
							true
						)
						. '</td></tr>';
				}
			}
		}

		return $result;
	}

	private static function renderRobotTemplateParametersForm($dialog, $templateId, array $currentValues = [])
	{
		$result = '';
		$template = self::getTemplate($templateId);
		if ($template)
		{
			if ($dialog->getDocumentType() === null)
			{
				$dialog->setDocumentType($template['DOCUMENT_TYPE']);
			}

			if (!empty($template['PARAMETERS']))
			{
				$result .= '<div class="bizproc-automation-popup-settings">';
				$result .= GetMessage('BPSWFA_TEMPLATE_PARAMETERS') . ": ";
				$result .= '</div>';

				foreach ($template['PARAMETERS'] as $fieldId => $field)
				{
					$field['FieldName'] = 'bpswfatemplate_' . $fieldId;
					$result .= '<div class="bizproc-automation-popup-settings">';
					$result .= '<span class=bizproc-automation-popup-settings-title>'
						. htmlspecialcharsbx($field['Name'])
						. ': </span>'
					;

					$result .= $dialog->renderFieldControl($field, $currentValues[$fieldId] ?? null);

					$result .= '</div>';
				}
			}
		}

		return $result;
	}

	protected static function getPropertiesMap(array $documentType, array $context = []): array
	{
		if (($context[ActivityAiAutoDescriber::CONTEXT_AI_DESCRIPTION] ?? false) === true)
		{
			return self::getChainPropertiesMap(
				$documentType,
				$context['currentEntity'] ?? null,
				$context['currentType'] ?? null,
			);
		}

		// Only the form passes the slice of the template: the other readers of the map get the schema alone.
		$isForm = array_key_exists('Template', $context);

		if ($isForm && !static::checkAdminPermissions())
		{
			return [
				'AccessWarning' => [
					'Name' => '',
					'FieldName' => 'access_warning',
					'Type' => FieldType::CUSTOM,
					'CustomType' => 'StartWorkflowAccessWarning',
					'Settings' => ['message' => Loc::getMessage('BPSWFA_ACCESS_DENIED_1')],
				],
			];
		}

		$parametersSettings = [];
		$triggerSettings = [];
		if ($isForm)
		{
			$properties = $context['Properties'];
			$template = self::getTemplate($properties['TemplateId'] ?? 0);
			$triggerSettings = self::getTemplateTriggerSettings($template ? (int)$template['ID'] : 0) + [
				'placeholder' => Loc::getMessage('BPSWFA_RPD_TRIGGER_EMPTY'),
				'loadErrorMessage' => Loc::getMessage('BPSWFA_TEMPLATE_TRIGGERS_LOAD_ERROR'),
				'requiredErrorMessage' => Loc::getMessage('BPSWFA_TRIGGER_REQUIRED_ERROR') ?? '',
			];
			$savedValues = is_array($properties['TemplateParameters'] ?? null) ? $properties['TemplateParameters'] : [];

			$parametersSettings = [
				'documentType' => $documentType,
				'loadErrorMessage' => Loc::getMessage('BPSWFA_TEMPLATE_PARAMETERS_LOAD_ERROR'),
			] + (
				$template
					? self::buildTemplateParameterControls($documentType, $template, $savedValues)
					: ['parameters' => [], 'warning' => null]
			);
		}

		return [
			'DocumentId' => [
				'Name' => Loc::getMessage('BPSWFA_RPD_DOCUMENT_ID'),
				'FieldName' => 'document_id',
				'Type' => FieldType::STRING,
				'Required' => true,
			],
			'TemplateId' => [
				'Name' => Loc::getMessage('BPSWFA_RPD_TEMPLATE'),
				'FieldName' => 'template_id',
				'Type' => FieldType::CUSTOM,
				'CustomType' => 'StartWorkflowTemplate',
				'Required' => true,
				// A template that is gone is shown empty, as the old dialog does.
				'Getter' => static fn($dialog, $property, $activity) =>
					(($t = self::getTemplate($activity['Properties']['TemplateId'] ?? 0)) ? (string)$t['ID'] : '')
				,
			],
			'TriggerName' => [
				'Name' => Loc::getMessage('BPSWFA_RPD_TRIGGER'),
				'FieldName' => 'trigger_name',
				'Type' => FieldType::CUSTOM,
				'CustomType' => 'StartWorkflowTrigger',
				'Required' => false,
				'Settings' => $triggerSettings,
			],
			'UseSubscription' => [
				'Name' => Loc::getMessage('BPSWFA_RPD_USE_SUBSCRIPTION'),
				'FieldName' => 'use_subscription',
				'Type' => FieldType::BOOL,
				'Required' => false,
				'AllowSelection' => false,
			],
			'TemplateParameters' => [
				'Name' => Loc::getMessage('BPSWFA_TEMPLATE_PARAMETERS'),
				'FieldName' => 'template_parameters',
				'Type' => FieldType::CUSTOM,
				'CustomType' => 'StartWorkflowParameters',
				'Settings' => $parametersSettings,
			],
		];
	}

	/**
	 * @return array{triggers: list<array{name: string, title: string}>, isRequired: bool}
	 */
	private static function getTemplateTriggerSettings(int $templateId): array
	{
		$provider = new ManualStartTriggerProvider();
		$options = [];
		foreach ($provider->getTriggers($templateId) as $trigger)
		{
			$options[] = ['name' => $trigger->name, 'title' => $trigger->title];
		}

		return [
			'triggers' => $options,
			'isRequired' => $options && $provider->isTriggerChoiceRequired($templateId),
		];
	}

	/**
	 * The parameters of the template as the form renders them. The user parameters are rendered under the
	 * document type of the form and the rest under the one of the template, the way the parsing reads them; the
	 * parameters of a document type the user may not view are left out and the warning is given instead.
	 *
	 * @param array|null $savedValues Null gives every parameter its default.
	 *
	 * @return array{parameters: list<array{key: string, property: array, value: mixed, documentType: array}>,
	 *     warning: string|null}
	 */
	private static function buildTemplateParameterControls(
		array $formDocumentType,
		array $template,
		?array $savedValues,
	): array
	{
		$parameters = [];
		$isAnyWithheld = false;
		$canRender = [];

		foreach ((is_array($template['PARAMETERS'] ?? null) ? $template['PARAMETERS'] : []) as $key => $parameter)
		{
			$isUser = ($parameter['Type'] ?? null) == FieldType::USER;
			$documentType = $isUser ? $formDocumentType : $template['DOCUMENT_TYPE'];

			$batch = $isUser ? 'form' : 'template';
			$canRender[$batch] ??= self::canRenderUnderDocumentType($documentType);
			if (!$canRender[$batch])
			{
				$isAnyWithheld = true;

				continue;
			}

			$property = $parameter;
			$property['FieldName'] = 'bpswfatemplate_' . $key;
			$property['Required'] = CBPHelper::getBool($parameter['Required'] ?? false);

			$parameters[] = [
				'key' => (string)$key,
				'property' => $property,
				'value' =>
					$savedValues !== null && isset($savedValues[$key])
						? $savedValues[$key]
						: ($parameter['Default'] ?? null)
				,
				'documentType' => $documentType,
			];
		}

		return [
			'parameters' => $parameters,
			'warning' => $isAnyWithheld ? Loc::getMessage('BPSWFA_TEMPLATE_PARAMETERS_ACCESS_WARNING') : null,
		];
	}

	/**
	 * The right the engine of the fields renders the controls under ({@see \Bitrix\Bizproc\Controller\FieldType}):
	 * an administrator of the portal is not asked, anyone else needs to view the workflows of the document type.
	 */
	private static function canRenderUnderDocumentType(array $documentType): bool
	{
		$user = CurrentUser::get();
		if ($user->isAdmin())
		{
			return true;
		}

		return (bool)CBPDocument::canUserOperateDocumentType(
			CBPCanUserOperateOperation::ViewWorkflow,
			(int)$user->getId(),
			$documentType,
		);
	}

	/** The chain entity - document type - template the debug log and the AI describer read. */
	private static function getChainPropertiesMap(
		array $documentType,
		?string $currentEntity,
		?string $currentType,
	): array
	{
		$runtime = CBPRuntime::GetRuntime();
		/** @var CBPDocumentService $documentService */
		$documentService = $runtime->GetService("DocumentService");

		return [
			'DocumentId' => [
				'Name' => \Bitrix\Main\Localization\Loc::getMessage('BPSWFA_RPD_DOCUMENT_ID'),
				'Type' => 'string',
				'Multiple' => false,
				'Required' => true,
			],
			'Entity' => [
				'Name' => \Bitrix\Main\Localization\Loc::getMessage('BPSWFA_RPD_ENTITY'),
				'Multiple' => false,
				'Required' => true,
				'Type' => 'select',
				'Options' => static::getEntities($documentService),
			],
			'DocumentType' => [
				'Name' => \Bitrix\Main\Localization\Loc::getMessage('BPSWFA_RPD_DOCUMENT_TYPE'),
				'Multiple' => false,
				'Required' => true,
				'Type' => 'select',
				'Options' => $currentEntity ? static::getTypesList($currentEntity) : [],
			],
			'TemplateId' => [
				'Name' => \Bitrix\Main\Localization\Loc::getMessage('BPSWFA_RPD_TEMPLATE'),
				'Multiple' => false,
				'Required' => true,
				'Type' => 'select',
				'Options' => $currentType ? static::getTemplatesList($currentType) : [],
			],
			'UseSubscription' => [
				'Name' => \Bitrix\Main\Localization\Loc::getMessage('BPSWFA_RPD_USE_SUBSCRIPTION'),
				'Multiple' => false,
				'Type' => 'bool',
				'Required' => false
			],
		];
	}

	protected function getDebugInfo(array $values = [], array $map = []): array
	{
		if (!$this->workflow->isDebug())
		{
			return [];
		}

		if (empty($map))
		{
			$map = self::getChainPropertiesMap(
				$this->getDocumentType(),
				$values['Entity'],
				$values['DocumentType'],
			);

			$types = [];
			foreach ($map['DocumentType']['Options'] as $type)
			{
				$types[$type['id']] = $type['name'];
			}
			$map['DocumentType']['Options'] = $types;

			$templates = [];
			foreach ($map['TemplateId']['Options'] as $template)
			{
				$templates[$template['id']] = $template['name'];
			}
			$map['TemplateId']['Options'] = $templates;
		}

		return parent::getDebugInfo($values, $map);
	}
}
