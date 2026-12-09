<?php

use Bitrix\Bizproc\Activity\Mixins\ChecksResolvedTargetAccessTrait;
use Bitrix\Bizproc\Activity\Mixins\TargetDocumentResolverTrait;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowStopCause;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

use Bitrix\Crm\Integration\Analytics\Dictionary;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPDeleteDocumentActivity extends CBPActivity implements IBPConfigurableActivity
{
	use TargetDocumentResolverTrait;
	use ChecksResolvedTargetAccessTrait;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'TerminateCurrentWorkflow' => 'N',
		];
	}

	public function Execute()
	{
		$documentId = $this->resolveTargetDocumentId();
		if (!$this->canDeleteResolvedTarget($documentId))
		{
			$this->logResolvedTargetAccessDenied();

			return CBPActivityExecutionStatus::Closed;
		}

		$documentType = $this->resolveTargetDocumentType($documentId);

		$documentService = $this->workflow->GetService('DocumentService');
		$result = $documentService->DeleteDocument($documentId);

		if ($result instanceof \Bitrix\Main\Result && !$result->isSuccess())
		{
			$this->writeToTrackingService(
				implode(', ', $result->getErrorMessages()),
				0,
				CBPTrackingType::Error
			);

			return CBPActivityExecutionStatus::Closed;
		}

		if (
			Loader::includeModule('crm')
			&& defined('Bitrix\Crm\Integration\Analytics\Dictionary::EVENT_ENTITY_DELETE')
			&& method_exists(CCrmBizProcHelper::class, 'sendOperationsAnalytics')
		)
		{
			\CCrmBizProcHelper::sendOperationsAnalytics(
				Dictionary::EVENT_ENTITY_DELETE,
				$this,
				$documentType[2] ?? '',
			);
		}

		if ($this->workflow->isDebug())
		{
			$map = $this->getDebugInfo(
				[
					'DeletedId' => preg_replace('/\D+/', '', $documentId[2]),
				],
				[
					'DeletedId' => Loc::getMessage('BPDDA_DELETED_ID'),
				],
			);
			$this->writeDebugInfo($map);
		}

		if ($this->TerminateCurrentWorkflow === 'Y')
		{
			$this->workflow->Terminate(null, '', $this->getStopCause($documentId));

			throw new Exception('TerminateActivity');
		}

		return CBPActivityExecutionStatus::Closed;
	}

	/**
	 * The deletion of the document of the run is what stops it. The document of the run is read off the root:
	 * the own document id of the node is the resolved target here.
	 */
	private function getStopCause(array $deletedDocumentId): ?WorkflowStopCause
	{
		$runDocumentId = $this->getRootActivity()->getDocumentId();
		if (
			$deletedDocumentId
			&& is_array($runDocumentId)
			&& $runDocumentId
			&& CBPHelper::isEqualDocument($deletedDocumentId, $runDocumentId)
		)
		{
			return WorkflowStopCause::documentDeleted();
		}

		return null;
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
		$dialog = new \Bitrix\Bizproc\Activity\PropertiesDialog(
			__FILE__,
			[
				'documentType' => $documentType,
				'activityName' => $activityName,
				'workflowTemplate' => $arWorkflowTemplate,
				'workflowParameters' => $arWorkflowParameters,
				'workflowVariables' => $arWorkflowVariables,
				'currentValues' => $arCurrentValues,
				'formName' => $formName,
				'siteId' => $siteId
			]
		);

		$dialog->setMap(static::getPropertiesMap($documentType));

		return $dialog;
	}

	public static function GetPropertiesDialogValues(
		$documentType,
		$activityName,
		&$arWorkflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$arCurrentValues,
		&$arErrors
	)
	{
		$properties = [
			'TerminateCurrentWorkflow' => (string)($arCurrentValues['TerminateCurrentWorkflow'] ?? ''),
		];

		$user = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);
		$errors = self::ValidateProperties($properties, $user);
		if ($errors)
		{
			return false;
		}

		$currentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$currentActivity['Properties'] = $properties;

		return true;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return [
			'TerminateCurrentWorkflow' => [
				'Name' => Loc::getMessage('BPDDA_TERMINATE_CURRENT_WORKFLOW'),
				'FieldName' => 'TerminateCurrentWorkflow',
				'Type' => \Bitrix\Bizproc\FieldType::BOOL,
				'Default' => 'Y',
				'Required' => true,
				'AllowSelection' => false
			],
		];
	}
}
