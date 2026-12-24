<?php

use Bitrix\Bizproc\FieldType;
use Bitrix\Disk\Driver;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CBPDiskDetailActivity extends CBPActivity implements IBPConfigurableActivity
{
	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			'SourceId' => '',

			//return properties
			'ObjectId' => '',
			'Type' => '',
			'Name' => '',
			'SizeBytes' => 0,
			'SizeFormatted' => '',
			'DetailUrl' => '',
			'DownloadUrl' => '',
		];

		//return properties mapping
		$this->setPropertiesTypes([
			'ObjectId' => [
				'Type' => 'int',
				'Multiple' => true,
			],
			'Type' => [
				'Type' => 'string',
				'Multiple' => true,
			],
			'Name' => [
				'Type' => 'string',
				'Multiple' => true,
			],
			'SizeBytes' => [
				'Type' => 'int',
				'Multiple' => true,
			],
			'SizeFormatted' => [
				'Type' => 'string',
				'Multiple' => true,
			],
			'DetailUrl' => [
				'Type' => 'string',
				'Multiple' => true,
			],
			'DownloadUrl' => [
				'Type' => 'string',
				'Multiple' => true,
			],
		]);
	}

	protected function reInitialize()
	{
		parent::reInitialize();

		$this->ObjectId = '';
		$this->Type = '';
		$this->Name = '';
		$this->SizeBytes = 0;
		$this->SizeFormatted = '';
		$this->DetailUrl = '';
		$this->DownloadUrl = '';
	}

	public function execute()
	{
		if (!Loader::includeModule('disk'))
		{
			return CBPActivityExecutionStatus::Closed;
		}

		$ids = $types = $names = $sizes = $formattedSizes = $detailUrls = $downloadUrls = [];
		$urlManager = Driver::getInstance()->getUrlManager();
		$sourceIds = (array)$this->SourceId;

		foreach ($sourceIds as $sourceId)
		{
			$sourceObject = \Bitrix\Disk\BaseObject::loadById($sourceId);

			if (!$sourceObject)
			{
				$this->writeToTrackingService(Loc::getMessage('BPDD_SOURCE_ID_ERROR'));

				continue;
			}

			$isFile = ($sourceObject instanceof \Bitrix\Disk\File);
			$size = $sourceObject->getSize();

			$ids[] = $sourceId;
			$types[] = $isFile ? 'FILE' : 'FOLDER';
			$names[] = $sourceObject->getName();
			$sizes[] = $size;
			$formattedSizes[] = \CFile::FormatSize($size);
			$downloadUrls[] = $isFile ? $urlManager->getUrlForDownloadFile($sourceObject, true) : '';
			$detailUrls[] = $urlManager->encodeUrn(
				$urlManager->getHostUrl()
				.($isFile ? $urlManager->getPathFileDetail($sourceObject) : $urlManager->getPathFolderList($sourceObject))
			);

		}

		$this->ObjectId = $ids;
		$this->Type = $types;
		$this->Name = $names;
		$this->SizeBytes = $sizes;
		$this->SizeFormatted = $formattedSizes;
		$this->DetailUrl = $detailUrls;
		$this->DownloadUrl = $downloadUrls;

		return CBPActivityExecutionStatus::Closed;
	}

	public static function validateProperties($arTestProperties = [], CBPWorkflowTemplateUser $user = null)
	{
		$arErrors = [];
		if ($user && !$user->isAdmin())
		{
			$arErrors[] = [
				'code' => 'AccessDenied',
				'parameter' => 'Admin',
				'message' => Loc::getMessage('BPDD_ACCESS_DENIED'),
			];
		}

		if (empty($arTestProperties['SourceId']))
		{
			$arErrors[] = [
				'code' => 'NotExist',
				'parameter' => 'SourceId',
				'message' => Loc::getMessage('BPDD_EMPTY_SOURCE_ID'),
			];
		}

		return array_merge($arErrors, parent::validateProperties($arTestProperties, $user));
	}

	public static function getPropertiesDialog(
		$documentType,
		$activityName,
		$arWorkflowTemplate,
		$arWorkflowParameters,
		$arWorkflowVariables,
		$currentValues = null,
		$formName = ''
	)
	{
		if (!Loader::includeModule('disk'))
		{
			return '';
		}

		$runtime = CBPRuntime::getRuntime();

		$arMap = [
			'SourceId' => 'source_id',
		];

		if (!is_array($currentValues))
		{
			$arCurrentActivity = &CBPWorkflowTemplateLoader::findActivityByName($arWorkflowTemplate, $activityName);
			foreach ($arMap as $k => $v)
			{
				$currentValues[$arMap[$k]] = $arCurrentActivity['Properties'][$k] ?? '';
			}
		}

		// The node form saves a list; the legacy dialog holds one object and shows the first of the list.
		if (is_array($currentValues['source_id'] ?? null))
		{
			$currentValues['source_id'] = array_values($currentValues['source_id'])[0] ?? '';
		}

		if (
			empty($currentValues['source_id'])
			&& isset($currentValues['source_id_x'])
			&& CBPDocument::isExpression($currentValues['source_id_x'])
		)
		{
			$currentValues['source_id'] = $currentValues['source_id_x'];
		}

		return $runtime->executeResourceFile(
			__FILE__,
			'properties_dialog.php',
			[
				'arCurrentValues' => $currentValues,
				'formName' => $formName,
			]
		);
	}

	public static function GetPropertiesDialogValues(
		$documentType,
		$activityName,
		&$arWorkflowTemplate,
		&$arWorkflowParameters,
		&$arWorkflowVariables,
		$currentValues,
		&$arErrors
	)
	{
		$arErrors = [];

		if (self::isMapForm($currentValues))
		{
			$properties = ['SourceId' => self::extractMapSourceId($documentType, $currentValues, $arErrors)];
			if (count($arErrors) > 0)
			{
				return false;
			}
		}
		else
		{
			$sourceId = $currentValues['source_id'] ?? null;

			if (
				empty($sourceId)
				&& isset($currentValues['source_id_x'])
				&& CBPDocument::isExpression($currentValues['source_id_x'])
			)
			{
				$sourceId = $currentValues['source_id_x'];
			}

			$properties = ['SourceId' => self::keepRestOfSavedList($arWorkflowTemplate, $activityName, $sourceId)];
		}

		$arErrors = self::validateProperties(
			$properties,
			new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser)
		);

		if (count($arErrors) > 0)
		{
			return false;
		}

		$arCurrentActivity = &CBPWorkflowTemplateLoader::findActivityByName($arWorkflowTemplate, $activityName);
		$arCurrentActivity['Properties'] = $properties;

		return true;
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		Loc::loadMessages(__DIR__ . '/properties_dialog.php');

		return [
			'SourceId' => [
				'Name' => Loc::getMessage('BPDD_PD_SOURCE_ID') ?? '',
				'Description' => Loc::getMessage('BPDD_PD_SOURCE_ID_DESCR') ?? '',
				'FieldName' => 'source_id',
				'Type' => FieldType::INT,
				'Required' => true,
				'Multiple' => true,
				'AllowSelection' => true,
			],
		];
	}

	/**
	 * The node form posts the map field: a list of identifiers and the expression of the selector apart
	 * (source_id_text). The legacy dialog posts one identifier and the expression in source_id_x.
	 */
	private static function isMapForm(array $currentValues): bool
	{
		return is_array($currentValues['source_id'] ?? null) || array_key_exists('source_id_text', $currentValues);
	}

	/**
	 * The legacy dialog edits the first object of a list saved by the node form; the rest of the list is kept.
	 */
	private static function keepRestOfSavedList(array $template, string $activityName, mixed $sourceId): mixed
	{
		$activity = CBPWorkflowTemplateLoader::findActivityByName($template, $activityName);
		$saved = $activity['Properties']['SourceId'] ?? null;
		if (empty($sourceId) || !is_array($saved) || count($saved) < 2)
		{
			return $sourceId;
		}

		return array_merge([$sourceId], array_slice(array_values($saved), 1));
	}

	private static function extractMapSourceId(array $documentType, array $currentValues, array &$errors): array
	{
		$property = static::getPropertiesMap($documentType)['SourceId'];
		$fieldType = CBPRuntime::getRuntime()
			->getService('DocumentService')
			->getFieldTypeObject($documentType, $property)
		;
		if (!$fieldType)
		{
			return [];
		}

		// The int field turns "12-5" into 12 and "-5" into an identifier no object has: check what was typed.
		foreach ((array)($currentValues[$property['FieldName']] ?? []) as $typedId)
		{
			$typedId = is_scalar($typedId) ? trim((string)$typedId) : '';
			if ($typedId !== '' && !CBPDocument::isExpression($typedId) && !preg_match('/\A0*[1-9]\d*\z/', $typedId))
			{
				$errors[] = [
					'code' => 'ErrorValue',
					'parameter' => 'SourceId',
					'message' => Loc::getMessage('BPDD_SOURCE_ID_ERROR'),
				];

				return [];
			}
		}

		$value = $fieldType->extractValue(['Field' => $property['FieldName']], $currentValues, $errors);

		// Empty rows of the multiple field.
		return array_values(array_filter(
			is_array($value) ? $value : [],
			static fn($id): bool => CBPDocument::isExpression($id) || (is_int($id) && $id > 0),
		));
	}
}
