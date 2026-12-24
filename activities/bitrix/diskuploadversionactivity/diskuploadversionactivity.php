<?
use Bitrix\Bizproc\FieldType;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Internals\FileHelper;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED!==true)die();

class CBPDiskUploadVersionActivity
	extends CBPActivity
	implements IBPConfigurableActivity
{
	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = array(
			"Title" => "",
			"SourceId" => "",
			"SourceFile" => 0,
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

	public function Execute()
	{
		if (!CModule::IncludeModule("disk"))
			return CBPActivityExecutionStatus::Closed;

		$sourceId = $this->SourceId;
		if (is_array($sourceId)) //can be multiple
		{
			reset($sourceId);
			$sourceId = current($sourceId);
		}

		/** @var \Bitrix\Disk\File $file */
		$file = \Bitrix\Disk\File::loadById($sourceId);
		if (!$file)
		{
			$this->WriteToTrackingService(GetMessage('BPDUV_SOURCE_ID_ERROR'));
			return CBPActivityExecutionStatus::Closed;
		}

		$files = (array) $this->ParseValue($this->getRawProperty('SourceFile'), 'file');
		$urlManager = Driver::getInstance()->getUrlManager();
		$objectIds = $detailUrls = $downloadUrls = array();

		$createdBy = CBPHelper::ExtractUsers($this->CreatedBy, $this->GetDocumentId(), true);
		if (!$createdBy)
			$createdBy = \Bitrix\Disk\SystemUser::SYSTEM_USER_ID;

		foreach ($files as $versionFile)
		{
			$fileArray = self::makeSourceFileArray($versionFile);
			if ($fileArray === null)
			{
				$this->WriteToTrackingService(GetMessage('BPDUV_SOURCE_FILE_ERROR'));
				continue;
			}

			$fileArray['MODULE_ID'] = Driver::INTERNAL_MODULE_ID;

			if (!FileHelper::hasValidFileKeys($fileArray))
			{
				$this->WriteToTrackingService(GetMessage('BPDUV_SOURCE_FILE_ERROR'));
				continue;
			}

			$fileId = \CFile::saveFile($fileArray, Driver::INTERNAL_MODULE_ID, true, true);

			if(!$fileId)
			{
				\CFile::delete($fileId);
				$this->WriteToTrackingService(GetMessage('BPDUV_SOURCE_FILE_ERROR'));
				continue;
			}

			$versionModel = $file->addVersion(array(
				'ID' => $fileId,
				'FILE_SIZE' => $fileArray['size'],
			), $createdBy, true);

			if ($versionModel)
			{
				$objectIds[] = $versionModel->getId();
				$detailUrls[] = $urlManager->encodeUrn($urlManager->getHostUrl().$urlManager->getPathFileDetail($file));
				$downloadUrls[] = $urlManager->getUrlForDownloadVersion($versionModel, true);
			}
			else
				$this->WriteToTrackingService(GetMessage('BPDUV_UPLOAD_ERROR'));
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
				"message"   => GetMessage("BPDUV_ACCESS_DENIED")
			);
		}

		if (empty($arTestProperties['SourceId']))
			$arErrors[] = array("code" => "NotExist", "parameter" => "SourceId", "message" => GetMessage("BPDUV_EMPTY_SOURCE_ID"));
		if (empty($arTestProperties['SourceFile']))
			$arErrors[] = array("code" => "NotExist", "parameter" => "SourceFile", "message" => GetMessage("BPDUV_EMPTY_SOURCE_FILE"));

		return array_merge($arErrors, parent::ValidateProperties($arTestProperties, $user));
	}

	public static function GetPropertiesDialog($documentType, $activityName, $arWorkflowTemplate, $arWorkflowParameters, $arWorkflowVariables, $currentValues = null, $formName = "")
	{
		if (!CModule::IncludeModule("disk"))
			return '';

		$runtime = CBPRuntime::GetRuntime();

		$arMap = array(
			"SourceId" => "source_id",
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

		if (
			empty($currentValues['source_id'])
			&& isset($currentValues['source_id_x'])
			&& CBPDocument::IsExpression($currentValues['source_id_x'])
		)
			$currentValues['source_id'] = $currentValues['source_id_x'];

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

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		Loc::loadMessages(__DIR__ . '/properties_dialog.php');

		return [
			'SourceId' => [
				'Name' => Loc::getMessage('BPDUV_PD_SOURCE_ID') ?? '',
				'FieldName' => 'source_id',
				// Not INT: the int control strips a pasted expression down to its digits
				'Type' => FieldType::STRING,
				'Required' => true,
			],
			'SourceFile' => [
				'Name' => Loc::getMessage('BPDUV_PD_SOURCE_FILE') ?? '',
				'FieldName' => 'source_file',
				'Type' => FieldType::FILE,
				'Required' => true,
			],
			'CreatedBy' => [
				'Name' => Loc::getMessage('BPDUV_PD_CREATED_BY') ?? '',
				'FieldName' => 'created_by',
				'Type' => FieldType::USER,
				// The legacy dialog took a list, and a single field would keep only its first entry on resave
				'Multiple' => true,
			],
		];
	}

	public static function GetPropertiesDialogValues($documentType, $activityName, &$arWorkflowTemplate, &$arWorkflowParameters, &$arWorkflowVariables, $currentValues, &$arErrors)
	{
		$arErrors = array();

		$arMap = array(
			"source_id" => "SourceId",
			"source_file" => "SourceFile",
			'created_by' => 'CreatedBy',
		);

		$arProperties = array();
		foreach ($arMap as $key => $value)
		{
			// The form of the new designer is built from the map and omits a field it has no value for
			$arProperties[$value] = $currentValues[$key] ?? '';
		}

		if (
			empty($arProperties['SourceId'])
			&& isset($currentValues['source_id_x'])
			&& CBPDocument::IsExpression($currentValues['source_id_x'])
		)
			$arProperties['SourceId'] = $currentValues['source_id_x'];

		if (!CBPDocument::IsExpression($arProperties['CreatedBy']))
			$arProperties['CreatedBy'] = CBPHelper::UsersStringToArray($arProperties['CreatedBy'], $documentType, $arErrors);

		$sourceIdErrors = [];
		$arProperties['SourceId'] = self::resolveSourceId($arProperties['SourceId'], $sourceIdErrors);

		$sourceFileErrors = [];
		[$arProperties['SourceFile'], $pendingFile] = self::resolveSourceFile(
			(array)$currentValues,
			(array)$documentType,
			$sourceFileErrors,
		);

		$arErrors = self::ValidateProperties($arProperties, new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser));
		foreach (['SourceId' => $sourceIdErrors, 'SourceFile' => $sourceFileErrors] as $parameter => $ownErrors)
		{
			if ($ownErrors)
			{
				$arErrors = array_merge(
					$ownErrors,
					array_filter($arErrors, static fn($error) => ($error['parameter'] ?? null) !== $parameter),
				);
			}
		}
		if (count($arErrors) > 0)
			return false;

		// Only a node that is saved makes its upload persistent: a refused save leaves no file behind
		if ($pendingFile && !self::persistPendingFile($pendingFile))
		{
			$arErrors = [self::makeSourceFileError('NotExist')];

			return false;
		}

		$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$arCurrentActivity["Properties"] = $arProperties;

		return true;
	}

	private static function isNodeForm(array $currentValues): bool
	{
		return array_key_exists('source_file_text', $currentValues);
	}

	/**
	 * A literal reaches File::loadById(), which casts it: only a whole positive integer is taken, without leading
	 * zeros. An empty value and a zero are left to the empty field check of ValidateProperties.
	 */
	private static function resolveSourceId(mixed $value, array &$errors): mixed
	{
		if (is_int($value))
		{
			$sourceId = (string)$value;
		}
		elseif (is_string($value) && !CBPDocument::IsExpression($value))
		{
			$sourceId = trim($value);
		}
		else
		{
			return $value;
		}

		if ($sourceId === '' || $sourceId === '0' || preg_match('/^[1-9][0-9]*$/D', $sourceId) === 1)
		{
			return is_int($value) ? $value : $sourceId;
		}

		$errors[] = [
			'code' => 'NotExist',
			'parameter' => 'SourceId',
			'message' => GetMessage('BPDUV_EMPTY_SOURCE_ID'),
		];

		return '';
	}

	/**
	 * The file comes as an expression or a b_file id, in the text companion of the node form or in the carrier, or as
	 * the token of a fresh upload. Only the node form gets an error for a file it cannot read: the legacy dialog
	 * keeps the raw value, as it always did.
	 *
	 * @return array{0: mixed, 1: ?\Bitrix\UI\FileUploader\PendingFile}
	 */
	private static function resolveSourceFile(array $currentValues, array $documentType, array &$errors): array
	{
		$text = $currentValues['source_file_text'] ?? '';
		$text = is_string($text) ? trim($text) : '';
		if ($text !== '')
		{
			if (self::isExpressionOrFileId($text))
			{
				return [$text, null];
			}

			$errors[] = self::makeSourceFileError('NotExpression');

			return ['', null];
		}

		$isNodeForm = self::isNodeForm($currentValues);
		$rawValue = $currentValues['source_file'] ?? '';
		$value = is_array($rawValue) ? current($rawValue) : $rawValue;
		if (is_int($value))
		{
			$value = (string)$value;
		}
		$value = is_string($value) ? trim($value) : '';

		if ($value === '' || self::isExpressionOrFileId($value))
		{
			return [$isNodeForm ? $value : $rawValue, null];
		}

		$pendingFile = self::findPendingFile($value, $documentType);
		if ($pendingFile)
		{
			return [(string)$pendingFile->getFileId(), $pendingFile];
		}

		if ($isNodeForm)
		{
			$errors[] = self::makeSourceFileError('NotExist');

			return ['', null];
		}

		return [$rawValue, null];
	}

	private static function isExpressionOrFileId(string $value): bool
	{
		return CBPDocument::IsExpression($value) || preg_match('/^[1-9][0-9]*$/D', $value) === 1;
	}

	private static function makeSourceFileError(string $code): array
	{
		return [
			'code' => $code,
			'parameter' => 'SourceFile',
			'message' => GetMessage('BPDUV_EMPTY_SOURCE_FILE'),
		];
	}

	private static function findPendingFile(string $token, array $documentType): ?\Bitrix\UI\FileUploader\PendingFile
	{
		if (
			!Loader::includeModule('ui')
			|| !class_exists(\Bitrix\Bizproc\FileUploader\AutomationFieldUploaderController::class)
		)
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
			return null;
		}

		return $pendingFile?->getFileId() ? $pendingFile : null;
	}

	/**
	 * The options of the controller are the salt of the token: they must be those the file field of the form sends.
	 */
	private static function createSourceFileUploaderController(
		array $documentType,
	): \Bitrix\Bizproc\FileUploader\AutomationFieldUploaderController
	{
		return new \Bitrix\Bizproc\FileUploader\AutomationFieldUploaderController([
			\Bitrix\Bizproc\FileUploader\AutomationFieldUploaderController::OPTION_DOCUMENT_TYPE => $documentType,
		]);
	}

	private static function persistPendingFile(\Bitrix\UI\FileUploader\PendingFile $pendingFile): bool
	{
		try
		{
			$pendingFile->makePersistent();
		}
		catch (\Throwable)
		{
			return false;
		}

		return $pendingFile->getStatus() === \Bitrix\UI\FileUploader\PendingFileStatus::COMMITTED;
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