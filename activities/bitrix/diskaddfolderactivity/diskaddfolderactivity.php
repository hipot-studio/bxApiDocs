<?php
if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED!==true)die();

use Bitrix\Bizproc\FieldType;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

// Without the dependent settings of bizproc the node keeps the legacy dialog.
if (class_exists(\Bitrix\Bizproc\Public\Activity\Service\DependentSettingsService::class))
{
	abstract class CBPDiskAddFolderActivityBase extends CBPActivity implements IBPConfigurableActivity
	{
	}
}
else
{
	abstract class CBPDiskAddFolderActivityBase extends CBPActivity
	{
	}
}

class CBPDiskAddFolderActivity
	extends CBPDiskAddFolderActivityBase
{
	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = array(
			"Title" => "",
			"EntityType" => "",
			"EntityId" => "",
			'CreatedBy' => null,
			"FolderName" => '',

			//return properties
			'ObjectId' => 0,
			'DetailUrl' => '',
		);

		//return properties mapping
		$this->SetPropertiesTypes(array(
			'ObjectId' => array(
				'Type' => 'int',
			),
			'DetailUrl' => array(
				'Type' => 'string',
			),
		));
	}

	protected function ReInitialize()
	{
		parent::ReInitialize();
		$this->ObjectId = 0;
		$this->DetailUrl = '';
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
		$moduleId = null;

		switch ($entityType)
		{
			case 'user':
				$entityType = \Bitrix\Disk\ProxyType\User::className();
				$moduleId = 'disk';
				$entityId = CBPHelper::ExtractUsers($entityId, $documentId, true);
				break;
			case 'sg':
				$entityType = \Bitrix\Disk\ProxyType\Group::className();
				$moduleId = 'disk';
				break;
			case 'common':
				$entityType = \Bitrix\Disk\ProxyType\Common::className();
				$moduleId = 'disk';
				break;
			default:
				$entityType = null;
		}

		if ($entityType)
		{
			$storage = \Bitrix\Disk\Storage::load(array_filter([
				'=MODULE_ID' => $moduleId,
				'=ENTITY_ID' => $entityId,
				'=ENTITY_TYPE' => $entityType,
			]));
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
			$this->WriteToTrackingService(GetMessage('BPDAF_TARGET_ERROR'));
			return CBPActivityExecutionStatus::Closed;
		}

		$folderName = \Bitrix\Disk\Ui\Text::correctFolderName(\CBPHelper::flatten($this->FolderName)[0] ?? null);
		$urlManager = \Bitrix\Disk\Driver::getInstance()->getUrlManager();

		$createdBy = CBPHelper::ExtractUsers($this->CreatedBy, $this->GetDocumentId(), true);
		if (!$createdBy)
			$createdBy = \Bitrix\Disk\SystemUser::SYSTEM_USER_ID;

		try
		{
			$newFolder = $folder->addSubFolder([
				'NAME' => $folderName,
				'CREATED_BY' => $createdBy,
			]);
		}
		catch (ArgumentException $exception)
		{
			$errorMessage = Loc::getMessage('DISK_FOLDER_ERROR_FOLDER_NAME_CAN_NOT_BE_EMPTY') ?? $exception->getMessage();
			throw new ArgumentException($errorMessage);
		}

		if(!$newFolder && $folder->getErrorByCode(\Bitrix\Disk\BaseObject::ERROR_NON_UNIQUE_NAME))
		{
			$newFolder = $folder->getChildFolderWithSameName($folderName);
		}
		if ($newFolder)
		{
			$this->ObjectId = $newFolder->getId();
			$this->DetailUrl = $urlManager->encodeUrn($urlManager->getHostUrl().$urlManager->getPathFolderList($newFolder));
		}
		else
		{
			$this->WriteToTrackingService(GetMessage('BPDAF_ADD_FOLDER_ERROR'), 0, CBPTrackingType::Error);
			foreach ($folder->getErrors() as $error)
			{
				$this->WriteToTrackingService($error->getMessage(), 0, CBPTrackingType::Error);
			}
		}

		return CBPActivityExecutionStatus::Closed;
	}

	/**
	 * The validation of the template: an enabled node of a saved or published template also gets its literal place
	 * checked for the user who saves it, so a place that is gone or closed to that user is refused before the run.
	 * The forms of the node do not come here: they check the fields by validateFields() and the place on their own.
	 */
	public static function ValidateProperties($arTestProperties = array(), CBPWorkflowTemplateUser $user = null)
	{
		$properties = is_array($arTestProperties) ? $arTestProperties : [];
		$errors = self::validateFields($properties, $user);
		if ($errors || !$user || !Loader::includeModule('disk'))
		{
			return $errors;
		}

		$targetError = self::checkTarget(
			(string)$properties['EntityType'],
			$properties['EntityId'],
			(int)$user->getId(),
		);

		return $targetError ? [$targetError] : [];
	}

	/**
	 * The checks of the fields the legacy dialog has always made: the right to save and the filled fields.
	 */
	private static function validateFields(array $arTestProperties, ?CBPWorkflowTemplateUser $user): array
	{
		$arErrors = array();
		if ($user && !$user->isAdmin())
		{
			$arErrors[] = array(
				"code"      => "AccessDenied",
				"parameter" => "Admin",
				"message"   => GetMessage("BPDAF_ACCESS_DENIED")
			);
		}

		if (empty($arTestProperties['EntityType']))
			$arErrors[] = array("code" => "NotExist", "parameter" => "EntityType", "message" => GetMessage("BPDAF_EMPTY_ENTITY_TYPE"));
		if (empty($arTestProperties['EntityId']))
			$arErrors[] = array("code" => "NotExist", "parameter" => "EntityId", "message" => GetMessage("BPDAF_EMPTY_ENTITY_ID"));
		if (empty($arTestProperties['FolderName']))
			$arErrors[] = array("code" => "NotExist", "parameter" => "FolderName", "message" => GetMessage("BPDAF_EMPTY_FOLDER_NAME"));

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
			"FolderName" => 'folder_name',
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
				$documentType,
				$activityName,
				$arWorkflowTemplate,
				$currentValues,
				$arErrors,
			);
		}

		$arErrors = array();

		$arMap = array(
			"entity_type" => "EntityType",
			"folder_name" => "FolderName",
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

		$arErrors = self::validateFields($arProperties, new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser));
		if (count($arErrors) > 0)
			return false;

		$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$arCurrentActivity["Properties"] = $arProperties;

		return true;
	}

	/**
	 * The save of the node form: the place comes from the active variant of one field and is checked unless it is the
	 * place the stored template keeps for the node or the node is switched off, the node is written in the format of
	 * the legacy dialog.
	 */
	private static function saveNodeFormValues(
		$documentType,
		$activityName,
		&$workflowTemplate,
		array $currentValues,
		&$errors,
	): bool
	{
		$errors = [];

		$target = self::assembleTarget($currentValues['target_settings'], (array)$documentType, $errors);
		$properties = [
			'EntityId' => $target['EntityId'],
			'EntityType' => $target['EntityType'],
			'FolderName' => $currentValues['folder_name'] ?? '',
			'CreatedBy' => $currentValues['created_by'] ?? '',
		];

		if (!CBPDocument::IsExpression($properties['CreatedBy']))
		{
			$properties['CreatedBy'] = CBPHelper::UsersStringToArray($properties['CreatedBy'], $documentType, $errors);
		}

		if ($errors)
		{
			return false;
		}

		$errors = self::validateFields(
			$properties,
			new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser),
		);
		if ($errors)
		{
			return false;
		}

		// A switched-off node is not run, and the designer keeps its edits whatever the errors: its place is not
		// checked, or a place known only to the draft would lose the edits of the other fields.
		$isChecked = !self::isNodeSwitchedOffByRequest();
		$savedProperties = $isChecked ? self::findStoredProperties((string)$activityName) : null;
		if ($isChecked && ($savedProperties === null || !self::isSameTarget($savedProperties, $properties)))
		{
			$targetError = self::checkTarget(
				$properties['EntityType'],
				$properties['EntityId'],
				self::getCurrentUserId(),
			);
			if ($targetError)
			{
				// The mark matters only to the validation of the template: the form shows the error as before.
				unset($targetError['portalDependent']);
				$errors = [$targetError];

				return false;
			}
		}

		$currentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($workflowTemplate, $activityName);
		$currentActivity['Properties'] = $properties;

		return true;
	}

	/**
	 * The properties of the node as the stored template keeps them: the template is read by the id the request of
	 * the save names, never taken from the template the client sends. Null without the id, the template or the node.
	 */
	private static function findStoredProperties(string $activityName): ?array
	{
		$templateId = self::getRequestTemplateId();
		if (
			$templateId <= 0
			|| $activityName === ''
			|| !class_exists(\Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable::class)
		)
		{
			return null;
		}

		$row = \Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable::getList([
			'select' => ['TEMPLATE'],
			'filter' => ['=ID' => $templateId],
		])->fetch();
		$template = is_array($row['TEMPLATE'] ?? null) ? $row['TEMPLATE'] : [];
		$node = $template ? CBPWorkflowTemplateLoader::FindActivityByName($template, $activityName) : null;
		if (
			!is_array($node)
			|| strcasecmp((string)($node['Type'] ?? ''), mb_substr(static::class, 3)) !== 0
			|| !is_array($node['Properties'] ?? null)
		)
		{
			return null;
		}

		return $node['Properties'];
	}

	/**
	 * The id of the edited template: the designer sends it as `templateId` of the JSON request, the settings page
	 * of the legacy designer as `options[templateId]` of the form.
	 */
	private static function getRequestTemplateId(): int
	{
		$request = \Bitrix\Main\Context::getCurrent()?->getRequest();
		if (!$request)
		{
			return 0;
		}

		$templateId = $request instanceof \Bitrix\Main\HttpRequest
			? $request->getJsonList()->get('templateId')
			: null
		;
		if ($templateId === null)
		{
			$options = $request->getPost('options');
			$templateId = is_array($options) ? ($options['templateId'] ?? null) : null;
		}

		return is_int($templateId) || (is_string($templateId) && preg_match('/^[0-9]+$/D', $templateId))
			? (int)$templateId
			: 0
		;
	}

	/**
	 * The node is saved switched off: the designer sends `activated` of the JSON request, the settings page of the
	 * legacy designer the field `activated` of the form. Both save the node in that state.
	 */
	private static function isNodeSwitchedOffByRequest(): bool
	{
		$request = \Bitrix\Main\Context::getCurrent()?->getRequest();
		if (!$request)
		{
			return false;
		}

		$activated = $request instanceof \Bitrix\Main\HttpRequest
			? $request->getJsonList()->get('activated')
			: null
		;
		$activated ??= $request->getPost('activated');

		return $activated === 'N';
	}

	/**
	 * The place of the node is unchanged when its type and its value are the saved ones; an unchanged place is not
	 * checked again, so the edits of the other fields are kept even when the saved place went away.
	 */
	private static function isSameTarget(array $saved, array $properties): bool
	{
		$normalize = static function (mixed $value): mixed {
			if (is_array($value))
			{
				return array_map(static fn($item) => is_scalar($item) ? (string)$item : $item, array_values($value));
			}

			return is_scalar($value) ? (string)$value : $value;
		};

		return
			isset($saved['EntityType'])
			&& (string)$saved['EntityType'] === $properties['EntityType']
			&& $normalize($saved['EntityId'] ?? null) === $normalize($properties['EntityId'])
		;
	}

	/**
	 * Checks the literal place the way the run will look for it; expressions, roles and groups are known only at
	 * run time. The error names neither the place nor its id. A place that is not on the portal is checked before
	 * the rights and marks the error as depending on the portal; a trashed folder or a place closed to the user does
	 * not.
	 */
	private static function checkTarget(string $type, mixed $entityId, int $userId): ?array
	{
		$error = [
			'code' => 'NotExist',
			'parameter' => 'TargetSettings',
			'message' => Loc::getMessage('BPDAF_TARGET_NOT_AVAILABLE'),
		];
		$missingError = $error + ['portalDependent' => true];

		if ($type === 'user')
		{
			$first = is_array($entityId) ? current($entityId) : $entityId;
			if (!is_string($first) || !preg_match('/^user_(\d+)$/', $first, $matches))
			{
				return null;
			}

			$targetUserId = (int)$matches[1];
			if ($targetUserId <= 0)
			{
				return $error;
			}

			$user = \Bitrix\Main\UserTable::getList([
				'select' => ['ID'],
				'filter' => ['=ID' => $targetUserId],
			])->fetch();
			$storage = $user ? \Bitrix\Disk\Driver::getInstance()->getStorageByUserId($targetUserId) : null;
			if ($storage)
			{
				return null;
			}

			return self::isCanonicalId(mb_substr($first, 5)) ? $missingError : $error;
		}

		if (is_array($entityId))
		{
			$entityId = current($entityId);
		}
		if (!is_scalar($entityId) || CBPDocument::IsExpression($entityId))
		{
			return null;
		}

		$driver = \Bitrix\Disk\Driver::getInstance();
		if ($type === 'folder')
		{
			if ((int)$entityId <= 0)
			{
				return $error;
			}

			$folder = self::loadExistingFolder((int)$entityId);
			if (!$folder)
			{
				// A file under the id is on the portal, it is just not a folder.
				return self::isCanonicalId($entityId) && !self::isFile((int)$entityId) ? $missingError : $error;
			}

			return self::isReadableFolder($folder, $userId) ? null : $error;
		}

		if ($type === 'sg' || $type === 'common')
		{
			if ($type === 'sg' && (int)$entityId <= 0)
			{
				return $error;
			}

			$storage = $type === 'sg'
				? $driver->getStorageByGroupId((int)$entityId)
				: $driver->getStorageByCommonId((string)$entityId)
			;
			if (!$storage)
			{
				return $type === 'common' || self::isCanonicalId($entityId) ? $missingError : $error;
			}

			return self::canReadRoot($storage, $userId) ? null : $error;
		}

		return null;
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
				'Name' => Loc::getMessage('BPDAF_PD_ENTITY'),
				'FieldName' => 'entity_type',
				'Type' => FieldType::SELECT,
				'Required' => true,
				'Options' => self::getEntityTypeOptions(Loader::includeModule('socialnetwork')),
				'Default' => 'user',
			],
			'EntityId' => [
				'Name' => Loc::getMessage('BPDAF_PD_ENTITY'),
				'FieldName' => 'entity_id',
				'Type' => FieldType::STRING,
				'Required' => true,
			],
			'FolderName' => [
				'Name' => Loc::getMessage('BPDAF_PD_FOLDER_NAME'),
				'FieldName' => 'folder_name',
				'Type' => FieldType::STRING,
				'Required' => true,
			],
			'CreatedBy' => [
				'Name' => Loc::getMessage('BPDAF_PD_FOLDER_AUTHOR'),
				'FieldName' => 'created_by',
				'Type' => FieldType::USER,
			],
		];

		if (array_key_exists('Properties', $context))
		{
			$map = self::adaptMapToNodeForm($map, $documentType);
		}

		return $map;
	}

	/**
	 * The map of the node form. The legacy dialog keeps the base map.
	 */
	private static function adaptMapToNodeForm(array $map, array $documentType): array
	{
		$targetSettings = [
			'Name' => Loc::getMessage('BPDAF_PD_ENTITY'),
			'FieldName' => 'target_settings',
			'Type' => FieldType::CUSTOM,
			'CustomType' => 'diskAddFolderTarget',
			'Required' => true,
			'Settings' => [
				'typeOptions' => $map['EntityType']['Options'],
				'valueLabels' => [
					'user' => Loc::getMessage('BPDAF_PD_ENTITY_ID_USER'),
					'sg' => Loc::getMessage('BPDAF_PD_ENTITY_ID_SG'),
					'common' => Loc::getMessage('BPDAF_PD_ENTITY_ID_COMMON'),
					'folder' => Loc::getMessage('BPDAF_PD_ENTITY_ID_FOLDER'),
				],
				'expressionLabel' => Loc::getMessage('BPDAF_TARGET_EXPRESSION'),
				'chooseUserLabel' => Loc::getMessage('BPDAF_TARGET_USER_CHOOSE'),
				'chooseGroupLabel' => Loc::getMessage('BPDAF_TARGET_GROUP_CHOOSE'),
				'chooseFolderLabel' => Loc::getMessage('BPDAF_PD_LABEL_DISK_CHOOSE'),
				'emptyLabel' => Loc::getMessage('BPDAF_PD_LABEL_DISK_EMPTY'),
				'selectLabel' => Loc::getMessage('BPDAF_PD_LABEL_CHOOSE'),
				'clearLabel' => Loc::getMessage('BPDAF_TARGET_CLEAR_ARIA'),
				'insertLabel' => Loc::getMessage('BPDAF_TARGET_INSERT_ARIA'),
				'unavailableLabel' => Loc::getMessage('BPDAF_TARGET_UNAVAILABLE'),
				'pickerErrorLabel' => Loc::getMessage('BPDAF_TARGET_PICKER_ERROR'),
				'commonOptions' => self::getCommonStorageOptions(),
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

		$adapted = [];
		foreach ($map as $key => $property)
		{
			if ($key === 'EntityType')
			{
				$adapted['TargetSettings'] = $targetSettings;
			}
			elseif ($key !== 'EntityId')
			{
				$adapted[$key] = $property;
			}
		}

		return $adapted;
	}

	/**
	 * @return array<string, string> Names of the common storages by their entity ids, as the legacy dialog lists them.
	 */
	private static function getCommonStorageOptions(): array
	{
		$options = [];
		$iterator = \Bitrix\Disk\Storage::getList([
			'select' => ['NAME', 'ENTITY_ID', 'SITE_ID'],
			'filter' => ['=ENTITY_TYPE' => \Bitrix\Disk\ProxyType\Common::className()],
			'order' => ['SITE_ID' => 'ASC', 'NAME' => 'ASC'],
		]);
		while ($row = $iterator->fetch())
		{
			$options[(string)$row['ENTITY_ID']] = '[' . $row['SITE_ID'] . '] ' . $row['NAME'];
		}

		return $options;
	}

	/**
	 * The value of the place field of the node form by the saved properties: only the slot of the saved type is
	 * filled.
	 *
	 * @return array{
	 *     type: string,
	 *     user: string,
	 *     userId: ?int,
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
			'userId' => null,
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
			if (CBPDocument::IsExpression($entityId))
			{
				$value['user'] = (string)$entityId;

				return $value;
			}

			$value['user'] = (string)CBPHelper::usersArrayToString($entityId, [], $documentType);
			// A single employee goes back by the id: the printed name is not parsed again on the next save.
			$codes = is_array($entityId) ? array_values($entityId) : [$entityId];
			if (count($codes) === 1 && is_string($codes[0]) && preg_match('/^user_(\d+)$/', $codes[0], $matches))
			{
				$value['userId'] = (int)$matches[1];
			}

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
		if (!$storage || !self::canReadRoot($storage, self::getCurrentUserId()))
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
		$folder = self::loadReadableFolder($id, self::getCurrentUserId());

		return [
			'id' => $id,
			'name' => $folder?->getName(),
			'available' => $folder !== null,
		];
	}

	private static function loadReadableFolder(int $id, int $userId): ?\Bitrix\Disk\Folder
	{
		$folder = $id > 0 ? self::loadExistingFolder($id) : null;

		return $folder && self::isReadableFolder($folder, $userId) ? $folder : null;
	}

	/**
	 * The folder that is on the portal with its storage, trashed or not, whoever reads it.
	 */
	private static function loadExistingFolder(int $id): ?\Bitrix\Disk\Folder
	{
		$folder = \Bitrix\Disk\Folder::loadById($id);

		return $folder && $folder->getStorage() ? $folder : null;
	}

	/**
	 * Whether the id names an object that is not a folder, trashed or not, whoever reads it.
	 */
	private static function isFile(int $id): bool
	{
		$row = \Bitrix\Disk\Internals\ObjectTable::getRow([
			'select' => ['TYPE'],
			'filter' => ['=ID' => $id],
		]);

		return $row !== null && (int)$row['TYPE'] !== \Bitrix\Disk\Internals\ObjectTable::TYPE_FOLDER;
	}

	/**
	 * Only the id written the way the selector writes it names a place: a prefix, a tail or a leading zero
	 * make a malformed value whatever its integer part names.
	 */
	private static function isCanonicalId(mixed $id): bool
	{
		return is_int($id) ? $id > 0 : is_string($id) && preg_match('/^[1-9][0-9]*$/D', $id) === 1;
	}

	private static function isReadableFolder(\Bitrix\Disk\Folder $folder, int $userId): bool
	{
		$storage = $folder->getStorage();

		return
			$userId > 0
			&& $storage
			&& !$folder->isDeleted()
			&& $folder->canRead($storage->getSecurityContext($userId))
		;
	}

	private static function canReadRoot(\Bitrix\Disk\Storage $storage, int $userId): bool
	{
		$root = $userId > 0 ? $storage->getRootObject() : null;

		return $root && $root->canRead($storage->getSecurityContext($userId));
	}

	private static function getCurrentUserId(): int
	{
		return (int)\Bitrix\Main\Engine\CurrentUser::get()->getId();
	}

	/**
	 * The saved place from the value of the node form field: only the active variant counts, its literal wins
	 * over its expression, as in the legacy dialog. The chosen employee comes by the id, apart from the printed
	 * users the field shows, and wins over them.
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
			$userId = self::toPositiveId($value['userId'] ?? null);
			if ($userId > 0)
			{
				return ['EntityType' => 'user', 'EntityId' => ['user_' . $userId]];
			}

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
			$id = self::toPositiveId(is_array($item) ? ($item['id'] ?? null) : $item);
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

	private static function toPositiveId(mixed $id): int
	{
		$id = is_int($id) || (is_string($id) && is_numeric(trim($id))) ? (int)$id : 0;

		return max($id, 0);
	}

	/**
	 * @return array<string, string> Places a folder is added to, by their codes.
	 */
	private static function getEntityTypeOptions(bool $withGroups): array
	{
		self::loadMapMessages();

		$options = [
			'user' => Loc::getMessage('BPDAF_PD_ENTITY_TYPE_USER'),
			'sg' => Loc::getMessage('BPDAF_PD_ENTITY_TYPE_SG'),
			'common' => Loc::getMessage('BPDAF_PD_ENTITY_TYPE_COMMON'),
			'folder' => Loc::getMessage('BPDAF_PD_ENTITY_TYPE_FOLDER'),
		];
		if (!$withGroups)
		{
			unset($options['sg']);
		}

		return $options;
	}

	private static function loadMapMessages(): void
	{
		Loc::loadMessages(__FILE__);
		Loc::loadLanguageFile(__DIR__ . '/properties_dialog.php');
	}
}
?>
