<?php
if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED!==true)die();

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Integration\AiAssistant\ActivityAiAutoDescriber;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

class CBPDiskUploadActivity
	extends CBPActivity
	implements IBPConfigurableActivity
{
	/** @var array<int, array{id: string, name: string, available: true}>|null */
	private static ?array $commonStorages = null;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = array(
			"Title" => "",
			"EntityType" => "",
			"EntityId" => "",
			"SourceFile" => null,
			'CreatedBy' => null,

			//return properties
			'ObjectId' => null,
			'DetailUrl' => null,
			'DownloadUrl' => null,
		);

		//return properties mapping
		$this->SetPropertiesTypes(array(
			'ObjectId' => array(
				'Type' => 'int',
				'Multiple' => true,
			),
			'DetailUrl' => array(
				'Type' => 'string',
				'Multiple' => true,
			),
			'DownloadUrl' => array(
				'Type' => 'string',
				'Multiple' => true,
			),
		));
	}

	protected function ReInitialize()
	{
		parent::ReInitialize();
		$this->ObjectId = null;
		$this->DetailUrl = null;
		$this->DownloadUrl = null;
	}

	private function getTargetFolder($entityType, $entityId)
	{
		if (is_array($entityId))
		{
			$entityId = current($entityId);
		}

		if ($entityType == 'folder')
		{
			return \Bitrix\Disk\Folder::loadById($entityId);
		}

		$rootActivity = $this->GetRootActivity();
		$documentId = $rootActivity->GetDocumentId();

		switch ($entityType)
		{
			case 'user':
				$entityType = \Bitrix\Disk\ProxyType\User::className();
				$entityId = CBPHelper::ExtractUsers($entityId, $documentId, true);
				break;
			case 'sg':
				$entityType = \Bitrix\Disk\ProxyType\Group::className();
				break;
			case 'common':
				$entityType = \Bitrix\Disk\ProxyType\Common::className();
				break;
			default:
				$entityType = null;
		}

		if ($entityType)
		{
			$storage = \Bitrix\Disk\Storage::load([
				'=MODULE_ID' => 'disk',
				'=ENTITY_ID' => $entityId,
				'=ENTITY_TYPE' => $entityType,
			]);
			if ($storage)
				return $storage->getRootObject();
		}
		return false;
	}

	public function Execute()
	{
		if (!CModule::IncludeModule("disk"))
			return CBPActivityExecutionStatus::Closed;

		$folder = $this->getTargetFolder($this->EntityType, $this->EntityId);

		if (!$folder)
		{
			$this->WriteToTrackingService(GetMessage('BPDUA_TARGET_ERROR'));
			return CBPActivityExecutionStatus::Closed;
		}

		$files = (array) $this->ParseValue($this->getRawProperty('SourceFile'), 'file');
		$urlManager = \Bitrix\Disk\Driver::getInstance()->getUrlManager();
		$objectIds = $detailUrls = $downloadUrls = array();

		$createdBy = CBPHelper::ExtractUsers($this->CreatedBy, $this->GetDocumentId(), true);
		if (!$createdBy)
			$createdBy = \Bitrix\Disk\SystemUser::SYSTEM_USER_ID;

		foreach ($files as $file)
		{
			$fileArray = self::makeSourceFileArray($file);
			if ($fileArray === null)
			{
				$this->WriteToTrackingService(GetMessage('BPDUA_SOURCE_ERROR'));
				continue;
			}

			$uploadedFile = $folder->uploadFile($fileArray, array(
				'NAME'       => $fileArray['name'],
				'CREATED_BY' => $createdBy,
			), array(), true
			);
			if ($uploadedFile)
			{
				$objectIds[] = $uploadedFile->getId();
				$downloadUrls[] = $urlManager->getUrlForDownloadFile($uploadedFile, true);
				$detailUrls[] = $urlManager->encodeUrn($urlManager->getHostUrl().$urlManager->getPathFileDetail($uploadedFile));
			}
			else
				$this->WriteToTrackingService(GetMessage('BPDUA_UPLOAD_ERROR'));
		}

		$this->ObjectId = $objectIds;
		$this->DownloadUrl = $downloadUrls;
		$this->DetailUrl = $detailUrls;

		return CBPActivityExecutionStatus::Closed;
	}

	public static function ValidateProperties($arTestProperties = array(), CBPWorkflowTemplateUser $user = null)
	{
		$arErrors = array();
		if ($user && !$user->isAdmin())
		{
			$arErrors[] = array(
				"code"      => "AccessDenied",
				"parameter" => "Admin",
				"message"   => GetMessage("BPDUA_ACCESS_DENIED")
			);
		}

		if (empty($arTestProperties['EntityType']))
			$arErrors[] = array("code" => "NotExist", "parameter" => "EntityType", "message" => GetMessage("BPDUA_EMPTY_ENTITY_TYPE"));
		if (empty($arTestProperties['EntityId']))
			$arErrors[] = array("code" => "NotExist", "parameter" => "EntityId", "message" => GetMessage("BPDUA_EMPTY_ENTITY_ID"));
		if (empty($arTestProperties['SourceFile']))
			$arErrors[] = array("code" => "NotExist", "parameter" => "SourceFile", "message" => GetMessage("BPDUA_EMPTY_SOURCE_FILE"));

		return array_merge($arErrors, parent::ValidateProperties($arTestProperties, $user));
	}

	public static function GetPropertiesDialog($documentType, $activityName, $arWorkflowTemplate, $arWorkflowParameters, $arWorkflowVariables, $currentValues = null, $formName = "")
	{
		if (!CModule::IncludeModule("disk"))
			return '';

		$runtime = CBPRuntime::GetRuntime();

		$arMap = array(
			"EntityType" => "entity_type",
			"EntityId" => "entity_id",
			"SourceFile" => 'source_file',
			'CreatedBy'	=> 'created_by',
		);

		if (!is_array($currentValues))
		{
			$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
			foreach ($arMap as $k => $v)
			{
				$currentValues[$arMap[$k]] = isset($arCurrentActivity["Properties"][$k]) ? $arCurrentActivity["Properties"][$k] : '';
			}
		}

		if (empty($currentValues['entity_type']))
			$currentValues['entity_type'] = 'user';
		if (!empty($currentValues['entity_id_'.$currentValues['entity_type']]))
			$currentValues['entity_id'] = $currentValues['entity_id_'.$currentValues['entity_type']];

		if (
			empty($currentValues['entity_id'])
			&& isset($currentValues['entity_id_'.$currentValues['entity_type'].'_x'])
			&& CBPDocument::IsExpression($currentValues['entity_id_'.$currentValues['entity_type'].'_x'])
		)
			$currentValues['entity_id'] = $currentValues['entity_id_'.$currentValues['entity_type'].'_x'];

		if ($currentValues['entity_type'] == 'user' && !CBPDocument::IsExpression($currentValues['entity_id']))
			$currentValues['entity_id'] = CBPHelper::UsersArrayToString($currentValues['entity_id'], $arWorkflowTemplate, $documentType);

		if (!CBPDocument::IsExpression($currentValues['created_by']))
			$currentValues['created_by'] = CBPHelper::UsersArrayToString($currentValues['created_by'], $arWorkflowTemplate, $documentType);

		return $runtime->ExecuteResourceFile(
			__FILE__,
			"properties_dialog.php",
			array(
				"arCurrentValues" => $currentValues,
				"formName" => $formName,
			)
		);
	}

	public static function GetPropertiesDialogValues($documentType, $activityName, &$arWorkflowTemplate, &$arWorkflowParameters, &$arWorkflowVariables, $currentValues, &$arErrors)
	{
		if (is_array($currentValues) && array_key_exists('target_settings', $currentValues))
		{
			return self::saveNodeFormValues(
				(array)$documentType,
				$activityName,
				$arWorkflowTemplate,
				$currentValues,
				$arErrors,
			);
		}

		$arErrors = array();

		$arMap = array(
			"entity_type" => "EntityType",
			"source_file" => "SourceFile",
			'created_by' => 'CreatedBy',
		);

		$arProperties = array('EntityId' => '');
		foreach ($arMap as $key => $value)
		{
			$arProperties[$value] = $currentValues[$key];
		}

		if (in_array($arProperties['EntityType'], array('user', 'sg', 'common', 'folder')))
			$arProperties['EntityId'] = $currentValues['entity_id_'.$arProperties['EntityType']];

		if (
			empty($arProperties['EntityId'])
			&& isset($currentValues['entity_id_'.$arProperties['EntityType'].'_x'])
			&& CBPDocument::IsExpression($currentValues['entity_id_'.$arProperties['EntityType'].'_x'])
		)
			$arProperties['EntityId'] = $currentValues['entity_id_'.$arProperties['EntityType'].'_x'];

		if ($arProperties['EntityType'] == 'user' && !CBPDocument::IsExpression($arProperties['EntityId']))
			$arProperties['EntityId'] = CBPHelper::UsersStringToArray($arProperties['EntityId'], $documentType, $arErrors);

		if (!CBPDocument::IsExpression($arProperties['CreatedBy']))
			$arProperties['CreatedBy'] = CBPHelper::UsersStringToArray($arProperties['CreatedBy'], $documentType, $arErrors);

		if (count($arErrors) > 0)
			return false;

		$arErrors = self::ValidateProperties($arProperties, new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser));
		if (count($arErrors) > 0)
			return false;

		$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$arCurrentActivity["Properties"] = $arProperties;

		return true;
	}

	/**
	 * Writes the node in the format of the legacy dialog, so Execute() reads both forms alike.
	 */
	private static function saveNodeFormValues(
		array $documentType,
		$activityName,
		&$workflowTemplate,
		array $currentValues,
		&$errors,
	): bool
	{
		$errors = [];

		$targetErrors = [];
		$target = self::assembleTarget($currentValues['target_settings'], $documentType, $targetErrors);
		self::bindErrors($targetErrors, 'TargetSettings', $errors);

		$pendingFile = null;
		$properties = [
			'EntityId' => $target['EntityId'],
			'EntityType' => $target['EntityType'],
			'SourceFile' => self::resolveFormSourceFile($currentValues, $documentType, $pendingFile, $errors),
			'CreatedBy' => $currentValues['created_by'] ?? '',
		];

		if (!CBPDocument::IsExpression($properties['CreatedBy']))
		{
			$createdByErrors = [];
			$properties['CreatedBy'] = CBPHelper::UsersStringToArray(
				is_scalar($properties['CreatedBy']) ? (string)$properties['CreatedBy'] : '',
				$documentType,
				$createdByErrors,
			);
			self::bindErrors($createdByErrors, 'CreatedBy', $errors);
		}

		if ($errors)
		{
			return false;
		}

		$errors = self::ValidateProperties(
			$properties,
			new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser),
		);
		if ($errors)
		{
			foreach ($errors as &$error)
			{
				if (in_array($error['parameter'] ?? null, ['EntityType', 'EntityId'], true))
				{
					$error['parameter'] = 'TargetSettings';
				}
			}
			unset($error);

			return false;
		}

		// the last step: a refused save keeps the upload temporary, its token still good for the corrected form
		$pendingFile?->makePersistent();

		$currentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($workflowTemplate, $activityName);
		$currentActivity['Properties'] = $properties;

		return true;
	}

	/**
	 * The errors of a parse are added to the errors of the save, not put in their place: the form shows every
	 * field that failed at once.
	 */
	private static function bindErrors(array $fieldErrors, string $parameter, array &$errors): void
	{
		foreach ($fieldErrors as $error)
		{
			$errors[] = ['parameter' => $parameter] + $error;
		}
	}

	/**
	 * A fresh upload is handed back via $pendingFile, to be made persistent only once the save passes every check.
	 */
	private static function resolveFormSourceFile(
		array $currentValues,
		array $documentType,
		?\Bitrix\UI\FileUploader\PendingFile &$pendingFile,
		array &$errors,
	): string
	{
		// the file fieldset in the mode of an expression is only locked: its hidden carrier is posted as well
		$text = $currentValues['source_file_text'] ?? '';
		$text = is_string($text) ? trim($text) : '';
		if ($text !== '')
		{
			if (CBPDocument::IsExpression($text))
			{
				return $text;
			}

			$errors[] = [
				'code' => 'NotExpression',
				'parameter' => 'SourceFile',
				'message' => GetMessage('BPDUA_TARGET_EXPRESSION_ERROR'),
			];

			return '';
		}

		$value = $currentValues['source_file'] ?? '';
		if (is_array($value))
		{
			$value = current($value);
		}
		if (is_int($value))
		{
			$value = (string)$value;
		}
		$value = is_string($value) ? trim($value) : '';

		if ($value === '' || CBPDocument::IsExpression($value))
		{
			return $value;
		}

		// the legacy dialog saves the id as typed, leading zeros included, and the run reads it as a number
		$fileId = self::normalizeSourceFileId($value);
		if ($fileId !== null)
		{
			return (string)$fileId;
		}

		$pendingFile = self::findUploadedFile($value, $documentType);
		$fileId = $pendingFile?->getFileId();
		if (!$fileId)
		{
			$errors[] = [
				'code' => 'NotExist',
				'parameter' => 'SourceFile',
				'message' => GetMessage('BPDUA_EMPTY_SOURCE_FILE'),
			];

			return '';
		}

		return (string)$fileId;
	}

	private static function findUploadedFile(string $token, array $documentType): ?\Bitrix\UI\FileUploader\PendingFile
	{
		if (!Loader::includeModule('ui'))
		{
			return null;
		}

		try
		{
			$uploader = new \Bitrix\UI\FileUploader\Uploader(self::createSourceFileUploaderController($documentType));
			$pendingFile = $uploader->getPendingFiles([$token])->get($token);
		}
		catch (\Bitrix\Main\Security\Sign\BadSignatureException)
		{
			// a forged token raises while its signature is read: it is as good as no upload
			return null;
		}

		return $pendingFile?->getFileId() ? $pendingFile : null;
	}

	/**
	 * The options the file field of the form uploads with: the document type of the form alone. They are the salt of
	 * the token, so anything else here would refuse every upload of the field.
	 */
	private static function createSourceFileUploaderController(
		array $documentType,
	): \Bitrix\Bizproc\FileUploader\AutomationFieldUploaderController
	{
		return new \Bitrix\Bizproc\FileUploader\AutomationFieldUploaderController([
			\Bitrix\Bizproc\FileUploader\AutomationFieldUploaderController::OPTION_DOCUMENT_TYPE => $documentType,
		]);
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		if (!Loader::includeModule('disk'))
		{
			return [];
		}

		self::loadMapMessages();

		$map = [
			'EntityType' => [
				'Name' => Loc::getMessage('BPDUA_PD_ENTITY'),
				'FieldName' => 'entity_type',
				'Type' => FieldType::SELECT,
				'Required' => true,
				'Options' => self::getEntityTypeOptions(Loader::includeModule('socialnetwork')),
				'Default' => 'user',
			],
			'EntityId' => [
				'Name' => Loc::getMessage('BPDUA_PD_ENTITY'),
				'FieldName' => 'entity_id',
				'Type' => FieldType::STRING,
				'Required' => true,
			],
			'SourceFile' => [
				'Name' => Loc::getMessage('BPDUA_PD_SOURCE_FILE'),
				'FieldName' => 'source_file',
				'Type' => FieldType::FILE,
				'Required' => true,
				'AllowSelection' => true,
			],
			'CreatedBy' => [
				'Name' => Loc::getMessage('BPDUA_PD_CREATED_BY'),
				'FieldName' => 'created_by',
				'Type' => FieldType::USER,
			],
		];

		// An AI agent fills the runtime properties themselves, the custom field of the node form means nothing to it.
		$isAiDescription = ($context[ActivityAiAutoDescriber::CONTEXT_AI_DESCRIPTION] ?? false) === true;
		if (!$isAiDescription && array_key_exists('Properties', $context))
		{
			$map = self::adaptMapToNodeForm(
				$map,
				$documentType,
				is_array($context['Properties']) ? $context['Properties'] : [],
			);
		}

		return $map;
	}

	/**
	 * The map of the node form: the place of the upload is one field, the legacy dialog keeps the base map.
	 */
	private static function adaptMapToNodeForm(array $map, array $documentType, array $properties): array
	{
		$savedType = $properties['EntityType'] ?? null;

		$targetSettings = [
			'Name' => Loc::getMessage('BPDUA_PD_ENTITY'),
			'FieldName' => 'target_settings',
			'Type' => FieldType::CUSTOM,
			'CustomType' => 'diskUploadTarget',
			'Required' => true,
			'Settings' => [
				'typeOptions' => self::getTargetTypeOptions(Loader::includeModule('socialnetwork'), $savedType === 'sg'),
				'valueLabels' => [
					'user' => Loc::getMessage('BPDUA_PD_ENTITY_ID_USER'),
					'sg' => Loc::getMessage('BPDUA_PD_ENTITY_ID_SG'),
					'common' => Loc::getMessage('BPDUA_PD_ENTITY_ID_COMMON'),
					'folder' => Loc::getMessage('BPDUA_PD_ENTITY_ID_FOLDER'),
				],
				'expressionLabel' => Loc::getMessage('BPDUA_TARGET_EXPRESSION'),
				'expressionError' => Loc::getMessage('BPDUA_TARGET_EXPRESSION_ERROR'),
				'commonOptions' => self::getCommonStorageOptions(
					$savedType === 'common' ? self::readSavedCommonEntityId($properties['EntityId'] ?? '') : '',
				),
				'chooseFolderLabel' => Loc::getMessage('BPDUA_PD_LABEL_DISK_CHOOSE'),
				'emptyLabel' => Loc::getMessage('BPDUA_PD_LABEL_DISK_EMPTY'),
				'unavailableLabel' => Loc::getMessage('BPDUA_TARGET_UNAVAILABLE'),
				'clearLabel' => Loc::getMessage('BPDUA_TARGET_CLEAR_ARIA'),
				'clearUserLabel' => Loc::getMessage('BPDUA_TARGET_CLEAR_USER_ARIA'),
				'clearGroupLabel' => Loc::getMessage('BPDUA_TARGET_CLEAR_GROUP_ARIA'),
				'clearFolderLabel' => Loc::getMessage('BPDUA_TARGET_CLEAR_FOLDER_ARIA'),
				'insertLabel' => Loc::getMessage('BPDUA_TARGET_INSERT_ARIA'),
				'chooseGroupLabel' => Loc::getMessage('BPDUA_TARGET_GROUP_CHOOSE'),
				'chooseUserLabel' => Loc::getMessage('BPDUA_TARGET_USER_CHOOSE'),
				'pickerErrorLabel' => Loc::getMessage('BPDUA_TARGET_PICKER_ERROR'),
				'groupPickerErrorLabel' => Loc::getMessage('BPDUA_TARGET_GROUP_PICKER_ERROR'),
			],
			'Getter' => static function (
				$dialog,
				$property,
				$activity,
				$compatible = false,
			) use ($documentType): array {
				return self::buildTargetValue(
					is_array($activity['Properties'] ?? null) ? $activity['Properties'] : [],
					$documentType,
				);
			},
			'Setter' => static function (mixed $value, array $properties = []) use ($documentType): array {
				$errors = [];

				return self::assembleTarget($value, $documentType, $errors);
			},
		];

		$createdBy = $map['CreatedBy'];
		$createdBy['Getter'] = static function (
			$dialog,
			$property,
			$activity,
			$compatible = false,
		) use ($documentType): string {
			$value = $activity['Properties']['CreatedBy'] ?? null;
			if (CBPDocument::IsExpression($value))
			{
				return (string)$value;
			}

			return empty($value) ? '' : (string)CBPHelper::UsersArrayToString($value, [], $documentType);
		};
		$createdBy['Setter'] = static function (mixed $value, array $properties = []) use ($documentType): array {
			if (is_array($value) || CBPDocument::IsExpression($value))
			{
				return ['CreatedBy' => $value];
			}

			$errors = [];

			return ['CreatedBy' => CBPHelper::UsersStringToArray((string)$value, $documentType, $errors)];
		};

		return [
			'TargetSettings' => $targetSettings,
			'SourceFile' => $map['SourceFile'],
			'CreatedBy' => $createdBy,
		];
	}

	/**
	 * @return array<int, array{id: string, name: string, available: bool}> The common storages as the legacy dialog
	 * lists them; a saved entity id that is none of them stays in the list, unavailable.
	 */
	private static function getCommonStorageOptions(string $savedEntityId): array
	{
		$options = self::getCommonStorages();

		if ($savedEntityId !== '' && !in_array($savedEntityId, array_column($options, 'id'), true))
		{
			$options[] = ['id' => $savedEntityId, 'name' => $savedEntityId, 'available' => false];
		}

		return $options;
	}

	/**
	 * Read once a request: a check of the template builds the map of every node.
	 *
	 * @return array<int, array{id: string, name: string, available: true}>
	 */
	private static function getCommonStorages(): array
	{
		if (self::$commonStorages !== null)
		{
			return self::$commonStorages;
		}

		$storages = [];
		$iterator = \Bitrix\Disk\Storage::getList([
			'select' => ['NAME', 'ENTITY_ID', 'SITE_ID'],
			'filter' => [
				'=MODULE_ID' => 'disk',
				'=ENTITY_TYPE' => \Bitrix\Disk\ProxyType\Common::className(),
			],
			'order' => ['SITE_ID' => 'ASC', 'NAME' => 'ASC'],
		]);
		while ($row = $iterator->fetch())
		{
			$storages[] = [
				'id' => (string)$row['ENTITY_ID'],
				'name' => sprintf('[%s] %s', $row['SITE_ID'], $row['NAME']),
				'available' => true,
			];
		}

		return self::$commonStorages = $storages;
	}

	private static function readSavedCommonEntityId(mixed $entityId): string
	{
		if (is_array($entityId))
		{
			$entityId = current($entityId);
		}
		$entityId = is_scalar($entityId) ? trim((string)$entityId) : '';

		return CBPDocument::IsExpression($entityId) ? '' : $entityId;
	}

	/**
	 * The value of the place field of the node form by the saved properties: only the slot of the saved type is
	 * filled.
	 *
	 * @return array{
	 *     type: string,
	 *     user: string,
	 *     sg: ?array{id: int, name: ?string, available: bool},
	 *     sgExpression: string,
	 *     common: string,
	 *     commonExpression: string,
	 *     folder: ?array{id: int, name: ?string, available: bool},
	 *     folderExpression: string,
	 * }
	 */
	private static function buildTargetValue(array $properties, array $documentType): array
	{
		$value = [
			'type' => 'user',
			'user' => '',
			'sg' => null,
			'sgExpression' => '',
			'common' => '',
			'commonExpression' => '',
			'folder' => null,
			'folderExpression' => '',
		];

		$type = $properties['EntityType'] ?? null;
		if ($type === null || $type === '')
		{
			return $value;
		}

		$entityId = $properties['EntityId'] ?? '';

		if ($type === 'user')
		{
			$value['user'] = CBPDocument::IsExpression($entityId)
				? (string)$entityId
				: (string)CBPHelper::UsersArrayToString($entityId, [], $documentType)
			;

			return $value;
		}

		if (!in_array($type, ['sg', 'common', 'folder'], true))
		{
			$value['type'] = '';

			return $value;
		}

		$value['type'] = $type;
		if (is_array($entityId))
		{
			$entityId = current($entityId);
		}
		$entityId = is_scalar($entityId) ? (string)$entityId : '';

		if (CBPDocument::IsExpression($entityId))
		{
			$value[$type . 'Expression'] = $entityId;
		}
		elseif ($type === 'common')
		{
			$value['common'] = $entityId;
		}
		elseif ((int)$entityId > 0)
		{
			$value[$type] = $type === 'sg'
				? self::describeGroup((int)$entityId)
				: self::describeFolder((int)$entityId)
			;
		}

		return $value;
	}

	/**
	 * Names the group only for a reader of its Disk; otherwise the id stays without the name.
	 *
	 * @return array{id: int, name: ?string, available: bool}
	 */
	private static function describeGroup(int $id): array
	{
		$storage = \Bitrix\Disk\Driver::getInstance()->getStorageByGroupId($id);
		$root = $storage?->getRootObject();
		$userId = self::getCurrentUserId();
		if (!$root || $userId <= 0 || !$root->canRead($storage->getSecurityContext($userId)))
		{
			return ['id' => $id, 'name' => null, 'available' => false];
		}

		$name = $storage->getName();
		if (Loader::includeModule('socialnetwork'))
		{
			$group = \Bitrix\Socialnetwork\WorkgroupTable::getList([
				'select' => ['NAME'],
				'filter' => ['=ID' => $id],
			])->fetch();
			if ($group)
			{
				$name = $group['NAME'];
			}
		}

		return ['id' => $id, 'name' => \Bitrix\Main\Text\Emoji::decode((string)$name), 'available' => true];
	}

	/**
	 * Names the folder only for its reader; a missing or trashed folder keeps its id without the name.
	 *
	 * @return array{id: int, name: ?string, available: bool}
	 */
	private static function describeFolder(int $id): array
	{
		$userId = self::getCurrentUserId();
		$folder = $userId > 0 ? \Bitrix\Disk\Folder::loadById($id) : null;
		$storage = $folder?->getStorage();
		if (!$folder || !$storage || $folder->isDeleted() || !$folder->canRead($storage->getSecurityContext($userId)))
		{
			return ['id' => $id, 'name' => null, 'available' => false];
		}

		// the picker names a root by the title of its disk, not by the name of the root object
		$name = (int)$folder->getId() === (int)$storage->getRootObjectId()
			? self::getStorageTitle($storage)
			: (string)$folder->getName()
		;

		return ['id' => $id, 'name' => $name, 'available' => true];
	}

	private static function getStorageTitle(\Bitrix\Disk\Storage $storage): string
	{
		$storageService = new \Bitrix\Disk\Internal\Service\Storage\AvailableStorageService();

		return $storageService->resolveSourceTitle(
			$storage,
			$storageService->loadGroupTitlesForStorages([$storage]),
		);
	}

	private static function getCurrentUserId(): int
	{
		return (int)\Bitrix\Main\Engine\CurrentUser::get()->getId();
	}

	/**
	 * The saved place from the value of the node form field: only the active variant counts, its literal wins
	 * over its expression, as in the legacy dialog.
	 *
	 * @return array{EntityType: string, EntityId: mixed}
	 */
	private static function assembleTarget(mixed $value, array $documentType, array &$errors): array
	{
		$type = is_array($value) ? ($value['type'] ?? null) : null;
		if (!in_array($type, ['user', 'sg', 'common', 'folder'], true))
		{
			return ['EntityType' => '', 'EntityId' => ''];
		}

		if ($type === 'user')
		{
			$users = $value['user'] ?? '';
			$users = is_scalar($users) ? trim((string)$users) : '';
			if ($users === '')
			{
				$entityId = '';
			}
			elseif (CBPDocument::IsExpression($users))
			{
				$entityId = $users;
			}
			else
			{
				$entityId = CBPHelper::UsersStringToArray($users, $documentType, $errors);
			}

			return ['EntityType' => 'user', 'EntityId' => $entityId];
		}

		$literal = '';
		if ($type === 'common')
		{
			$common = $value['common'] ?? '';
			$literal = is_scalar($common) ? trim((string)$common) : '';
		}
		else
		{
			$item = $value[$type] ?? null;
			$id = is_array($item) ? ($item['id'] ?? null) : $item;
			$id = is_int($id) || (is_string($id) && preg_match('/^\s*\d+\s*$/D', $id) === 1) ? (int)$id : 0;
			if ($id > 0)
			{
				$literal = (string)$id;
			}
		}

		if ($literal !== '')
		{
			return ['EntityType' => $type, 'EntityId' => $literal];
		}

		$expression = $value[$type . 'Expression'] ?? '';
		$expression = is_scalar($expression) ? (string)$expression : '';

		return [
			'EntityType' => $type,
			'EntityId' => CBPDocument::IsExpression($expression) ? $expression : '',
		];
	}

	/**
	 * @return array<string, string> Places a file is uploaded to, by their codes.
	 */
	private static function getEntityTypeOptions(bool $withGroups): array
	{
		self::loadMapMessages();

		$options = [
			'user' => Loc::getMessage('BPDUA_PD_ENTITY_TYPE_USER'),
			'sg' => Loc::getMessage('BPDUA_PD_ENTITY_TYPE_SG'),
			'common' => Loc::getMessage('BPDUA_PD_ENTITY_TYPE_COMMON'),
			'folder' => Loc::getMessage('BPDUA_PD_ENTITY_TYPE_FOLDER_1'),
		];
		if (!$withGroups)
		{
			unset($options['sg']);
		}

		return $options;
	}

	/**
	 * The types of the place field of the node form. A group saved while socialnetwork is gone stays shown, but can
	 * no longer be chosen.
	 *
	 * @return array<string, string|array{name: string, disabled: true}>
	 */
	private static function getTargetTypeOptions(bool $withGroups, bool $groupSaved): array
	{
		$options = self::getEntityTypeOptions(true);
		if (!$withGroups)
		{
			if ($groupSaved)
			{
				$options['sg'] = ['name' => $options['sg'], 'disabled' => true];
			}
			else
			{
				unset($options['sg']);
			}
		}

		return $options;
	}

	private static function loadMapMessages(): void
	{
		Loc::loadMessages(__FILE__);
		Loc::loadLanguageFile(__DIR__ . '/properties_dialog.php');
	}

	/**
	 * Only an existing b_file id is accepted: a string reaches CFile::MakeFileArray as a local path or a URL.
	 */
	private static function makeSourceFileArray(mixed $value): ?array
	{
		$fileId = self::normalizeSourceFileId($value);
		// MakeFileArray falls back to the path branch for an id missing in b_file
		if ($fileId === null || !CFile::GetFileArray($fileId))
		{
			return null;
		}

		$fileArray = CFile::MakeFileArray($fileId);

		return is_array($fileArray) && !empty($fileArray['tmp_name']) ? $fileArray : null;
	}

	private static function normalizeSourceFileId(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value > 0 ? $value : null;
		}

		if (!is_string($value))
		{
			return null;
		}

		$value = trim($value, " \t\r\n");
		if (preg_match('/^[0-9]+$/D', $value) !== 1)
		{
			return null;
		}

		$fileId = (int)$value;

		return $fileId > 0 ? $fileId : null;
	}
}
?>