<?php

use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Main\Localization\Loc;
use Bitrix\Tasks\Integration\Bizproc\Document\Task;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPTasksGetRelationDataActivity extends CBPActivity implements IBPConfigurableActivity
{
	private const RELATION_TYPE = 'depends_on';

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'RelationType' => null,
			'SourceDocumentProperties' => null,
			'TargetEntityFields' => null,
			'SourceDocument' => null,
			'SourceTaskId' => null,
		];
	}

	public function execute(): int
	{
		$this->SourceDocument = null;
		$this->SourceTaskId = null;

		if ($this->RelationType !== self::RELATION_TYPE)
		{
			$this->writeToTrackingService(Loc::getMessage('TASKS_GRDA_INVALID_RELATION'), 0, CBPTrackingType::Error);

			return CBPActivityExecutionStatus::Closed;
		}

		$documentId = $this->getDocumentId();
		$taskId = $documentId[2] ?? null;
		if (
			($documentId[0] ?? null) !== 'tasks'
			|| ($documentId[1] ?? null) !== Task::class
			|| (!is_int($taskId) && !is_string($taskId))
			|| preg_match('/^[0-9]+$/D', (string)$taskId) !== 1
			|| (int)$taskId <= 0
		)
		{
			$this->writeToTrackingService(Loc::getMessage('TASKS_GRDA_INVALID_DOCUMENT'), 0, CBPTrackingType::Error);

			return CBPActivityExecutionStatus::Closed;
		}

		$this->SourceDocument = $documentId;
		$this->SourceTaskId = (int)$taskId;

		return CBPActivityExecutionStatus::Closed;
	}

	protected function reInitialize(): void
	{
		parent::reInitialize();
		$this->SourceDocument = null;
		$this->SourceTaskId = null;
	}

	protected static function getPropertiesMap(array $documentType, array $context = []): array
	{
		if ($documentType !== Task::resolveDocumentType())
		{
			return [];
		}

		return [
			'RelationType' => [
				'Name' => Loc::getMessage('TASKS_GRDA_RELATION_TYPE'),
				'FieldName' => 'relation_type',
				'Type' => FieldType::SELECT,
				'Required' => true,
				'Options' => [self::RELATION_TYPE => Loc::getMessage('TASKS_GRDA_DEPENDS_ON')],
				'AllowSelection' => false,
				'Setter' => static fn($value): array => self::buildActivityProperties($value),
			],
		];
	}

	private static function buildActivityProperties(mixed $relationType): array
	{
		$properties = [
			'RelationType' => $relationType,
			'SourceDocumentProperties' => [],
			'TargetEntityFields' => [],
		];
		if ($relationType !== self::RELATION_TYPE)
		{
			return $properties;
		}

		$documentType = Task::resolveDocumentType();
		$properties['SourceDocumentProperties']['SourceDocument'] = [
			'Name' => Loc::getMessage('TASKS_GRDA_SOURCE_DOCUMENT'),
			'Type' => FieldType::DOCUMENT,
			'Multiple' => false,
			'Default' => $documentType,
			'Settings' => ['relationPackage' => ['role' => 'sourceDocument']],
		];
		$properties['TargetEntityFields']['SourceTaskId'] = [
			'Name' => Loc::getMessage('TASKS_GRDA_SOURCE_TASK_ID'),
			'Type' => FieldType::INT,
			'Multiple' => false,
			'Settings' => [
				'relationPackage' => [
					'role' => 'targetField',
					'fieldId' => 'DEPENDS_ON',
					'targetDocumentType' => $documentType,
					'required' => true,
				],
			],
		];

		return $properties;
	}

	public static function validateProperties($arTestProperties = [], ?CBPWorkflowTemplateUser $user = null): array
	{
		$errors = parent::validateProperties($arTestProperties, $user);
		if (($arTestProperties['RelationType'] ?? null) !== self::RELATION_TYPE)
		{
			$errors[] = [
				'code' => 'InvalidRelation',
				'parameter' => 'RelationType',
				'message' => Loc::getMessage('TASKS_GRDA_INVALID_RELATION'),
			];
		}

		return $errors;
	}

	public static function getPropertiesDialog(
		$documentType,
		$activityName,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$arCurrentValues = null,
		$formName = '',
		$popupWindow = null,
		$siteId = '',
	): PropertiesDialog
	{
		$dialog = new PropertiesDialog(__FILE__, [
			'documentType' => $documentType,
			'activityName' => $activityName,
			'workflowTemplate' => $arWorkflowTemplate,
			'workflowParameters' => $arWorkflowParameters,
			'workflowVariables' => $arWorkflowVariables,
			'currentValues' => $arCurrentValues,
			'formName' => $formName,
			'siteId' => $siteId,
		]);
		$dialog->setMap(static::getPropertiesMap($documentType));

		return $dialog;
	}

	public static function getPropertiesDialogValues(
		$documentType,
		$activityName,
		&$arWorkflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$arCurrentValues,
		&$errors,
	): bool
	{
		$properties = self::buildActivityProperties(
			$documentType === Task::resolveDocumentType() ? ($arCurrentValues['relation_type'] ?? null) : null,
		);
		$errors = self::validateProperties($properties);
		if ($errors)
		{
			return false;
		}

		$activity = &CBPWorkflowTemplateLoader::findActivityByName($arWorkflowTemplate, $activityName);
		$activity['Properties'] = $properties;

		return true;
	}
}
