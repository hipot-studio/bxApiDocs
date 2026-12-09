<?php

declare(strict_types=1);

use Bitrix\Bizproc\Public\Activity\BaseComplexActivity;
use Bitrix\Bizproc\Public\Activity\Interface\FixedDocumentComplexActivity;
use Bitrix\Bizproc\Public\Activity\Interface\NodeFilterMetadataProvider;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Tasks\Integration\BizProc\NodeFilter\FilterFields;
use Bitrix\Tasks\Integration\Bizproc\Document\Task;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

$runtime = CBPRuntime::GetRuntime();

/** @property-write string|null ErrorMessage */
class CBPTasksComplexActivity extends BaseComplexActivity
	implements FixedDocumentComplexActivity, NodeFilterMetadataProvider
{
	private const NODE_FILTER_ENTITY_KEY = 'TASK';

	public static function getPropertiesDialogValues(
		$documentType,
		$activityName,
		&$workflowTemplate,
		&$workflowParameters,
		&$workflowVariables,
		$currentValues,
		&$errors
	): bool
	{
		// todo: realize logic, it is just an example

		$currentActivity = &\CBPWorkflowTemplateLoader::findActivityByName($workflowTemplate, $activityName);
		$currentActivity['Properties'] = [
			self::PARAM_LINKS => [],
			self::INPUT_ACTIVITY_NAMES => [],
			self::OUTPUT_ACTIVITY_NAMES => [],
		];

		return true;
	}

	public static function getDocumentTypeForNodeAction(): array
	{
		return ['tasks', Task::class, 'TASK'];
	}

	public static function getNodeFilterMetadata(
		array $contextDocumentType,
		bool $onlyDynamicEntities = false,
	): array
	{
		Loc::loadMessages(__FILE__);

		if (!Loader::includeModule('tasks'))
		{
			return [
				'entityTypeOptions' => [],
				'filterFieldsMap' => [],
				'documentTypeMap' => [],
			];
		}

		$documentType = static::getDocumentTypeForNodeAction();

		return [
			'entityTypeOptions' => [
				self::NODE_FILTER_ENTITY_KEY => Loc::getMessage('TASKS_NODE_FILTER_METADATA_ENTITY_TASK'),
			],
			'filterFieldsMap' => [
				self::NODE_FILTER_ENTITY_KEY => FilterFields::forDocumentType($documentType),
			],
			'documentTypeMap' => [
				self::NODE_FILTER_ENTITY_KEY => $documentType,
			],
		];
	}
}
