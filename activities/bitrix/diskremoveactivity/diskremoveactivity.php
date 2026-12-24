<?
if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED!==true)die();

use Bitrix\Bizproc\FieldType;
use Bitrix\Main\Localization\Loc;

class CBPDiskRemoveActivity
	extends CBPActivity
	implements IBPConfigurableActivity
{
	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = array(
			"Title" => "",
			"SourceId" => null,
			'DeletedBy' => null,
		);
	}

	public function Execute()
	{
		if (!CModule::IncludeModule("disk"))
			return CBPActivityExecutionStatus::Closed;

		$deletedBy = CBPHelper::ExtractUsers($this->DeletedBy, $this->GetDocumentId(), true);
		if (!$deletedBy)
			$deletedBy = \Bitrix\Disk\SystemUser::SYSTEM_USER_ID;

		foreach ((array) $this->SourceId as $sourceId)
		{
			$sourceObject = \Bitrix\Disk\BaseObject::loadById($sourceId);

			if (!$sourceObject)
			{
				$this->WriteToTrackingService(GetMessage('BPDRMV_SOURCE_ERROR'));
				continue;
			}

			if (!$sourceObject->markDeleted($deletedBy))
			{
				$this->WriteToTrackingService(GetMessage('BPDRMV_REMOVE_ERROR'));
			}
		}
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
				"message"   => GetMessage("BPDRMV_ACCESS_DENIED")
			);
		}

		if (empty($arTestProperties['SourceId']))
			$arErrors[] = array("code" => "NotExist", "parameter" => "SourceId", "message" => GetMessage("BPDRMV_EMPTY_SOURCE_ID"));

		return array_merge($arErrors, parent::ValidateProperties($arTestProperties, $user));
	}

	public static function GetPropertiesDialog($documentType, $activityName, $arWorkflowTemplate, $arWorkflowParameters, $arWorkflowVariables, $currentValues = null, $formName = "")
	{
		if (!CModule::IncludeModule("disk"))
			return '';

		$runtime = CBPRuntime::GetRuntime();

		$arMap = array(
			"SourceId" => 'source_id',
			'DeletedBy' => 'deleted_by'
		);

		if (!is_array($currentValues))
		{
			$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
			foreach ($arMap as $k => $v)
			{
				$currentValues[$arMap[$k]] = isset($arCurrentActivity["Properties"][$k]) ? $arCurrentActivity["Properties"][$k] : '';
			}
		}

		if (
			empty($currentValues['source_id'])
			&& isset($currentValues['source_id_x'])
			&& CBPDocument::IsExpression($currentValues['source_id_x'])
		)
			$currentValues['source_id'] = $currentValues['source_id_x'];

		if (!CBPDocument::IsExpression($currentValues['deleted_by']))
			$currentValues['deleted_by'] = CBPHelper::UsersArrayToString($currentValues['deleted_by'], $arWorkflowTemplate, $documentType);

		return $runtime->ExecuteResourceFile(
			__FILE__,
			"properties_dialog.php",
			array(
				"arCurrentValues" => $currentValues,
				"formName" => $formName,
			)
		);
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		Loc::loadMessages(__DIR__ . '/properties_dialog.php');

		return [
			'SourceId' => [
				'Name' => Loc::getMessage('BPDRMV_PD_SOURCE_ID') ?? '',
				'Description' => Loc::getMessage('BPDRMV_PD_SOURCE_ID_DESCR') ?? '',
				'FieldName' => 'source_id',
				// Not INT: the int control strips a pasted expression down to its digits
				'Type' => FieldType::STRING,
				'Required' => true,
			],
			'DeletedBy' => [
				'Name' => Loc::getMessage('BPDRMV_PD_DELETED_BY') ?? '',
				'FieldName' => 'deleted_by',
				'Type' => FieldType::USER,
				// The legacy dialog took a list, and a single field would keep only its first entry on resave
				'Multiple' => true,
			],
		];
	}

	public static function GetPropertiesDialogValues($documentType, $activityName, &$arWorkflowTemplate, &$arWorkflowParameters, &$arWorkflowVariables, $currentValues, &$arErrors)
	{
		$arErrors = array();

		// The form of the new designer is built from the map and omits a field it has no value for
		$properties = array(
			'SourceId' => $currentValues['source_id'] ?? '',
			'DeletedBy' => $currentValues['deleted_by'] ?? '',
		);

		if (
			empty($properties['SourceId'])
			&& isset($currentValues['source_id_x'])
			&& CBPDocument::IsExpression($currentValues['source_id_x'])
		)
			$properties['SourceId'] = $currentValues['source_id_x'];

		// A pasted ID may carry spaces between its digits, and loadById() would read only the digits before
		// the first one; leading zeros are dropped, as loadById() reads them. Anything else that is not a positive ID
		// would point at another object: refused as empty.
		if (is_string($properties['SourceId']) && !CBPDocument::IsExpression($properties['SourceId']))
		{
			$sourceId = preg_replace('/[\s\p{Zs}]+/u', '', $properties['SourceId']);
			$properties['SourceId'] = is_string($sourceId) && preg_match('/^0*([1-9]\d*)$/D', $sourceId, $matches)
				? $matches[1]
				: '';
		}

		if (!CBPDocument::IsExpression($properties['DeletedBy']))
			$properties['DeletedBy'] = CBPHelper::UsersStringToArray($properties['DeletedBy'], $documentType, $arErrors);

		$arErrors = self::ValidateProperties($properties, new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser));
		if (count($arErrors) > 0)
			return false;

		$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$arCurrentActivity["Properties"] = $properties;

		return true;
	}
}
?>