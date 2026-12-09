<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowStopCause;

class CBPTerminateActivity extends CBPActivity implements IBPConfigurableActivity
{
	private const TERMINATE_CURRENT = 'current';
	private const TERMINATE_ALL_BY_DOC_AND_TMP = 'allByDocumentAndTemplate';
	private const TERMINATE_ALL_EXCEPT_CURRENT_BY_DOC_AND_TMP = 'allExceptCurrentByDocumentAndTemplate';

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'StateTitle' => '',
			'KillWorkflow' => 'N',
			'TerminateType' => self::TERMINATE_CURRENT,
		];
	}

	public function Execute()
	{
		$killWorkflow = ($this->KillWorkflow === 'Y');
		$cause = $this->getStopCause();

		if ($killWorkflow)
		{
			$this->killWorkflows($cause);
		}
		else
		{
			$this->terminateWorkflows($cause);
		}

		return CBPActivityExecutionStatus::Closed;
	}

	/**
	 * The stop of every run this node stops, its own and the others, names this run as the initiator. The title of
	 * the state goes with the cause in both modes: a kill passes no title of its own down to the runtime.
	 */
	private function getStopCause(): WorkflowStopCause
	{
		return WorkflowStopCause::terminateNode(
			(string)$this->getWorkflowInstanceId(),
			(string)$this->StateTitle,
		);
	}

	/**
	 * @throws Exception
	 */
	private function killWorkflows(WorkflowStopCause $cause)
	{
		$terminateType = $this->TerminateType;

		switch ($terminateType)
		{
			case self::TERMINATE_ALL_EXCEPT_CURRENT_BY_DOC_AND_TMP:
				$workflowsIds = $this->getWFIdsByDocumentAndTemplate(
					$this->GetDocumentId(),
					$this->GetWorkflowTemplateId()
				);
				$this->killWorkflowsByIdsExceptCurrent($workflowsIds, $cause);
				break;

			case self::TERMINATE_ALL_BY_DOC_AND_TMP:
				$workflowsIds = $this->getWFIdsByDocumentAndTemplate(
					$this->GetDocumentId(),
					$this->GetWorkflowTemplateId()
				);
				$this->killWorkflowsByIdsExceptCurrent($workflowsIds, $cause);
				$this->killCurrentWFAndThrowException($cause);
				break;

			default:
				$this->killCurrentWFAndThrowException($cause);
				break;
		}
	}

	/**
	 * @throws Exception
	 */
	private function terminateWorkflows(WorkflowStopCause $cause)
	{
		$terminateType = $this->TerminateType;
		$stateTitle = (string)$this->StateTitle;

		switch ($terminateType)
		{
			case self::TERMINATE_ALL_EXCEPT_CURRENT_BY_DOC_AND_TMP:
				$workflowsIds = $this->getWFIdsByDocumentAndTemplate(
					$this->GetDocumentId(),
					$this->GetWorkflowTemplateId()
				);
				$this->terminateWorkflowsByIdsExceptCurrent($workflowsIds, $stateTitle, $cause);
				break;

			case self::TERMINATE_ALL_BY_DOC_AND_TMP:
				$workflowsIds = $this->getWFIdsByDocumentAndTemplate(
					$this->GetDocumentId(),
					$this->GetWorkflowTemplateId()
				);
				$this->terminateWorkflowsByIdsExceptCurrent($workflowsIds, $stateTitle, $cause);
				$this->terminateCurrentWFAndThrowException($stateTitle, $cause);
				break;

			default:
				$this->terminateCurrentWFAndThrowException($stateTitle, $cause);
				break;
		}
	}

	/**
	 * @throws Exception
	 */
	private function killCurrentWFAndThrowException(WorkflowStopCause $cause)
	{
		$this->killWorkflow($this->GetWorkflowInstanceId(), $cause);
		self::closedException();
	}

	/**
	 * @throws Exception
	 */
	private function terminateCurrentWFAndThrowException($stateTitle, WorkflowStopCause $cause)
	{
		$this->terminateWorkflow($this->GetWorkflowInstanceId(), $stateTitle, $cause);
		self::closedException();
	}

	/**
	 * @throws Exception
	 */
	private static function closedException()
	{
		throw new Exception('TerminateActivity');
	}

	private function killWorkflowsByIdsExceptCurrent(array $workflowsId, WorkflowStopCause $cause)
	{
		$workflowsId = $this->deleteCurrentIdFromWFIds($workflowsId);
		foreach ($workflowsId as $id)
		{
			$this->killWorkflow($id, $cause);
		}
	}

	private function terminateWorkflowsByIdsExceptCurrent($workflowsIds, $stateTitle, WorkflowStopCause $cause)
	{
		$workflowsIds = $this->deleteCurrentIdFromWFIds($workflowsIds);
		foreach ($workflowsIds as $id)
		{
			$this->terminateWorkflow($id, $stateTitle, $cause);
		}
	}

	private function deleteCurrentIdFromWFIds(array $workflowsId): array
	{
		$currentId = $this->GetWorkflowInstanceId();
		while (($key = array_search($currentId, $workflowsId)) !== false)
		{
			unset($workflowsId[$key]);
		}

		return $workflowsId;
	}

	protected function killWorkflow($id, WorkflowStopCause $cause)
	{
		CBPDocument::killWorkflow($id, true, null, $cause);
	}

	protected function terminateWorkflow($workflowId, $stateTitle, WorkflowStopCause $cause)
	{
		CBPDocument::TerminateWorkflow(
			$workflowId,
			null,
			$arErrorsTmp,
			$stateTitle,
			$cause,
		);
	}

	protected function getWFIdsByDocumentAndTemplate($documentId, $workflowTemplateId): array
	{
		$documentId = \CBPHelper::ParseDocumentId($documentId);
		$result = \Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable::getList([
			'select' => ['ID'],
			'filter' => [
				'=DOCUMENT_ID' => $documentId[2],
				'=WORKFLOW_TEMPLATE_ID' => $workflowTemplateId
			],
		]);
		$rows = $result ? $result->fetchAll() : [];

		return array_column($rows, 'ID');
	}

	public static function GetPropertiesDialog(
		$documentType,
		$activityName,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$arCurrentValues = null,
		$formName = '',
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
			'currentValues' => $arCurrentValues,
			'formName' => $formName,
			'siteId' => $siteId
		]);

		$dialog->setMap(static::getPropertiesMap($documentType));

		return $dialog;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			'StateTitle' => [
				'Name' => GetMessage('BPTA1_STATE_TITLE_NAME'),
				'FieldName' => 'state_title',
				'Type' => \Bitrix\Bizproc\FieldType::STRING,
				'Default' => GetMessage('BPTA1_STATE_TITLE_MSGVER_1'),
			],
			'TerminateType' => [
				'Name' => GetMessage('BPTA1_TERMINATE'),
				'FieldName' => 'terminate_type',
				'Type' => \Bitrix\Bizproc\FieldType::SELECT,
				'Options' => self::getTerminateTypeOptions(),
				'Default' => self::TERMINATE_CURRENT,
			],
			'KillWorkflow' => [
				'Name' => GetMessage('BPTA1_KILL_WF_NAME'),
				'FieldName' => 'kill_workflow',
				'Type' => \Bitrix\Bizproc\FieldType::BOOL,
				'Default' => 'Y',
			],
		];
	}

	public static function GetPropertiesDialogValues(
		$documentType,
		$activityName,
		&$arWorkflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$arCurrentValues,
		&$errors
	)
	{
		$errors = [];

		$properties = [
			'StateTitle' => $arCurrentValues['state_title'],
			'KillWorkflow' => 'N',
			'TerminateType' => self::TERMINATE_CURRENT,
		];

		if (!empty($arCurrentValues['kill_workflow']))
		{
			$properties['KillWorkflow'] = CBPHelper::getBool($arCurrentValues['kill_workflow']) ? 'Y' : 'N';
		}
		elseif (
			!empty($arCurrentValues['kill_workflow_text'])
			&& static::isExpression($arCurrentValues['kill_workflow_text'])
		)
		{
			$properties['KillWorkflow'] = $arCurrentValues['kill_workflow_text'];
		}

		if (!empty($arCurrentValues['terminate_type']))
		{
			$properties['TerminateType'] = $arCurrentValues['terminate_type'];
		}

		$user = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);
		$errors = self::ValidateProperties($properties, $user);

		if ($errors)
		{
			return false;
		}

		$activity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$activity['Properties'] = $properties;

		return true;
	}

	private static function getTerminateTypeOptions(): array
	{
		$options = [];
		$options[self::TERMINATE_CURRENT] = GetMessage('BPTA1_TERMINATE_CURRENT');
		$options[self::TERMINATE_ALL_BY_DOC_AND_TMP] = GetMessage('BPTA1_TERMINATE_ALL');
		$options[self::TERMINATE_ALL_EXCEPT_CURRENT_BY_DOC_AND_TMP] =
			GetMessage('BPTA1_TERMINATE_ALL_EXCEPT_CURRENT')
		;

		return $options;
	}
}
